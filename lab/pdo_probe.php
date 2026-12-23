<?php
declare(strict_types=1);

/*
 * Scenario C probe. READ-ONLY. Prints types, versions and server settings only.
 * It never prints a row value (no id, no email, no hash). Run inside the lab network.
 * The PHP type of users.id is only observable when a row exists: run it after "scripts/lab.sh seed seed_1_9" (or read the types from ctl results);
 * on an empty table the fields users_id_type_conclusive / prepared_select_type_conclusive are false and the type is NOT known.
 */
require __DIR__ . '/lab_common.php';
$args = parse_args(array_slice($argv, 1));
lab_guard();

$report = [
    'php_version' => PHP_VERSION,
    'pdo_drivers' => PDO::getAvailableDrivers(),
    'mysqlnd_loaded' => extension_loaded('mysqlnd'),
    'runs' => [],
];

foreach ([false, true] as $emulate) {
    $pdo = new PDO((string)getenv('DB_DSN'), (string)getenv('DB_USER'), (string)getenv('DB_PASS'), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => $emulate,
    ]);
    $run = [
        'emulate_prepares' => $emulate,
        'server_version_attr' => $pdo->getAttribute(PDO::ATTR_SERVER_VERSION),
        'client_version_attr' => $pdo->getAttribute(PDO::ATTR_CLIENT_VERSION),
        'driver' => $pdo->getAttribute(PDO::ATTR_DRIVER_NAME),
    ];
    $m = $pdo->query('SELECT VERSION() AS v, @@SESSION.sql_mode AS s, @@GLOBAL.sql_mode AS g, @@init_connect AS i, @@character_set_server AS cs, @@collation_server AS col, @@time_zone AS tz')->fetch();
    $run['server_version'] = $m['v'];
    $run['session_sql_mode'] = $m['s'];
    $run['session_sql_mode_is_empty'] = $m['s'] === '';
    $run['session_has_NO_AUTO_VALUE_ON_ZERO'] = str_contains((string)$m['s'], 'NO_AUTO_VALUE_ON_ZERO');
    $run['global_sql_mode'] = $m['g'];
    $run['init_connect'] = $m['i'];
    $run['charset_server'] = $m['cs'];
    $run['collation_server'] = $m['col'];
    $run['time_zone'] = $m['tz'];

    $st = $pdo->query('SELECT id FROM users LIMIT 1');
    $meta = $st->getColumnMeta(0);
    $run['users_id_column_meta'] = [
        'native_type' => $meta['native_type'] ?? null, 'pdo_type' => $meta['pdo_type'] ?? null,
        'flags' => $meta['flags'] ?? null, 'len' => $meta['len'] ?? null,
    ];
    $row = $st->fetch();
    $run['users_id_php_type'] = $row === false ? 'no_rows' : gettype($row['id']);
    // Without a row the PHP type of users.id cannot be observed: the answer is then INCONCLUSIVE, never "fine".
    $run['users_id_type_conclusive'] = $row !== false;
    $run['users_rows'] = (int)$pdo->query('SELECT COUNT(*) AS c FROM users')->fetch()['c'];
    $c = $pdo->query('SELECT CAST(5 AS UNSIGNED) AS u')->fetch();
    $run['cast_unsigned_php_type'] = gettype($c['u']);
    $ps = $pdo->prepare('SELECT id FROM users WHERE id = ?');
    $ps->execute([5]);
    $pr = $ps->fetch();
    $run['prepared_select_php_type'] = $pr === false ? 'no_rows' : gettype($pr['id']);
    $run['prepared_select_type_conclusive'] = $pr !== false;   // needs a row with id 5 (seed_1_9)
    $report['runs'][] = $run;
}

$json = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
echo $json . "\n";
$out = $args['out'] ?? 'pdo_probe';
if (is_dir('/evidence') && is_writable('/evidence')) {
    file_put_contents('/evidence/' . preg_replace('/[^A-Za-z0-9_.-]/', '_', $out) . '.json', $json . "\n");
}
