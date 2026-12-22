<?php
declare(strict_types=1);

/*
 * Scenario runner (LAB ONLY). Usage: php scenario.php <mode> [key=value ...]
 * Modes: probe-http | t0 | trial | ctl
 * Every result line is JSON about synthetic data. No token, hash or real data is ever printed or stored.
 * A prediction that does not match is a FINDING, not a failure of the experiment. Only an invalid injection
 * (injection_valid=false) or missing observations make a controlled scenario invalid.
 */
require __DIR__ . '/lab_common.php';

$mode = $argv[1] ?? '';
$args = parse_args(array_slice($argv, 2));
lab_guard();

/** Controlled UUIDs (well-formed v4). The first eight hex characters decide the numeric prefix. */
const UUIDS = [
    's2'  => '5a1b2c3d-1111-4222-8333-444455556666',   // prefix 5, followed by a letter
    's3'  => '5a1b2c3d-1111-4222-8333-444455556666',
    's4'  => 'a1b2c3d4-1111-4222-8333-444455556666',   // letter first
    's5a' => '0a1b2c3d-1111-4222-8333-444455556666',   // zero prefix
    's5b' => '00000000-1111-4222-8333-444455556666',
    's6'  => '12345678-1111-4222-8333-444455556666',   // multi-digit prefix
    's7'  => '1e5abcde-1111-4222-8333-444455556666',   // exponent-like prefix
    's8'  => '9e99abcd-1111-4222-8333-444455556666',   // overflow-like prefix (optional scenario)
];

function ev_count(array $events, string $name): int
{
    return count(array_filter($events, static fn($e) => ($e['ev'] ?? '') === $name));
}

