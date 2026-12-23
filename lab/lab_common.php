<?php
declare(strict_types=1);

/* Shared helpers for the lab runner. LAB ONLY. Prints and stores technical facts about synthetic data, never secrets. */

function parse_args(array $argv): array
{
    $out = [];
    foreach ($argv as $a) {
        if (str_contains($a, '=')) {
            [$k, $v] = explode('=', $a, 2);
            $out[$k] = $v;
        }
    }
    return $out;
}

/** Refuse to run against anything but the lab hosts. */
function lab_guard(): void
{
    $dsn = (string)getenv('DB_DSN');
    if (preg_match('/^mysql:host=(db|db_strict);dbname=rn_lab(;|$)/', $dsn) !== 1) {
        fwrite(STDERR, "lab_guard: DB_DSN is not the lab database; refusing.\n");
        exit(2);
    }
    $url = (string)getenv('LAB_APP_URL');
    if ($url !== '' && preg_match('#^http://(app|app_strict):8080$#', $url) !== 1) {
        fwrite(STDERR, "lab_guard: LAB_APP_URL is not a lab app host; refusing.\n");
        exit(2);
    }
    if ((string)getenv('RN_LAB_KEY') === '') {
        fwrite(STDERR, "lab_guard: RN_LAB_KEY missing.\n");
        exit(2);
    }
}

function lab_pdo(): PDO
{
    return new PDO((string)getenv('DB_DSN'), (string)getenv('DB_USER'), (string)getenv('DB_PASS'), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
}

function lab_log_path(): string
{
    return (string)(getenv('LAB_LOG') ?: '/lab/log/inject.log');
}

function log_size(): int
{
    clearstatcache();
    return is_file(lab_log_path()) ? (int)filesize(lab_log_path()) : 0;
}

/** @return array<int,array<string,mixed>> events appended after $offset */
function log_since(int $offset): array
{
    $p = lab_log_path();
    if (!is_file($p)) {
        return [];
    }
    $fh = fopen($p, 'rb');
    if ($fh === false) {
        return [];
    }
    fseek($fh, $offset);
    $out = [];
    while (($line = fgets($fh)) !== false) {
        $j = json_decode(trim($line), true);
        if (is_array($j)) {
            $out[] = $j;
        }
    }
    fclose($fh);
    return $out;
}

/** Each HTTP call gets its own client IP (lab-only, via TRUSTED_PROXY_HEADER) so rate limits do not interfere. */
function next_ip(): string
{
    static $n = 0;
    $n++;
    $base = (int)(hexdec(substr(bin2hex(random_bytes(2)), 0, 3)) % 200) + 20;
    return '10.' . $base . '.' . intdiv($n, 250) . '.' . ($n % 250 + 1);
}

/** @return array{code:int,json:?array,raw_len:int} */
function http(string $method, string $path, ?array $body = null, array $headers = []): array
{
    $base = (string)getenv('LAB_APP_URL');
    $ch = curl_init($base . $path);
    $h = array_merge(['Accept: application/json', 'X-Forwarded-For: ' . next_ip()], $headers);
    if ($body !== null) {
        $h[] = 'Content-Type: application/json';
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
    }
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $h, CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 30, CURLOPT_FOLLOWLOCATION => false,
    ]);
    $raw = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    $json = is_string($raw) ? json_decode($raw, true) : null;
    return ['code' => $code, 'json' => is_array($json) ? $json : null, 'raw_len' => is_string($raw) ? strlen($raw) : 0];
}

function arm_headers(?string $uuid): array
{
    if ($uuid === null) {
        return [];
    }
    return ['X-Lab-Key: ' . getenv('RN_LAB_KEY'), 'X-Lab-Uuid: ' . $uuid];
}

function err_code(array $r): ?string
{
    $e = $r['json']['error']['code'] ?? ($r['json']['error'] ?? null);
    return is_string($e) ? $e : null;
}

function is_uuid_v4(?string $s): bool
{
    return is_string($s) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $s) === 1;
}

/** Read-only picture of the tables the scenarios care about (synthetic data only). */
function db_snapshot(PDO $pdo): array
{
    $ids = array_map(static fn($r) => (string)$r['id'], $pdo->query('SELECT id FROM users ORDER BY id')->fetchAll());
    $tok = array_map(static fn($r) => (string)$r['user_id'], $pdo->query('SELECT user_id FROM tokens')->fetchAll());
    $st = $pdo->query("SELECT AUTO_INCREMENT AS a FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users'")->fetch();
    return ['ids' => $ids, 'tokens' => $tok, 'auto' => $st && $st['a'] !== null ? (string)$st['a'] : null];
}

