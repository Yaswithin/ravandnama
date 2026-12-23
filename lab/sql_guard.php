<?php
declare(strict_types=1);

/*
 * LAB-ONLY SQL import guard. Usage:  php sql_guard.php <migrations|structure>   (SQL is read from STDIN)
 * Exit codes: 0 = accepted, 2 = rejected, 1 = usage error. It never connects to anything and never prints the SQL it reads
 * (only statement numbers, verbs and a reason), so a file that holds data cannot leak into a log.
 *
 * DEFAULT DENY, and "not conclusively valid" means "rejected": every doubt (unknown statement, unknown function, unbalanced
 * parentheses, truncated file, odd comment, odd character set) stops the import. Nothing is repaired or guessed.
 *
 * Each statement is parsed by a small tokenizer that follows the MariaDB client rules: string literals (backslash and doubled-quote
 * escapes), backtick identifiers, `-- ` and `#` comments, plain block comments, and executable comments (slash-star-bang and
 * slash-star-M-bang) whose content IS executed by the server. Executable comments are accepted only in a tiny safe form
 * (letters, digits, _ @ = , . + - space, no quote, no backtick, no comment marker, no backslash) and their content is validated like any statement.
 * A stray comment terminator, an unterminated string/identifier/comment, a backslash outside a string (client commands such as \!),
 * a line that starts with a client command (source, use, system, delimiter ...), a lone CR, a NUL byte, non-ASCII text outside
 * string literals/identifiers, and a last statement without its semicolon (truncation) are refused.
 * The statement skeleton (string literals replaced by 'S') must fully match one of the patterns below.
 *
 * mode "migrations" (schema/migrations-data.sql): the ONLY data statement allowed is a plain
 *    INSERT INTO migrations (columns) VALUES (literals), ...      (literals: 'text', number, NULL; no subselect, no function, no IGNORE, no ON DUPLICATE)
 *    plus harmless session SETs and transaction markers. The rows must be exactly the three expected migration names, each once
 *    (checked BEFORE anything is imported). The `name` column must be present when a tuple has more than one value; every other string
 *    value must be a date or date-time. UPDATE / DELETE / REPLACE / TRUNCATE / DROP / CREATE / ALTER / GRANT / SELECT / USE / LOAD / CALL ...
 *    are all refused, as is an INSERT into any other table.
 * mode "structure" (schema/live-structure.sql): only DROP TABLE IF EXISTS, CREATE TABLE and ALTER TABLE (ADD / MODIFY / AUTO_INCREMENT / ENGINE ...)
 *    plus the same SETs. Any data statement is refused; so are SELECT inside CREATE TABLE, triggers, views, procedures, events, users, grants,
 *    database-level statements, unknown engines, and any function call that is not a column type, key word or a short list of harmless defaults.
 *    The file must create the tables the application needs (users, tokens, records, login_attempts, migrations).
 */

const MAX_BYTES = 5 * 1024 * 1024;
const EXPECTED_NAMES = ['001_init.sql', '002_calendar_feed.sql', 'schema_doctor_v1'];
const REQUIRED_TABLES = ['users', 'tokens', 'records', 'login_attempts', 'migrations'];
const SAFE_CHARSETS = ['utf8mb4', 'utf8', 'utf8mb3', 'latin1', 'ascii', 'binary'];   // no multibyte-backslash character sets (gbk, sjis, big5 ...)
const LIT = "(?:'S'|-?\\d+(?:\\.\\d+)?|NULL)";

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
                // Executable comment: the server runs its content. Accept only a tiny safe alphabet, so that the guard and the
                // server cannot disagree about where the comment ends or what is inside it; then splice the content in.
                $inner = substr($sql, $i + strlen($m[0]), $end - $i - strlen($m[0]));
                if (preg_match('/^[A-Za-z0-9_@=,.+ \t\r\n;-]*$/', $inner) !== 1 || str_contains($inner, '--')) {
                    throw new RuntimeException('executable comment with characters outside the safe alphabet');
                }
                $sql = substr($sql, 0, $i) . ' ' . $inner . ' ' . substr($sql, $end + 2);
                $n = strlen($sql);
                continue;
            }
            $skel .= ' ';
            $i = $end + 2;
            continue;
        }
        if ($c === '*' && $i + 1 < $n && $sql[$i + 1] === '/') {
            throw new RuntimeException('stray comment terminator');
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
    if (trim((string)preg_replace('/\s+/', ' ', $skel)) !== '') {
        throw new RuntimeException('the last statement is not terminated by a semicolon (truncated file?)');
    }
    return $out;
}