switch ($mode) {
    case 'probe-http':
        // P-HTTP-1..4: the prepend file must run for real HTTP requests, also for static files.
        $off = log_size();
        $a = http('GET', '/api/v1/health');
        $b = http('GET', '/about.html');
        $ev = log_since($off);
        $starts = array_values(array_filter($ev, static fn($e) => ($e['ev'] ?? '') === 'REQUEST_START'));
        $res = [
            'mode' => 'probe-http', 'health_code' => $a['code'], 'static_code' => $b['code'], 'request_starts' => count($starts),
            'all_sapi_cli_server' => $starts !== [] && count(array_filter($starts, static fn($e) => ($e['sapi'] ?? '') === 'cli-server')) === count($starts),
            'ini_auto_prepend_file' => array_values(array_unique(array_map(static fn($e) => $e['auto_prepend_file'] ?? '', $starts))),
            'shadow_defined_all' => $starts !== [] && count(array_filter($starts, static fn($e) => !empty($e['shadow_defined']))) === count($starts),
            'static_request_logged' => count(array_filter($starts, static fn($e) => ($e['path'] ?? '') === '/about.html')) === 1,
        ];
        $res['p_http_pass'] = $res['request_starts'] === 2 && $res['all_sapi_cli_server'] && $res['shadow_defined_all'] && $res['static_request_logged'];
        emit($args['out'] ?? 'probe-http', $res);
        break;

    case 't0':
        $res = ['mode' => 't0'];
        // T0a: armed registration. Expected log order: INJECTED(16, AuthService::uuid) then DELEGATED(32, token).
        $uA = 'a1b2c3d4-aaaa-4bbb-8ccc-111122223333';
        $tokA = null;
        $a = register_flow('T0a', $uA, null, true, $tokA);
        $seq = array_values(array_filter($a['events'], static fn($e) => in_array($e['ev'] ?? '', ['INJECTED', 'DELEGATED'], true)));
        $res['T0a'] = [
            'injected_count' => ev_count($a['events'], 'INJECTED'),
            'sequence' => array_map(static fn($e) => ($e['ev'] ?? '') . ':' . ($e['length'] ?? '') . '@' . ($e['site'] ?? ''), $seq),
            'resp_user_id_equals_uuid' => $a['resp_user_id'] === $uA,
            'injection_valid' => $a['injection_valid'],
            'token_not_derived' => $tokA !== null && !str_contains((string)$tokA, str_replace('-', '', $uA)),
        ];
        // T0b: second registration with the SAME uuid and another email: both 201, tokens differ.
        $pdo = lab_pdo();
        $tokB = null;
        $b = register_flow('T0b', $uA, null, false, $tokB);
        $st = $pdo->prepare('SELECT COUNT(*) AS n, COUNT(DISTINCT token_hash) AS d FROM tokens WHERE user_id = ?');
        $st->execute([$uA]);
        $cnt = $st->fetch();
        $res['T0b'] = [
            'first_http' => $a['http_code'], 'second_http' => $b['http_code'],
            'tokens_for_uuid' => (int)$cnt['n'], 'distinct_token_hashes' => (int)$cnt['d'],
            'tokens_differ' => $tokA !== null && $tokB !== null && $tokA !== $tokB,
            'second_token_not_derived' => $tokB !== null && !str_contains((string)$tokB, str_replace('-', '', $uA)),
        ];
        // T0c: two unarmed registrations: random v4 UUIDs, zero INJECTED, observe events present.
        $c1 = register_flow('T0c1', null, null, false);
        $c2 = register_flow('T0c2', null, null, false);
        $res['T0c'] = [
            'uuid_shape_ok' => $c1['resp_user_id_is_uuid'] && $c2['resp_user_id_is_uuid'] || ($c1['http_code'] !== 201 || $c2['http_code'] !== 201),
            'uuids_differ' => $c1['resp_user_id'] !== $c2['resp_user_id'],
            'injected_total' => ev_count($c1['events'], 'INJECTED') + ev_count($c2['events'], 'INJECTED'),
            'observed_total' => ev_count($c1['events'], 'OBSERVED_UUID') + ev_count($c2['events'], 'OBSERVED_UUID'),
        ];
        // T0d: armed login of an unknown synthetic account: no INJECTED, armed_unused recorded. (On PHP 8.4 the dummy
        // hash may call random_bytes(16) from AuthPolicy: it must show up as DELEGATED/caller_mismatch.)
        $off = log_size();
        $lg = http('POST', '/api/v1/auth/login', ['email' => new_email(), 'password' => lab_password(), 'device' => 'lab'], arm_headers('b1b2b3b4-aaaa-4bbb-8ccc-111122223333'));
        $ev = log_since($off);
        $end = array_values(array_filter($ev, static fn($e) => ($e['ev'] ?? '') === 'REQUEST_END'));
        $res['T0d'] = [
            'http' => $lg['code'], 'injected' => ev_count($ev, 'INJECTED'),
            'armed_unused' => (bool)($end[0]['armed_unused'] ?? false),
            'delegated_16' => array_map(static fn($e) => ($e['site'] ?? '') . ':' . ($e['reason'] ?? ''), array_values(array_filter($ev, static fn($e) => ($e['ev'] ?? '') === 'DELEGATED' && ($e['length'] ?? 0) === 16))),
        ];
        // T-iso1: armed registration, then an unarmed one right after: the second must not inherit anything.
        $uI = 'b1b2b3b4-bbbb-4ccc-8ddd-111122223333';
        $i1 = register_flow('Tiso1a', $uI, null, false);
        $i2 = register_flow('Tiso1b', null, null, false);
        // T-iso2: armed request that never builds a UUID (login), then an unarmed registration.
        http('POST', '/api/v1/auth/login', ['email' => new_email(), 'password' => lab_password(), 'device' => 'lab'], arm_headers('c1c2c3c4-cccc-4ddd-8eee-111122223333'));
        $i3 = register_flow('Tiso2', null, null, false);
        $res['T_iso12'] = [
            'iso1_first_valid' => $i1['injection_valid'], 'iso1_second_injected' => ev_count($i2['events'], 'INJECTED'),
            'iso1_second_not_previous_uuid' => $i2['resp_user_id'] !== $uI,
            'iso2_next_injected' => ev_count($i3['events'], 'INJECTED'),
        ];
        // T-iso3: parallel armed registrations (only truly parallel when APP_WORKERS > 1).
        $mh = curl_multi_init();
        $hs = [];
        $uuids = [];
        for ($k = 0; $k < 6; $k++) {
            $u = sprintf('d%dd2d3d4-%04x-4ddd-8eee-%012x', $k, $k + 1, $k + 1);
            $uuids[$k] = $u;
            $ch = curl_init((string)getenv('LAB_APP_URL') . '/api/v1/auth/register');
            curl_setopt_array($ch, [
                CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60,
                CURLOPT_POSTFIELDS => json_encode(['email' => new_email(), 'password' => lab_password(), 'device' => 'lab']),
                CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json', 'X-Forwarded-For: ' . next_ip()], arm_headers($u)),
            ]);
            curl_multi_add_handle($mh, $ch);
            $hs[$k] = $ch;
        }
        do {
            $st = curl_multi_exec($mh, $active);
            if ($active) {
                curl_multi_select($mh, 1.0);
            }
        } while ($active && $st === CURLM_OK);
        $match = 0;
        foreach ($hs as $k => $ch) {
            $j = json_decode((string)curl_multi_getcontent($ch), true);
            if (is_array($j) && ($j['user']['id'] ?? null) === $uuids[$k]) {
                $match++;
            }
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
        }
        curl_multi_close($mh);
        $res['T_iso3'] = ['parallel_requests' => 6, 'responses_with_own_uuid' => $match, 'workers_env' => (string)getenv('PHP_CLI_SERVER_WORKERS')];
        $res['note'] = 'T0e (source hashes) is checked on the host with: scripts/lab.sh source-recheck';
        emit($args['out'] ?? 't0', $res);
        break;

    case 'trial':
        // One unarmed registration; the prefix seen by the injector (observe mode) gives a per-trial prediction.
        $o = register_flow($args['label'] ?? 'trial', null, null, true);
        $pred = $o['observed_prefix8'] !== null ? predict_prefix($o['observed_prefix8'], $o['ids_before']) : ['class' => 'unknown_prefix', 'value' => null];
        $obsClass = observed_class($o, $pred['value'] ?? null);
        $o['predicted_class'] = $pred['class'];
        $o['observed_class'] = $obsClass;
        $o['agrees'] = in_array($pred['class'], ['ambiguous_exponent', 'unknown_prefix'], true) ? null : $pred['class'] === $obsClass;
        unset($o['events']);
        emit($args['out'] ?? 'trial', $o);
        break;

    case 'ctl':
        $name = strtolower($args['name'] ?? '');
        if (!isset(UUIDS[$name])) {
            fwrite(STDERR, "unknown scenario name\n");
            exit(2);
        }
        $uuid = UUIDS[$name];
        $pdo = lab_pdo();
        $sess = (string)$pdo->query('SELECT @@SESSION.sql_mode AS m')->fetch()['m'];
        $strict = (($args['strict'] ?? '0') === '1');
        $first8 = substr($uuid, 0, 8);
        $special3 = ($name === 's3' && !$strict);   // S3 runs its own two-step flow below
        $o = $special3 ? ['ids_before' => [], 'new_row' => null, 'injection_valid' => null] : register_flow(($strict ? 's10-' : '') . $name, $uuid, null, true);
        $o['sql_mode'] = $sess;
        $o['model_prediction'] = predict_prefix($first8, $o['ids_before']);
        $row = $o['new_row'];
        $checks = [];
        if ($strict) {
            // S10: the primary criterion is "nothing inserted". The HTTP code is only recorded, never assumed.
            $checks = [
                'no_user_inserted' => $o['users_after'] === $o['users_before'] && $row === null,
                'no_token_inserted' => $o['tokens_after'] === $o['tokens_before'],
            ];
        } else {
            switch ($name) {
                case 's2':
                    $checks = [
                        'precondition_id5_absent' => !in_array('5', $o['ids_before'], true),
                        'http_201' => $o['http_code'] === 201, 'row_id_is_5' => $row !== null && $row['id'] === '5',
                        'resp_user_id_not_5' => $o['resp_user_id'] !== '5',
                        'token_user_id_is_uuid' => $o['new_token_user_ids'] === [$uuid],
                        'me_200' => ($o['me_code'] ?? null) === 200,
                    ];
                    break;
                case 's3':
                    $email = new_email();
                    $o2 = register_flow('s3-main', $uuid, $email, false);
                    $ctrl = register_flow('s3-control', 'a1b2c3d4-1111-4222-8333-444455556666', $email, false);
                    $o = $o2 + ['control_http' => $ctrl['http_code']];
                    $row = $o['new_row'];
                    $o['sql_mode'] = $sess;
                    $o['model_prediction'] = predict_prefix($first8, $o2['ids_before']);
                    $checks = [
                        'precondition_id5_present' => in_array('5', $o2['ids_before'], true),
                        'http_409_email_taken' => $o2['http_code'] === 409 && $o2['error_code'] === 'email_taken',
                        'users_unchanged' => $o2['users_after'] === $o2['users_before'],
                        'tokens_unchanged' => $o2['tokens_after'] === $o2['tokens_before'],
                        'no_row_for_email' => $o2['new_row'] === null,
                        'control_same_email_201' => $ctrl['http_code'] === 201,
                    ];
                    break;
                case 's4':
                    $checks = [
                        'http_201' => $o['http_code'] === 201,
                        'row_id_is_previous_auto_increment' => $row !== null && $row['id'] === $o['auto_before'],
                        'token_user_id_is_uuid' => $o['new_token_user_ids'] === [$uuid],
                        'me_401' => ($o['me_code'] ?? null) === 401,
                    ];
                    break;
                case 's5a':
                case 's5b':
                    $naovz = str_contains($sess, 'NO_AUTO_VALUE_ON_ZERO');
                    $checks = $naovz
                        ? ['mode_has_NO_AUTO_VALUE_ON_ZERO' => true, 'row_id_is_0' => $row !== null && $row['id'] === '0']
                        : ['mode_has_NO_AUTO_VALUE_ON_ZERO' => false, 'http_201' => $o['http_code'] === 201,
                           'row_id_is_previous_auto_increment' => $row !== null && $row['id'] === $o['auto_before']];
                    break;
                case 's6':
                    $checks = [
                        'http_201' => $o['http_code'] === 201, 'row_id_is_12345678' => $row !== null && $row['id'] === '12345678',
                        'auto_after_is_12345679' => $o['auto_after'] === '12345679', 'me_200' => ($o['me_code'] ?? null) === 200,
                    ];
                    break;
                default:
                    // s7, s8: record only, no prediction is made.
                    $checks = [];
            }
        }
        $o['created_at_is_zero_date'] = $row !== null ? str_starts_with($row['created_at'], '0000-00-00') : null;
        $o['checks'] = $checks;
        $o['injection_valid_required'] = true;
        $o['scenario_valid'] = $o['injection_valid'] === true;
        $o['prediction_confirmed'] = $checks === [] ? null : !in_array(false, $checks, true);
        unset($o['events']);
        emit($args['out'] ?? ('ctl-' . $name), $o);
        break;

    default:
        fwrite(STDERR, "usage: scenario.php probe-http|t0|trial|ctl [key=value]\n");
        exit(2);
}