function row_for_email(PDO $pdo, string $email): ?array
{
    $st = $pdo->prepare('SELECT id, CAST(created_at AS CHAR) AS created_at FROM users WHERE email = ?');
    $st->execute([$email]);
    $r = $st->fetch();
    return $r ? ['id' => (string)$r['id'], 'created_at' => (string)$r['created_at']] : null;
}

function new_email(): string
{
    return 'lab-' . bin2hex(random_bytes(5)) . '@lab.invalid';
}

function lab_password(): string
{
    return 'Lab-' . bin2hex(random_bytes(6));
}

/** Multiset difference: elements of $after that are not matched by an element of $before. */
function list_new(array $before, array $after): array
{
    $count = array_count_values($before);
    $new = [];
    foreach ($after as $v) {
        if (!empty($count[$v])) {
            $count[$v]--;
        } else {
            $new[] = $v;
        }
    }
    return $new;
}

/**
 * Register one synthetic account and observe everything. $uuid === null means: no injection (observe mode).
 * The session token is used in memory only and never stored or printed.
 */
function register_flow(string $label, ?string $uuid, ?string $email = null, bool $follow = true, ?string &$tokenOut = null): array
{
    $pdo = lab_pdo();
    $email = $email ?? new_email();
    $pw = lab_password();
    $before = db_snapshot($pdo);
    $off = log_size();
    $r = http('POST', '/api/v1/auth/register', ['email' => $email, 'password' => $pw, 'device' => 'lab'], arm_headers($uuid));
    $events = log_since($off);
    $after = db_snapshot($pdo);
    $row = row_for_email($pdo, $email);
    $token = is_string($r['json']['token'] ?? null) ? $r['json']['token'] : null;
    $respId = $r['json']['user']['id'] ?? null;
    $respId = is_scalar($respId) ? (string)$respId : null;
    $injected = array_values(array_filter($events, static fn($e) => ($e['ev'] ?? '') === 'INJECTED'));
    $observed = array_values(array_filter($events, static fn($e) => ($e['ev'] ?? '') === 'OBSERVED_UUID'));
    $out = [
        'label' => $label, 'email_domain' => 'lab.invalid', 'requested_uuid' => $uuid,
        'http_code' => $r['code'], 'error_code' => err_code($r),
        'resp_user_id' => $respId, 'resp_user_id_is_uuid' => is_uuid_v4($respId),
        'users_before' => count($before['ids']), 'users_after' => count($after['ids']),
        'tokens_before' => count($before['tokens']), 'tokens_after' => count($after['tokens']),
        'ids_before' => $before['ids'], 'auto_before' => $before['auto'], 'auto_after' => $after['auto'],
        'new_row' => $row, 'new_token_user_ids' => list_new($before['tokens'], $after['tokens']),
        'injection_valid' => $uuid === null ? null : (count($injected) === 1 && ($injected[0]['uuid'] ?? null) === $uuid),
        'observed_prefix_class' => $observed[0]['prefix_class'] ?? null,
        'events' => array_map(static fn($e) => array_diff_key($e, ['ts' => 1]), $events),
    ];
    if ($follow && $token !== null) {
        $auth = ['Authorization: Bearer ' . $token];
        $me = http('GET', '/api/v1/auth/me', null, $auth);
        $sy = http('POST', '/api/v1/sync', ['since' => 0, 'changes' => []], $auth);
        $out['me_code'] = $me['code'];
        $out['me_user_id_type'] = isset($me['json']['user']['id']) ? gettype($me['json']['user']['id']) : null;
        $out['sync_code'] = $sy['code'];
        $out['sync_error_code'] = err_code($sy);
    }
    if ($follow && $r['code'] === 201) {
        $lg = http('POST', '/api/v1/auth/login', ['email' => $email, 'password' => $pw, 'device' => 'lab']);
        $out['login_code'] = $lg['code'];
        $out['login_error_code'] = err_code($lg);
        $out['login_user_id_type'] = isset($lg['json']['user']['id']) ? gettype($lg['json']['user']['id']) : null;
    }
    $tokenOut = $token;
    return $out;
}

