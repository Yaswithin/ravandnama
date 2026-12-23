<?php
declare(strict_types=1);

/*
 * LAB-ONLY SQL import guard. Usage:  php sql_guard.php <migrations|structure>   (SQL is read from STDIN)
 * Exit codes: 0 = accepted, 2 = rejected, 1 = usage error. It never connects to anything and never prints the SQL it reads
 * (only statement numbers, verbs and a reason), so a file that holds data cannot leak into a log.
 *
 * DEFAULT DENY. Each statement is parsed by a small tokenizer that follows the MariaDB client rules
 * (string literals with backslash and doubled-quote escapes, backtick identifiers, `-- ` and `#` comments, plain block comments,
 * and executable comments `/*! ... *\/` and `/*M! ... *\/` whose content IS executed by the server and is therefore validated too).
 * A statement is accepted only if its skeleton (string literals replaced by 'S') matches one of the patterns below.
 *
 * mode "migrations" (schema/migrations-data.sql): the ONLY data statement allowed is a plain
 *    INSERT INTO migrations [(columns)] VALUES (literals), ...      (literals: 'text', number, NULL; no subselect, no function)
 *    plus harmless session SETs and transaction markers. Every string literal inside an INSERT must look like a migration
 *    name or a timestamp (letters, digits, _ . - : space, at most 100 characters), so an e-mail address or a password hash is refused.
 *    UPDATE / DELETE / REPLACE / TRUNCATE / DROP / CREATE / ALTER / GRANT / SELECT / USE / LOAD / CALL ... are all refused,
 *    as is an INSERT into any other table.
 * mode "structure" (schema/live-structure.sql): only DROP TABLE IF EXISTS, CREATE TABLE and ALTER TABLE (ADD / MODIFY / AUTO_INCREMENT / ENGINE ...)
 *    plus the same SETs. Any data statement (INSERT, REPLACE, UPDATE, DELETE, LOAD ...) is refused, and so are SELECT inside
 *    CREATE TABLE, triggers, views, procedures, events, users, grants and database-level statements.
 * Both modes: a backslash outside a string literal (client commands such as \!), a line that starts with a client command
 *    (source, use, system, delimiter ...), non-ASCII text outside string literals and identifiers, and unterminated strings or comments are refused.
 */

const MAX_BYTES = 5 * 1024 * 1024;

/** @return array<int,array{skel:string,strs:array<int,string>}> */
function split_statements(string $sql): array
{
    $out = [];
    $skel = '';
    $strs = [];
    $i = 0;
    $n = strlen($sql);
    $flush = static function () use (&$out, &$skel, &$strs): void {
        $t = trim((string)preg_replace('/\s+/', ' ', $skel));
        $t = (string)preg_replace('/\s*([=,()])\s*/', '$1', $t);
        if ($t !== '') {
            $out[] = ['skel' => $t, 'strs' => $strs];
        }
        $skel = '';
        $strs = [];
    };
    while ($i < $n) {
        $c = $sql[$i];
        if ($c === "'" || $c === '"') {
            $j = $i + 1;
            $buf = '';
            while (true) {
                if ($j >= $n) {
                    throw new RuntimeException('unterminated string literal');
                }
                $d = $sql[$j];
                if ($d === '\\') {
                    if ($j + 1 >= $n) {
                        throw new RuntimeException('unterminated string literal');
                    }
                    $buf .= $sql[$j + 1];
                    $j += 2;
                    continue;
                }
                if ($d === $c) {
                    if ($j + 1 < $n && $sql[$j + 1] === $c) {
                        $buf .= $c;
                        $j += 2;
                        continue;
                    }
                    $j++;
                    break;
                }
                $buf .= $d;
                $j++;
            }
            $strs[] = $buf;
            $skel .= " 'S' ";
            $i = $j;
            continue;
        }
        if ($c === '`') {
            $j = $i + 1;
            while (true) {
                if ($j >= $n) {
                    throw new RuntimeException('unterminated identifier');
                }
                if ($sql[$j] === '`') {
                    if ($j + 1 < $n && $sql[$j + 1] === '`') {
                        $j += 2;
                        continue;
                    }
                    break;
                }
                $j++;
            }
            $skel .= ' ' . substr($sql, $i, $j - $i + 1) . ' ';
            $i = $j + 1;
            continue;
        }
        if ($c === '#' || ($c === '-' && substr($sql, $i, 2) === '--' && ($i + 2 >= $n || ord($sql[$i + 2]) <= 32))) {
            $nl = strpos($sql, "\n", $i);
            $i = $nl === false ? $n : $nl + 1;
            $skel .= ' ';
            continue;
        }
        if ($c === '/' && $i + 1 < $n && $sql[$i + 1] === '*') {
            $end = strpos($sql, '*/', $i + 2);
            if ($end === false) {
                throw new RuntimeException('unterminated block comment');
            }
            if (preg_match('/\G\/\*M?!\d*/', $sql, $m, 0, $i) === 1) {
                // Executable comment: the server runs its content, so splice the content in and keep scanning it.
                $inner = substr($sql, $i + strlen($m[0]), $end - $i - strlen($m[0]));
                $sql = substr($sql, 0, $i) . ' ' . $inner . ' ' . substr($sql, $end + 2);
                $n = strlen($sql);
                continue;
            }
            $skel .= ' ';
            $i = $end + 2;
            continue;
        }
        if ($c === '\\') {
            throw new RuntimeException('backslash outside a string literal (client command)');
        }
        if ($c === ';') {
            $flush();
            $i++;
            continue;
        }
        $skel .= $c;
        $i++;
    }
    $flush();
    return $out;
}

