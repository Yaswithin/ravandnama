<?php
declare(strict_types=1);

/*
 * Scenario runner (LAB ONLY). Usage: php scenario.php <mode> [key=value ...]
 * Modes: probe-http | t0 | trial | ctl
 * Every result line is JSON about synthetic data. No token, hash, password or real data is printed or stored.
 *
 * Result vocabulary (see docs/SCENARIOS.fa.txt):
 *   preconditions : things that must hold for the experiment to mean anything (injection really happened, a real HTTP answer arrived,
 *                   the database has the expected mode and baseline). If one is false the status is INVALID and NOTHING is concluded.
 *   expected      : the prediction, written before looking at the result.
 *   actual        : what was measured. Kept apart from "expected".
 *   checks        : expected === actual, per name.
 * t0 / probe-http (infrastructure assertions): status PASS or FAIL or INVALID; exit code 0 only for PASS.
 * ctl (behaviour predictions about the application): status CONFIRMED, MISMATCH (a FINDING, not a tool failure) or RECORDED (no prediction made)
 *   or INVALID; exit code 3 only for INVALID. A failed HTTP call or a missing answer can never produce PASS/CONFIRMED.
 */
require __DIR__ . '/lab_common.php';

$mode = $argv[1] ?? '';
$args = parse_args(array_slice($argv, 2));
lab_guard();

/** Pinned to the source with the hash in EXPECTED_SOURCE_SHA256 (app/Services/AuthService.php). Re-read both lines for any other source. */
const SITE_UUID = 'AuthService.php:225';    // $b = random_bytes(16);  inside private static function uuid()
const SITE_TOKEN = 'AuthService.php:171';   // $token = bin2hex(random_bytes(32));  inside issueToken()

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

function ev_list(array $events, string $name): array
{
    return array_values(array_filter($events, static fn($e) => ($e['ev'] ?? '') === $name));
}

/** Finish an infrastructure test: PASS only if there are assertions, no precondition failed and every check holds. */
function finish_infra(array $t): array
{
    $v = verdict($t);
    $t['status'] = $v === 'RECORDED' ? 'FAIL' : $v;   // an infrastructure test without assertions is a bug, never a pass
    return $t;
}

function runner_sql_mode(): string
{
    return (string)lab_pdo()->query('SELECT @@SESSION.sql_mode AS m')->fetch()['m'];
}