/** @return string|null a kind label when the statement is a harmless session/transaction statement */
function harmless(array $st): ?string
{
    $t = $st['skel'];
    $charsets = implode('|', SAFE_CHARSETS);
    $coll = '(?:' . $charsets . ')_[A-Za-z0-9_]+';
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
    if (preg_match('/^SET NAMES (' . $charsets . ')(?: COLLATE ' . $coll . ')?$/i', $t) === 1) {
        return 'SET';
    }
    // saving a session value in a user variable: only from a system variable
    if (preg_match('/^SET @(?:OLD|saved)_[A-Za-z_]+=@@[A-Za-z_]+$/i', $t) === 1) {
        return 'SET';
    }
    // restoring a session value: only from a saved user variable, or a safe literal
    if (preg_match('/^SET (?:CHARACTER_SET_CLIENT|CHARACTER_SET_RESULTS|CHARACTER_SET_CONNECTION)=(?:@(?:OLD|saved)_[A-Za-z_]+|' . $charsets . ')$/i', $t) === 1) {
        return 'SET';
    }
    if (preg_match('/^SET COLLATION_CONNECTION=(?:@(?:OLD|saved)_[A-Za-z_]+|' . $coll . ')$/i', $t) === 1) {
        return 'SET';
    }
    if (preg_match('/^SET (?:FOREIGN_KEY_CHECKS|UNIQUE_CHECKS|AUTOCOMMIT)=(?:[01]|@(?:OLD|saved)_[A-Za-z_]+)$/i', $t) === 1) {
        return 'SET';
    }
    return null;
}

/** Skeleton with identifiers and string literals removed, and the harmless ON UPDATE / ON DELETE phrases neutralised. */
function bare(string $t): string
{
    $t = (string)preg_replace('/`(?:[^`]|``)*`/', 'I', $t);
    $t = (string)preg_replace("/'S'/", '', $t);
    return (string)preg_replace('/\bON (?:UPDATE|DELETE)\b/i', 'ON_X', $t);
}

function balanced(string $bare): bool
{
    $depth = 0;
    foreach (str_split($bare) as $ch) {
        if ($ch === '(') {
            $depth++;
        } elseif ($ch === ')') {
            if (--$depth < 0) {
                return false;
            }
        }
    }
    return $depth === 0;
}

function reject(int $no, string $skel, string $why): never
{
    $verb = strtoupper((string)strtok($skel, ' '));
    fwrite(STDERR, 'sql-guard REJECTED statement #' . $no . ' (' . preg_replace('/[^A-Z_]/', '?', substr($verb, 0, 20)) . '): ' . $why . "\n");
    exit(2);
}

function fail(string $why): never
{
    fwrite(STDERR, 'sql-guard REJECTED: ' . $why . "\n");
    exit(2);
}

/**
 * Parse the already pattern-checked INSERT into the migrations table.
 * @return array{0:?array<int,string>,1:array<int,array<int,array{0:string,1:?string}>>}
 */
function parse_insert(array $st): array
{
    $t = $st['skel'];
    $cols = null;
    if (preg_match('/^INSERT INTO (?:`migrations`|migrations)\(([^()]*)\) ?VALUES\(/i', $t, $m) === 1) {
        $cols = array_map(static fn(string $c): string => strtolower(trim($c, '` ')), explode(',', $m[1]));
    }
    if (preg_match('/VALUES(\(.*\))$/i', $t, $v) !== 1) {
        fail('cannot read the VALUES list');
    }
    preg_match_all('/\(([^()]*)\)/', $v[1], $tm);
    $q = 0;
    $tuples = [];
    foreach ($tm[1] as $inner) {
        $items = [];
        foreach (explode(',', $inner) as $it) {
            if ($it === "'S'") {
                $items[] = ['s', $st['strs'][$q++] ?? ''];
            } elseif (strtoupper($it) === 'NULL') {
                $items[] = ['n', null];
            } else {
                $items[] = ['i', $it];
            }
        }
        $tuples[] = $items;
    }
    if ($q !== count($st['strs'])) {
        fail('internal inconsistency while reading the VALUES list');
    }
    return [$cols, $tuples];
}

