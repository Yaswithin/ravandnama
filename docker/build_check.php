<?php
declare(strict_types=1);

/*
 * Build-time verification, run by docker/Dockerfile (RUN php /tmp/build_check.php).
 * The image build FAILS here, before any lab test can start, if something the lab relies on is missing.
 * Required: curl (+ curl_multi_*: lab_common.php and scenario.php), pdo_mysql on the mysqlnd driver
 * (PDO integer typing depends on it), json, hash, mbstring (the application calls mb_substr / mb_str_split),
 * ctype, and PHP 8.4.x.
 */

$need = ['curl', 'pdo_mysql', 'mysqlnd', 'json', 'hash', 'mbstring', 'ctype'];
$miss = array_values(array_filter($need, static fn(string $e): bool => !extension_loaded($e)));
if ($miss) {
    fwrite(STDERR, 'BUILD CHECK FAILED, missing extensions: ' . implode(',', $miss) . "\n");
    exit(1);
}
foreach (['curl_init', 'curl_setopt_array', 'curl_exec', 'curl_getinfo', 'curl_multi_init', 'curl_multi_add_handle',
          'curl_multi_exec', 'curl_multi_select', 'curl_multi_getcontent', 'curl_multi_remove_handle', 'curl_multi_close',
          'mb_substr', 'mb_str_split', 'hash_equals', 'random_bytes'] as $f) {
    if (!function_exists($f)) {
        fwrite(STDERR, "BUILD CHECK FAILED, missing function {$f}\n");
        exit(1);
    }
}
if (!in_array('mysql', PDO::getAvailableDrivers(), true)) {
    fwrite(STDERR, "BUILD CHECK FAILED, PDO driver mysql is absent\n");
    exit(1);
}
if (PHP_VERSION_ID < 80400 || PHP_VERSION_ID >= 80500) {
    fwrite(STDERR, 'BUILD CHECK FAILED, PHP ' . PHP_VERSION . " is not 8.4.x\n");
    exit(1);
}
echo 'build check ok: PHP ' . PHP_VERSION . ', curl ' . curl_version()['version']
    . ', PDO drivers ' . implode(',', PDO::getAvailableDrivers()) . "\n";