const LIT = "(?:'S'|-?\\d+(?:\\.\\d+)?|NULL)";

/** @return string|null a kind label when the statement is a harmless session/transaction statement */
function harmless(array $st): ?string
{
    $t = $st['skel'];
    if (preg_match('/^(?:START TRANSACTION|COMMIT|BEGIN)$/i', $t) === 1) {
        return 'TX';
    }
    if (preg_match('/^SET (?:SESSION )?SQL_MODE=\'S\'$/i', $t) === 1) {
        foreach (explode(',', (string)$st['strs'][0]) as $p) {
            if (!in_array(strtoupper(trim($p)), ['', 'NO_AUTO_VALUE_ON_ZERO', 'NO_ENGINE_SUBSTITUTION', 'STRICT_TRANS_TABLES'], true)) {
                return null;
            }
        }
        return 'SET';
    }
    if (preg_match('/^SET TIME_ZONE=\'S\'$/i', $t) === 1) {
        return preg_match('/^(?:[+-]\d{2}:\d{2}|SYSTEM|UTC)$/i', (string)$st['strs'][0]) === 1 ? 'SET' : null;
    }
    if (preg_match('/^SET NAMES [A-Za-z0-9_]+(?: COLLATE [A-Za-z0-9_]+)?$/i', $t) === 1) {
        return 'SET';
    }
    if (preg_match('/^SET (?:@(?:OLD|saved)_[A-Za-z_]+|CHARACTER_SET_CLIENT|CHARACTER_SET_RESULTS|COLLATION_CONNECTION|FOREIGN_KEY_CHECKS|UNIQUE_CHECKS|AUTOCOMMIT)=(?:@(?:OLD|saved)_[A-Za-z_]+|@@[A-Za-z_]+|[A-Za-z0-9_]+)$/i', $t) === 1) {
        return 'SET';
    }
    return null;
}

function bare(string $t): string
{
    $t = (string)preg_replace('/`[^`]*`/', 'I', $t);
    $t = (string)preg_replace("/'S'/", '', $t);
    return (string)preg_replace('/\bON (?:UPDATE|DELETE)\b/i', 'ON_X', $t);
}

function reject(int $no, string $skel, string $why): never
{
    $verb = strtoupper((string)strtok($skel, ' '));
    fwrite(STDERR, 'sql-guard REJECTED statement #' . $no . ' (' . preg_replace('/[^A-Z_]/', '?', substr($verb, 0, 20)) . '): ' . $why . "\n");
    exit(2);
}

$mode = $argv[1] ?? '';
if (!in_array($mode, ['migrations', 'structure'], true)) {
    fwrite(STDERR, "usage: php sql_guard.php <migrations|structure>  (SQL on STDIN)\n");
    exit(1);
}
$raw = (string)stream_get_contents(STDIN);
if ($raw === '' || strlen($raw) > MAX_BYTES || str_contains($raw, "\0")) {
    fwrite(STDERR, "sql-guard REJECTED: empty, larger than 5 MB, or contains a NUL byte\n");
    exit(2);
}
if (preg_match('/^\s*(?:\\\\|delimiter\b|source\b|use\b|system\b|connect\b|tee\b|notee\b|pager\b|nopager\b|prompt\b|charset\b|help\b|status\b|rehash\b|print\b|edit\b|ego\b|go\b|exit\b|quit\b|clear\b|warnings\b|nowarning\b|\?)/im', $raw) === 1) {
    fwrite(STDERR, "sql-guard REJECTED: a line starts with a MariaDB client command (source, use, system, delimiter, ...)\n");
    exit(2);
}
try {
    $stmts = split_statements($raw);
} catch (RuntimeException $e) {
    fwrite(STDERR, 'sql-guard REJECTED: ' . $e->getMessage() . "\n");
    exit(2);
}
if (!$stmts) {
    fwrite(STDERR, "sql-guard REJECTED: no SQL statements found\n");
    exit(2);
}