/** Numeric value MariaDB reads from the leading digits of "<first 8 hex>-" of a UUID (0 when there are none). */
function numeric_prefix_of(?string $uuid): ?int
{
    if ($uuid === null || strlen($uuid) < 9) {
        return null;
    }
    if (preg_match('/^\d+/', substr($uuid, 0, 8) . '-', $m) !== 1) {
        return 0;
    }
    $t = ltrim($m[0], '0');
    return $t === '' ? 0 : (int)$t;
}

/** Model of how a numeric prefix is read from "<first8hex>-" (used only for the fixed controlled UUIDs of the ctl scenarios). */
function predict_prefix(string $first8, array $ids): array
{
    $s = $first8 . '-';
    if (preg_match('/^\d+[eE][+-]?\d/', $s) === 1) {
        return ['class' => 'ambiguous_exponent', 'value' => null];
    }
    $v = 0;
    if (preg_match('/^(\d+)/', $s, $m) === 1) {
        $t = ltrim($m[1], '0');
        $v = $t === '' ? 0 : (int)$t;
    }
    if ($v === 0) {
        return ['class' => 'auto', 'value' => 0];
    }
    return ['class' => in_array((string)$v, $ids, true) ? 'collision_409' : 'explicit_id', 'value' => $v];
}

/**
 * Prediction for an ordinary (unarmed) registration from the coarse class logged by the injector. Only the two baselines of the lab
 * are understood: no accounts at all, or exactly the accounts 1..9. Any other id set gives 'unknown_prefix' (no prediction is invented).
 */
function predict_from_class(string $class, array $ids): string
{
    $n = array_map('intval', $ids);
    sort($n);
    $none = $n === [];
    $seed19 = $n === [1, 2, 3, 4, 5, 6, 7, 8, 9];
    if ($class === 'exp') {
        return 'ambiguous_exponent';
    }
    if ($class === 'zero') {
        return 'auto';
    }
    if ($class === 'd1_9') {
        return $seed19 ? 'collision_409' : ($none ? 'explicit_id' : 'unknown_prefix');
    }
    if ($class === 'big') {
        return ($none || $seed19) ? 'explicit_id' : 'unknown_prefix';
    }
    return 'unknown_prefix';
}

function observed_class(array $o, ?int $value): string
{
    if ($o['http_code'] === 409) {
        return 'collision_409';
    }
    if ($o['http_code'] === 201 && $o['new_row'] !== null) {
        $id = $o['new_row']['id'];
        if ($value !== null && $value !== 0 && $id === (string)$value) {
            return 'explicit_id';
        }
        if ($o['auto_before'] !== null && $id === $o['auto_before']) {
            return 'auto';
        }
        return 'other_row';
    }
    return 'other_http_' . $o['http_code'];
}

/** Lab-chosen, well-formed v4 UUID whose first hex character is a letter (a-f): numeric prefix 0, so it never collides with an id. */
function lab_uuid_v4_alpha(): string
{
    $b = random_bytes(16);
    $b[0] = chr((0xa0 + ((ord($b[0]) % 6) << 4)) | (ord($b[0]) & 0x0f));
    $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
    $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
}

/** Records one assertion. The prediction (expected) and the measurement (actual) are stored apart; checks only compares them. */
function assertion(array &$t, string $name, mixed $expected, mixed $actual): void
{
    $t['expected'][$name] = $expected;
    $t['actual'][$name] = $actual;
    $t['checks'][$name] = $expected === $actual;
}

function precondition(array &$t, string $name, bool $ok): void
{
    $t['preconditions'][$name] = $ok;
}

/** INVALID = a precondition failed (nothing can be concluded); FAIL = an assertion differs; PASS = all assertions equal their expectation. */
function verdict(array $t): string
{
    if (in_array(false, $t['preconditions'] ?? [], true)) {
        return 'INVALID';
    }
    if (($t['checks'] ?? []) === []) {
        return 'RECORDED';
    }
    return in_array(false, $t['checks'], true) ? 'FAIL' : 'PASS';
}

function emit(string $file, array $row): void
{
    $line = json_encode($row, JSON_UNESCAPED_SLASHES);
    echo $line . "\n";
    $dir = '/evidence';
    if (is_dir($dir) && is_writable($dir)) {
        file_put_contents($dir . '/' . preg_replace('/[^A-Za-z0-9_.-]/', '_', $file) . '.jsonl', $line . "\n", FILE_APPEND);
    }
}