$mode = $argv[1] ?? '';
if (!in_array($mode, ['migrations', 'structure'], true)) {
    fwrite(STDERR, "usage: php sql_guard.php <migrations|structure>  (SQL on STDIN)\n");
    exit(1);
}
$raw = (string)stream_get_contents(STDIN);
if ($raw === '' || strlen($raw) > MAX_BYTES || str_contains($raw, "\0")) {
    fail('empty, larger than 5 MB, or contains a NUL byte');
}
if (preg_match('/\r(?!\n)/', $raw) === 1) {
    fail('a lone CR line ending is not accepted');
}
if (preg_match('/^\s*(?:\\\\|delimiter\b|source\b|use\b|system\b|connect\b|tee\b|notee\b|pager\b|nopager\b|prompt\b|charset\b|help\b|status\b|rehash\b|print\b|edit\b|ego\b|go\b|exit\b|quit\b|clear\b|warnings\b|nowarning\b|\?)/im', $raw) === 1) {
    fail('a line starts with a MariaDB client command (source, use, system, delimiter, ...)');
}
try {
    $stmts = split_statements($raw);
} catch (RuntimeException $e) {
    fail($e->getMessage());
}
if (!$stmts) {
    fail('no SQL statements found');
}

$kinds = [];
$names = [];
$rows = 0;
$created = [];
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
            [$cols, $tuples] = parse_insert($st);
            if ($cols !== null && (count($cols) !== count(array_unique($cols)) || !in_array('name', $cols, true))) {
                reject($no, $t, 'the column list must be unique and contain `name`');
            }
            foreach ($tuples as $items) {
                if ($cols === null) {
                    if (count($items) !== 1 || $items[0][0] !== 's') {
                        reject($no, $t, 'without a column list each row must be a single text value; export with complete inserts (column names)');
                    }
                    $names[] = (string)$items[0][1];
                    $rows++;
                    continue;
                }
                if (count($items) !== count($cols)) {
                    reject($no, $t, 'a row has a different number of values than the column list');
                }
                foreach ($items as $idx => [$type, $val]) {
                    if ($cols[$idx] === 'name') {
                        if ($type !== 's') {
                            reject($no, $t, 'the name value must be text');
                        }
                        $names[] = (string)$val;
                    } elseif ($type === 's' && preg_match('/^\d{4}-\d{2}-\d{2}(?: \d{2}:\d{2}:\d{2}(?:\.\d{1,6})?)?$/', (string)$val) !== 1) {
                        reject($no, $t, 'a non-name text value is not a date or date-time');
                    }
                }
                $rows++;
            }
            $kind = 'INSERT_migrations';
        }
    }
    if ($kind === null && $mode === 'structure') {
        $b = bare($t);
        $forbidden = '/\b(?:SELECT|INSERT|REPLACE|UPDATE|DELETE|LOAD|LOAD_FILE|CALL|GRANT|REVOKE|TRUNCATE|RENAME|USE|SOURCE|DATABASE|SCHEMA|USER|OUTFILE|DUMPFILE|SLEEP|BENCHMARK|GET_LOCK|RELEASE_LOCK|TRIGGER|PROCEDURE|FUNCTION|EVENT|VIEW|UNION|DIRECTORY|CONNECTION|TABLESPACE|HANDLER|DO|PREPARE|EXECUTE|LOCK)\b/i';
        $isCreate = preg_match('/^CREATE TABLE (?:IF NOT EXISTS )?`((?:[^`]|``)+)`\(/i', $t, $cm) === 1;
        $isAlter = preg_match('/^ALTER TABLE `(?:[^`]|``)+` (?:ADD|MODIFY|AUTO_INCREMENT|ENGINE|ROW_FORMAT|DEFAULT|COLLATE|COMMENT)\b/i', $t) === 1;
        if (preg_match('/^DROP TABLE IF EXISTS `(?:[^`]|``)+`$/i', $t) === 1) {
            $kind = 'DROP_TABLE_IF_EXISTS';
        } elseif ($isCreate || $isAlter) {
            if (preg_match($forbidden, $b) === 1) {
                reject($no, $t, 'contains a forbidden keyword (data, query, file or privilege operation)');
            }
            if ($isAlter && preg_match('/\bDROP\b/i', $b) === 1) {
                reject($no, $t, 'ALTER TABLE ... DROP is not allowed');
            }
            if (!balanced($b)) {
                reject($no, $t, 'unbalanced parentheses (truncated or malformed statement)');
            }
            if ($isCreate && preg_match('/\)[^()]*$/', $b) !== 1) {
                reject($no, $t, 'the CREATE TABLE body is not closed');
            }
            if (preg_match_all('/\bENGINE=([A-Za-z0-9_]+)/i', $b, $em) > 0) {
                foreach ($em[1] as $eng) {
                    if (!in_array(strtolower($eng), ['innodb', 'myisam', 'aria', 'memory'], true)) {
                        reject($no, $t, 'unsupported storage engine');
                    }
                }
            }
            $okFn = ['I', 'TINYINT', 'SMALLINT', 'MEDIUMINT', 'INT', 'INTEGER', 'BIGINT', 'DECIMAL', 'DEC', 'NUMERIC', 'FLOAT', 'DOUBLE', 'REAL', 'BIT',
                'CHAR', 'VARCHAR', 'BINARY', 'VARBINARY', 'TEXT', 'BLOB', 'DATETIME', 'TIMESTAMP', 'TIME', 'YEAR', 'ENUM', 'SET', 'KEY', 'INDEX',
                'UNIQUE', 'CHECK', 'DEFAULT', 'AS', 'CURRENT_TIMESTAMP', 'NOW', 'JSON_VALID', 'UUID'];
            if (preg_match_all('/\b([A-Za-z_][A-Za-z0-9_]*)\(/', $b, $fm) > 0) {
                foreach ($fm[1] as $fn) {
                    if (!in_array(strtoupper($fn), $okFn, true)) {
                        reject($no, $t, 'unsupported function or keyword before "(": ' . substr(preg_replace('/[^A-Za-z0-9_]/', '?', $fn), 0, 30));
                    }
                }
            }
            $kind = $isCreate ? 'CREATE_TABLE' : 'ALTER_TABLE';
            if ($isCreate) {
                $created[] = strtolower(str_replace('``', '`', $cm[1]));
            }
        }
    }
    if ($kind === null) {
        reject($no, $t, $mode === 'migrations'
            ? 'only "INSERT INTO migrations (...) VALUES (...)" and harmless SET/transaction statements are allowed in this file'
            : 'only DROP TABLE IF EXISTS, CREATE TABLE, ALTER TABLE (ADD/MODIFY/AUTO_INCREMENT/...) and harmless SET/transaction statements are allowed in this file');
    }
    $kinds[$kind] = ($kinds[$kind] ?? 0) + 1;
}
if ($mode === 'migrations') {
    if (($kinds['INSERT_migrations'] ?? 0) < 1) {
        fail('the file holds no INSERT INTO migrations statement');
    }
    $got = $names;
    $want = EXPECTED_NAMES;
    sort($got);
    sort($want);
    if ($rows !== 3 || $got !== $want) {
        fail('the migration rows are not exactly the three expected names, each once (rows=' . $rows . ', distinct names=' . count(array_unique($names)) . ', unexpected names=' . count(array_diff($names, EXPECTED_NAMES)) . ')');
    }
} else {
    $missing = array_values(array_diff(REQUIRED_TABLES, $created));
    if ($missing) {
        fail('CREATE TABLE is missing for: ' . implode(', ', $missing) . ' (incomplete or truncated structure export)');
    }
}
ksort($kinds);
$parts = [];
foreach ($kinds as $kind => $cnt) {
    $parts[] = $kind . '=' . $cnt;
}
echo 'sql-guard OK mode=' . $mode . ' statements=' . count($stmts) . ' (' . implode(', ', $parts) . ')' . ($mode === 'migrations' ? ' rows=' . $rows : '') . "\n";
exit(0);