$kinds = [];
$tuples = 0;
foreach ($stmts as $k => $st) {
    $no = $k + 1;
    $t = $st['skel'];
    if (preg_match('/[^\x20-\x7e]/', $t) === 1) {
        reject($no, $t, 'non-ASCII or control character outside a string literal');
    }
    $kind = harmless($st);
    if ($kind === null && $mode === 'migrations') {
        $tuple = '\(' . LIT . '(?:,' . LIT . ')*\)';
        $re = '/^INSERT INTO (?:`migrations`|migrations(?=[ (]))(?:\((?:`?[A-Za-z_]+`?)(?:,`?[A-Za-z_]+`?)*\))? ?VALUES' . $tuple . '(?:,' . $tuple . ')*$/i';
        if (preg_match($re, $t) === 1) {
            foreach ($st['strs'] as $s) {
                if (preg_match('/^[A-Za-z0-9_.: -]{1,100}$/', $s) !== 1) {
                    reject($no, $t, 'a string literal in the INSERT is not a plain migration name or timestamp');
                }
            }
            $tuples += preg_match_all('/\)(?:,|$)/', substr($t, (int)stripos($t, 'VALUES')));
            $kind = 'INSERT_migrations';
        }
    }
    if ($kind === null && $mode === 'structure') {
        $b = bare($t);
        $forbidden = '/\b(?:SELECT|INSERT|REPLACE|UPDATE|DELETE|LOAD|CALL|GRANT|REVOKE|TRUNCATE|RENAME|USE|SOURCE|DATABASE|SCHEMA|USER|OUTFILE|DUMPFILE|SLEEP|BENCHMARK|TRIGGER|PROCEDURE|FUNCTION|EVENT|VIEW|UNION|DIRECTORY|HANDLER|DO|PREPARE|EXECUTE|LOCK)\b/i';
        if (preg_match('/^DROP TABLE IF EXISTS `[^`]+`$/i', $t) === 1) {
            $kind = 'DROP_TABLE_IF_EXISTS';
        } elseif (preg_match('/^CREATE TABLE (?:IF NOT EXISTS )?`[^`]+`\(/i', $t) === 1) {
            if (preg_match($forbidden, $b) === 1) {
                reject($no, $t, 'CREATE TABLE contains a forbidden keyword (data, query or file operation)');
            }
            $kind = 'CREATE_TABLE';
        } elseif (preg_match('/^ALTER TABLE `[^`]+` (?:ADD|MODIFY|AUTO_INCREMENT|ENGINE|ROW_FORMAT|DEFAULT|COLLATE|COMMENT)\b/i', $t) === 1) {
            if (preg_match($forbidden, $b) === 1 || preg_match('/\bDROP\b/i', $b) === 1) {
                reject($no, $t, 'ALTER TABLE contains a forbidden keyword (only ADD / MODIFY / AUTO_INCREMENT / ENGINE ... are allowed)');
            }
            $kind = 'ALTER_TABLE';
        }
    }
    if ($kind === null) {
        reject($no, $t, $mode === 'migrations'
            ? 'only "INSERT INTO migrations ... VALUES (...)" and harmless SET/transaction statements are allowed in this file'
            : 'only DROP TABLE IF EXISTS, CREATE TABLE, ALTER TABLE (ADD/MODIFY/AUTO_INCREMENT/...) and harmless SET/transaction statements are allowed in this file');
    }
    $kinds[$kind] = ($kinds[$kind] ?? 0) + 1;
}
if ($mode === 'migrations') {
    if (($kinds['INSERT_migrations'] ?? 0) < 1) {
        fwrite(STDERR, "sql-guard REJECTED: the file holds no INSERT INTO migrations statement\n");
        exit(2);
    }
    if ($tuples < 1 || $tuples > 20) {
        fwrite(STDERR, "sql-guard REJECTED: unexpected number of migration rows ({$tuples}); expected the few rows of the live table\n");
        exit(2);
    }
} elseif (($kinds['CREATE_TABLE'] ?? 0) < 1) {
    fwrite(STDERR, "sql-guard REJECTED: the file holds no CREATE TABLE statement\n");
    exit(2);
}
ksort($kinds);
$parts = [];
foreach ($kinds as $kind => $cnt) {
    $parts[] = $kind . '=' . $cnt;
}
echo 'sql-guard OK mode=' . $mode . ' statements=' . count($stmts) . ' (' . implode(', ', $parts) . ')' . ($mode === 'migrations' ? ' rows=' . $tuples : '') . "\n";
exit(0);