switch ($mode) {
    case 'probe-http':
        // P-HTTP-1..4: the prepend file must run for real HTTP requests, also for static files.
        $off = log_size();
        $a = http('GET', '/api/v1/health');
        $b = http('GET', '/about.html');
        $ev = log_since($off);
        $starts = ev_list($ev, 'REQUEST_START');
        $t = ['mode' => 'probe-http', 'preconditions' => [], 'expected' => [], 'actual' => [], 'checks' => []];
        precondition($t, 'http_answers_received', $a['code'] > 0 && $b['code'] > 0);
        precondition($t, 'log_readable', is_file(lab_log_path()));
        $t['recorded'] = ['health_code' => $a['code'], 'static_code' => $b['code']];
        assertion($t, 'request_starts_logged', 2, count($starts));
        assertion($t, 'sapi_cli_server_for_all', true, $starts !== [] && count(array_filter($starts, static fn($e) => ($e['sapi'] ?? '') === 'cli-server')) === count($starts));
        assertion($t, 'auto_prepend_file_ini', ['/lab/inject/lab_inject.php'], array_values(array_unique(array_map(static fn($e) => $e['auto_prepend_file'] ?? '', $starts))));
        assertion($t, 'shadow_function_defined_for_all', true, $starts !== [] && count(array_filter($starts, static fn($e) => !empty($e['shadow_defined']))) === count($starts));
        assertion($t, 'static_request_also_logged', 1, count(array_filter($starts, static fn($e) => ($e['path'] ?? '') === '/about.html')));
        $t = finish_infra($t);
        emit($args['out'] ?? 'probe-http', $t);
        exit($t['status'] === 'PASS' ? 0 : 1);

    case 't0':
        $res = ['mode' => 't0', 'tests' => []];
        $sess = runner_sql_mode();
        $pdo = lab_pdo();
        $base = ['preconditions' => [], 'expected' => [], 'actual' => [], 'checks' => []];
        $naovzOff = !str_contains($sess, 'NO_AUTO_VALUE_ON_ZERO');   // with it, id 0 would be stored and a second 0 would collide

        // T0a: armed registration with a fresh lab-chosen UUID (letter first, numeric prefix 0, so no id can collide).
        $uA = lab_uuid_v4_alpha();
        $tokA = null;
        $a = register_flow('T0a', $uA, null, true, $tokA);
        $seq = array_map(static fn($e) => ($e['ev'] ?? '') . ':' . ($e['length'] ?? '') . '@' . ($e['site'] ?? ''), array_values(array_filter($a['events'], static fn($e) => in_array($e['ev'] ?? '', ['INJECTED', 'DELEGATED'], true))));
        $inj = ev_list($a['events'], 'INJECTED');
        $t = $base;
        precondition($t, 'runner_session_without_NO_AUTO_VALUE_ON_ZERO', $naovzOff);
        precondition($t, 'http_answer_received', $a['http_code'] > 0);
        assertion($t, 'register_http_201', 201, $a['http_code']);
        assertion($t, 'injected_count', 1, count($inj));
        assertion($t, 'injection_valid', true, $a['injection_valid']);
        assertion($t, 'injected_caller', 'AuthService::uuid', $inj[0]['caller'] ?? null);
        assertion($t, 'event_sequence', ['INJECTED:16@' . SITE_UUID, 'DELEGATED:32@' . SITE_TOKEN], $seq);
        assertion($t, 'response_user_id_is_injected_uuid', $uA, $a['resp_user_id']);
        assertion($t, 'token_row_user_id_is_injected_uuid', [$uA], $a['new_token_user_ids']);
        assertion($t, 'token_not_derived_from_uuid', true, $tokA !== null && !str_contains((string)$tokA, str_replace('-', '', $uA)));
        $res['tests']['T0a'] = finish_infra($t);

        // T0b: second registration with the SAME uuid and another email: both 201, tokens differ.
        $tokB = null;
        $b = register_flow('T0b', $uA, null, false, $tokB);
        $st = $pdo->prepare('SELECT COUNT(*) AS n, COUNT(DISTINCT token_hash) AS d FROM tokens WHERE user_id = ?');
        $st->execute([$uA]);
        $cnt = $st->fetch();
        $t = $base;
        precondition($t, 'runner_session_without_NO_AUTO_VALUE_ON_ZERO', $naovzOff);
        precondition($t, 'T0a_registered_first', $a['http_code'] === 201);
        precondition($t, 'http_answer_received', $b['http_code'] > 0);
        assertion($t, 'second_register_http_201', 201, $b['http_code']);
        assertion($t, 'second_injection_valid', true, $b['injection_valid']);
        assertion($t, 'tokens_for_uuid', 2, (int)$cnt['n']);
        assertion($t, 'distinct_token_hashes', 2, (int)$cnt['d']);
        assertion($t, 'tokens_differ', true, $tokA !== null && $tokB !== null && $tokA !== $tokB);
        assertion($t, 'second_token_not_derived', true, $tokB !== null && !str_contains((string)$tokB, str_replace('-', '', $uA)));
        $res['tests']['T0b'] = finish_infra($t);

        // T0c: two unarmed registrations: random v4 UUIDs, zero INJECTED, one observe event each.
        $c1 = register_flow('T0c1', null, null, false);
        $c2 = register_flow('T0c2', null, null, false);
        $t = $base;
        precondition($t, 'http_answers_received', $c1['http_code'] > 0 && $c2['http_code'] > 0);
        assertion($t, 'both_register_http_201', [201, 201], [$c1['http_code'], $c2['http_code']]);
        assertion($t, 'uuid_shape_ok', true, $c1['http_code'] === 201 && $c2['http_code'] === 201 && $c1['resp_user_id_is_uuid'] && $c2['resp_user_id_is_uuid']);
        assertion($t, 'uuids_differ', true, $c1['resp_user_id'] !== null && $c2['resp_user_id'] !== null && $c1['resp_user_id'] !== $c2['resp_user_id']);
        assertion($t, 'injected_total', 0, ev_count($c1['events'], 'INJECTED') + ev_count($c2['events'], 'INJECTED'));
        assertion($t, 'observed_each', [1, 1], [ev_count($c1['events'], 'OBSERVED_UUID'), ev_count($c2['events'], 'OBSERVED_UUID')]);
        assertion($t, 'prefix_class_logged', true, in_array($c1['observed_prefix_class'], ['zero', 'd1_9', 'big', 'exp'], true) && in_array($c2['observed_prefix_class'], ['zero', 'd1_9', 'big', 'exp'], true));
        $res['tests']['T0c'] = finish_infra($t);

        // T0d: armed login of an unknown synthetic account: no INJECTED, armed_unused recorded. (On PHP 8.4 the dummy
        // hash may call random_bytes(16) from AuthPolicy: it must show up as DELEGATED/caller_mismatch, or not at all.)
        $off = log_size();
        $lg = http('POST', '/api/v1/auth/login', ['email' => new_email(), 'password' => lab_password(), 'device' => 'lab'], arm_headers(lab_uuid_v4_alpha()));
        $ev = log_since($off);
        $end = ev_list($ev, 'REQUEST_END');
        $d16 = array_values(array_filter(ev_list($ev, 'DELEGATED'), static fn($e) => ($e['length'] ?? 0) === 16));
        $t = $base;
        precondition($t, 'http_answer_received', $lg['code'] > 0);
        assertion($t, 'login_http_401', 401, $lg['code']);
        assertion($t, 'login_error_code', 'invalid_credentials', err_code($lg));
        assertion($t, 'injected', 0, ev_count($ev, 'INJECTED'));
        assertion($t, 'request_end_logged', 1, count($end));
        assertion($t, 'armed_unused', true, (bool)($end[0]['armed_unused'] ?? false));
        assertion($t, 'every_delegated_16_is_caller_mismatch', true, count(array_filter($d16, static fn($e) => ($e['reason'] ?? '') === 'caller_mismatch')) === count($d16));
        $t['recorded'] = ['delegated_16_sites' => array_map(static fn($e) => ($e['site'] ?? '') . ':' . ($e['reason'] ?? ''), $d16)];
        $res['tests']['T0d'] = finish_infra($t);

        // T-iso1: armed registration, then an unarmed one right after: the second must not inherit anything.
        $uI = lab_uuid_v4_alpha();
        $i1 = register_flow('Tiso1a', $uI, null, false);
        $i2 = register_flow('Tiso1b', null, null, false);
        $t = $base;
        precondition($t, 'http_answers_received', $i1['http_code'] > 0 && $i2['http_code'] > 0);
        precondition($t, 'runner_session_without_NO_AUTO_VALUE_ON_ZERO', $naovzOff);
        assertion($t, 'both_http_201', [201, 201], [$i1['http_code'], $i2['http_code']]);
        assertion($t, 'first_injection_valid', true, $i1['injection_valid']);
        assertion($t, 'second_injected', 0, ev_count($i2['events'], 'INJECTED'));
        assertion($t, 'second_response_is_fresh_uuid', true, $i2['resp_user_id_is_uuid'] && $i2['resp_user_id'] !== $uI);
        assertion($t, 'second_observed', 1, ev_count($i2['events'], 'OBSERVED_UUID'));
        $res['tests']['T_iso1'] = finish_infra($t);

        // T-iso2: armed request that never builds a UUID (login), then an unarmed registration.
        $uC = lab_uuid_v4_alpha();
        $off = log_size();
        $lg2 = http('POST', '/api/v1/auth/login', ['email' => new_email(), 'password' => lab_password(), 'device' => 'lab'], arm_headers($uC));
        $evL = log_since($off);
        $i3 = register_flow('Tiso2', null, null, false);
        $t = $base;
        precondition($t, 'http_answers_received', $lg2['code'] > 0 && $i3['http_code'] > 0);
        assertion($t, 'armed_login_http_401', 401, $lg2['code']);
        assertion($t, 'armed_login_injected', 0, ev_count($evL, 'INJECTED'));
        assertion($t, 'next_register_http_201', 201, $i3['http_code']);
        assertion($t, 'next_injected', 0, ev_count($i3['events'], 'INJECTED'));
        assertion($t, 'next_response_is_fresh_uuid', true, $i3['resp_user_id_is_uuid'] && $i3['resp_user_id'] !== $uC);
        assertion($t, 'next_observed', 1, ev_count($i3['events'], 'OBSERVED_UUID'));
        $res['tests']['T_iso2'] = finish_infra($t);

        // T-iso3: parallel armed registrations (truly parallel only when APP_WORKERS > 1; the result says which).
        $workers = (int)getenv('PHP_CLI_SERVER_WORKERS');
        $off = log_size();
        $mh = curl_multi_init();
        $hs = [];
        $uuids = [];
        for ($k = 0; $k < 6; $k++) {
            $u = lab_uuid_v4_alpha();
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
            $stm = curl_multi_exec($mh, $active);
            if ($active) {
                curl_multi_select($mh, 1.0);
            }
        } while ($active && $stm === CURLM_OK);
        $codes = [];
        $own = 0;
        foreach ($hs as $k => $ch) {
            $codes[$k] = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $j = json_decode((string)curl_multi_getcontent($ch), true);
            if (is_array($j) && ($j['user']['id'] ?? null) === $uuids[$k]) {
                $own++;
            }
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
        }
        curl_multi_close($mh);
        $evP = log_since($off);
        $injU = array_map(static fn($e) => (string)($e['uuid'] ?? ''), ev_list($evP, 'INJECTED'));
        $tokOk = 0;
        $q = $pdo->prepare('SELECT COUNT(*) AS n FROM tokens WHERE user_id = ?');
        foreach ($uuids as $u) {
            $q->execute([$u]);
            if ((int)$q->fetch()['n'] === 1) {
                $tokOk++;
            }
        }
        $sortedU = $uuids;
        sort($sortedU);
        sort($injU);
        $t = $base;
        precondition($t, 'runner_session_without_NO_AUTO_VALUE_ON_ZERO', $naovzOff);
        precondition($t, 'http_answers_received', !in_array(0, $codes, true));
        assertion($t, 'all_http_201', [201, 201, 201, 201, 201, 201], $codes);
        assertion($t, 'each_response_has_its_own_uuid', 6, $own);
        assertion($t, 'injected_uuids_equal_requested', $sortedU, $injU);
        assertion($t, 'one_token_per_uuid', 6, $tokOk);
        $t['recorded'] = ['workers' => $workers, 'parallel_effective' => $workers > 1,
            'note' => $workers > 1 ? 'requests overlapped in separate worker processes' : 'APP_WORKERS=1: requests were served one after another, isolation under parallelism is NOT shown'];
        $res['tests']['T_iso3'] = finish_infra($t);

        $statuses = array_map(static fn($x) => $x['status'], $res['tests']);
        $res['overall'] = in_array('INVALID', $statuses, true) ? 'INVALID' : (in_array('FAIL', $statuses, true) ? 'FAIL' : 'PASS');
        $res['note'] = 'T0e (source hashes) is checked on the host with: scripts/lab.sh source-recheck';
        emit($args['out'] ?? 't0', $res);
        exit($res['overall'] === 'PASS' ? 0 : 1);

    case 'trial':
        // One unarmed registration; the coarse prefix class seen by the injector (observe mode) gives a per-trial prediction.
        $o = register_flow($args['label'] ?? 'trial', null, null, true);
        $cls = $o['observed_prefix_class'];
        $predicted = $cls !== null ? predict_from_class($cls, $o['ids_before']) : 'unknown_prefix';
        $obsClass = observed_class($o, numeric_prefix_of($o['resp_user_id']));
        $o['predicted_class'] = $predicted;
        $o['observed_class'] = $obsClass;
        $o['observation_valid'] = $o['http_code'] > 0 && $cls !== null;
        $o['agrees'] = (!$o['observation_valid'] || in_array($predicted, ['ambiguous_exponent', 'unknown_prefix'], true)) ? null : $predicted === $obsClass;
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
        $sess = runner_sql_mode();
        $strict = (($args['strict'] ?? '0') === '1');
        $sessUp = strtoupper($sess);
        $isStrictMode = str_contains($sessUp, 'STRICT_TRANS_TABLES') || str_contains($sessUp, 'STRICT_ALL_TABLES');
        $naovz = str_contains($sessUp, 'NO_AUTO_VALUE_ON_ZERO');
        $first8 = substr($uuid, 0, 8);
        $t = ['preconditions' => [], 'expected' => [], 'actual' => [], 'checks' => []];
        // The runner's session is used as a proxy for the application's PDO session (same server defaults in the lab; pdo_probe shows both).
        precondition($t, 'stack_matches_scenario_mode', $strict ? $isStrictMode : !$isStrictMode);

        if ($name === 's3' && !$strict) {
            // S3: id collision. A NEW e-mail is registered with a UUID whose numeric prefix (5) is already an id; then the SAME e-mail with a harmless UUID.
            $email = new_email();
            $o = register_flow('s3-main', $uuid, $email, false);
            $ctrl = register_flow('s3-control', 'a1b2c3d4-1111-4222-8333-444455556666', $email, false);
            $o['control_http'] = $ctrl['http_code'];
            $o['control_injection_valid'] = $ctrl['injection_valid'];
            precondition($t, 'control_injection_valid', $ctrl['injection_valid'] === true);
        } else {
            $o = register_flow(($strict ? 's10-' : '') . $name, $uuid, null, true);
        }
        $row = $o['new_row'];
        $o['sql_mode'] = $sess;
        $o['model_prediction'] = predict_prefix($first8, $o['ids_before']);
        precondition($t, 'http_answer_received', $o['http_code'] > 0);
        precondition($t, 'injection_valid', $o['injection_valid'] === true);   // the app really reached AuthService::uuid and got our UUID

        if ($strict) {
            // S10: the primary criterion is "nothing inserted". The HTTP code is only recorded, never assumed.
            // It counts only because the injection proves the request reached the UUID/insert step (precondition above).
            assertion($t, 'no_user_inserted', true, $o['users_after'] === $o['users_before'] && $row === null);
            assertion($t, 'no_token_inserted', true, $o['tokens_after'] === $o['tokens_before']);
            $t['recorded'] = ['http_code' => $o['http_code'], 'error_code' => $o['error_code']];
        } else {
            switch ($name) {
                case 's2':
                    precondition($t, 'id5_absent_before', !in_array('5', $o['ids_before'], true));
                    assertion($t, 'http_201', 201, $o['http_code']);
                    assertion($t, 'row_id', '5', $row['id'] ?? null);
                    assertion($t, 'response_user_id_is_uuid_not_row_id', $uuid, $o['resp_user_id']);
                    assertion($t, 'token_user_ids', [$uuid], $o['new_token_user_ids']);
                    assertion($t, 'me_http', 200, $o['me_code'] ?? null);
                    break;
                case 's3':
                    precondition($t, 'id5_present_before', in_array('5', $o['ids_before'], true));
                    assertion($t, 'main_http', 409, $o['http_code']);
                    assertion($t, 'main_error_code', 'email_taken', $o['error_code']);
                    assertion($t, 'users_unchanged', true, $o['users_after'] === $o['users_before']);
                    assertion($t, 'tokens_unchanged', true, $o['tokens_after'] === $o['tokens_before']);
                    assertion($t, 'no_row_for_email', true, $row === null);
                    assertion($t, 'control_same_email_http', 201, $o['control_http']);
                    break;
                case 's4':
                    assertion($t, 'http_201', 201, $o['http_code']);
                    assertion($t, 'row_id_is_previous_auto_increment', $o['auto_before'], $row['id'] ?? null);
                    assertion($t, 'token_user_ids', [$uuid], $o['new_token_user_ids']);
                    assertion($t, 'me_http', 401, $o['me_code'] ?? null);
                    break;
                case 's5a':
                case 's5b':
                    $t['recorded'] = ['no_auto_value_on_zero' => $naovz];
                    assertion($t, 'http_201', 201, $o['http_code']);
                    // With NO_AUTO_VALUE_ON_ZERO a zero id is stored as 0; without it, zero means "next auto-increment".
                    assertion($t, 'row_id', $naovz ? '0' : $o['auto_before'], $row['id'] ?? null);
                    break;
                case 's6':
                    assertion($t, 'http_201', 201, $o['http_code']);
                    assertion($t, 'row_id', '12345678', $row['id'] ?? null);
                    assertion($t, 'auto_after', '12345679', $o['auto_after']);
                    assertion($t, 'me_http', 200, $o['me_code'] ?? null);
                    break;
                default:
                    // s7, s8: record only, no prediction is made (the string-to-integer rule for an exponent prefix is not certain).
                    break;
            }
            if (in_array($name, ['s2', 's4', 's5a', 's5b', 's6'], true)) {
                // S9: a millisecond integer into DATETIME(6) in a non-strict session is expected to be stored as a zero date.
                assertion($t, 'S9_created_at_zero_date', true, $row !== null ? str_starts_with($row['created_at'], '0000-00-00') : null);
            }
        }
        $o['created_at_is_zero_date'] = $row !== null ? str_starts_with($row['created_at'], '0000-00-00') : null;
        unset($o['events']);
        $t['status'] = match (verdict($t)) {
            'INVALID' => 'INVALID', 'RECORDED' => 'RECORDED', 'PASS' => 'CONFIRMED', default => 'MISMATCH',
        };
        $t['prediction_confirmed'] = $t['status'] === 'CONFIRMED' ? true : ($t['status'] === 'MISMATCH' ? false : null);
        emit($args['out'] ?? ('ctl-' . $name), $o + $t);
        exit($t['status'] === 'INVALID' ? 3 : 0);

    default:
        fwrite(STDERR, "usage: scenario.php probe-http|t0|trial|ctl [key=value]\n");
        exit(2);
}
