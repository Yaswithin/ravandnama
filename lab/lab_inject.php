<?php
declare(strict_types=1);

/*
 * LAB-ONLY UUID injector, loaded with: php -d auto_prepend_file=/lab/inject/lab_inject.php -S ...
 * It runs before the router on EVERY HTTP request of the built-in server and never edits the application source.
 *
 * Mechanism: the application calls random_bytes() without a leading backslash inside the namespace Ravandnama\Services.
 * PHP resolves such a call to Ravandnama\Services\random_bytes first and to the global function second. This file defines
 * the namespaced function. Every call that is not explicitly selected is passed to the global \random_bytes() unchanged.
 *
 * A call is replaced only when ALL of these hold:
 *   1. this request is armed (valid X-Lab-Key and a well-formed v4 X-Lab-Uuid header),
 *   2. the requested length is exactly 16,
 *   3. nothing was injected yet in this request,
 *   4. the calling function is Ravandnama\Services\AuthService::uuid.
 *
 * State lives only in $GLOBALS['__rn_lab'], rebuilt at the start of each request. Nothing else is kept between requests
 * (no file, no APCu, no static variable). The log file only records events; it is never read back as state.
 * Bytes of any call other than AuthService::uuid are never logged (tokens stay out of the log).
 */

namespace Ravandnama\LabInject {
    const UUID_V4 = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/';

    function log_event(string $ev, array $data = []): void
    {
        $file = (string)(\getenv('RN_LAB_LOG') ?: '/lab/log/inject.log');
        $rid = (string)($GLOBALS['__rn_lab']['rid'] ?? '-');
        $line = \json_encode(['ts' => \gmdate('c'), 'rid' => $rid, 'ev' => $ev] + $data, JSON_UNESCAPED_SLASHES);
        $fh = @\fopen($file, 'ab');
        if ($fh === false) {
            return;
        }
        if (\flock($fh, LOCK_EX)) {
            \fwrite($fh, $line . "\n");
            \flock($fh, LOCK_UN);
        }
        \fclose($fh);
    }

    /** @param array<int,array<string,mixed>> $bt debug_backtrace(IGNORE_ARGS, 2) taken inside the shadow function */
    function handle(int $length, array $bt): string
    {
        $s = &$GLOBALS['__rn_lab'];
        if (empty($s['enabled'])) {
            return \random_bytes($length);
        }
        $s['seq']++;
        $caller = $bt[1] ?? [];
        $class = (string)($caller['class'] ?? '');
        $func = (string)($caller['function'] ?? '');
        $callerOk = $class === 'Ravandnama\\Services\\AuthService' && $func === 'uuid';
        $pos = \strrpos($class, '\\');
        $short = ($pos === false ? $class : \substr($class, $pos + 1)) . (string)($caller['type'] ?? '::') . $func;
        $site = \basename((string)($bt[0]['file'] ?? '?')) . ':' . (int)($bt[0]['line'] ?? 0);

        if ($s['armed'] && $length === 16 && $callerOk && !$s['consumed']) {
            $s['consumed'] = true;
            $s['injected']++;
            log_event('INJECTED', ['seq' => $s['seq'], 'length' => $length, 'site' => $site, 'caller' => $short, 'uuid' => $s['uuid']]);
            return (string)\hex2bin(\str_replace('-', '', (string)$s['uuid']));
        }

        $bytes = \random_bytes($length);
        if (!$s['armed'] && $length === 16 && $callerOk) {
            // Observe mode: genuine random bytes, only the first four bytes (the UUID prefix) are written down.
            $s['observed']++;
            log_event('OBSERVED_UUID', ['seq' => $s['seq'], 'site' => $site, 'caller' => $short, 'prefix8' => \bin2hex(\substr($bytes, 0, 4))]);
            return $bytes;
        }
        $reason = 'not_armed';
        if ($s['armed']) {
            $reason = $length !== 16 ? 'length' : (!$callerOk ? 'caller_mismatch' : 'already_consumed');
        }
        $s['delegated']++;
        log_event('DELEGATED', ['seq' => $s['seq'], 'length' => $length, 'site' => $site, 'caller' => $short, 'reason' => $reason]);
        return $bytes;
    }
}

namespace Ravandnama\Services {
    /** The shadow of the global function, only for code in this namespace. */
    function random_bytes(int $length): string
    {
        return \Ravandnama\LabInject\handle($length, \debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2));
    }
}

namespace {
    (static function (): void {
        $enabled = \getenv('RN_LAB') === '1' && (string)\getenv('RN_LAB_KEY') !== '';
        $GLOBALS['__rn_lab'] = [
            'enabled' => $enabled, 'rid' => \bin2hex(\random_bytes(4)), 'armed' => false, 'uuid' => null,
            'consumed' => false, 'seq' => 0, 'injected' => 0, 'observed' => 0, 'delegated' => 0,
        ];
        if (!$enabled) {
            return;
        }
        $key = (string)($_SERVER['HTTP_X_LAB_KEY'] ?? '');
        $uuid = \strtolower((string)($_SERVER['HTTP_X_LAB_UUID'] ?? ''));
        if ($key !== '' || $uuid !== '') {
            if (!\hash_equals((string)\getenv('RN_LAB_KEY'), $key)) {
                \Ravandnama\LabInject\log_event('ARM_REJECTED', ['reason' => 'key']);
            } elseif ($uuid === '' || \preg_match(\Ravandnama\LabInject\UUID_V4, $uuid) !== 1) {
                \Ravandnama\LabInject\log_event('ARM_REJECTED', ['reason' => 'uuid_format']);
            } else {
                $GLOBALS['__rn_lab']['armed'] = true;
                $GLOBALS['__rn_lab']['uuid'] = $uuid;
            }
        }
        $path = (string)(\parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) ?: '');
        \Ravandnama\LabInject\log_event('REQUEST_START', [
            'sapi' => PHP_SAPI, 'method' => (string)($_SERVER['REQUEST_METHOD'] ?? ''), 'path' => $path,
            'auto_prepend_file' => (string)\ini_get('auto_prepend_file'),
            'shadow_defined' => \function_exists('Ravandnama\\Services\\random_bytes'),
            'armed' => $GLOBALS['__rn_lab']['armed'],
        ]);
        \register_shutdown_function(static function (): void {
            $s = $GLOBALS['__rn_lab'] ?? [];
            \Ravandnama\LabInject\log_event('REQUEST_END', [
                'injected' => (int)($s['injected'] ?? 0), 'observed' => (int)($s['observed'] ?? 0),
                'delegated' => (int)($s['delegated'] ?? 0), 'armed_unused' => !empty($s['armed']) && empty($s['consumed']),
            ]);
        });
    })();
}
