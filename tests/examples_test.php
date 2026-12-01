<?php
// The examples, served by `php -S` from a temporary copy of src/ and examples/, in a place where the MIA POS
// API cannot be reached (run the tests without network access): every answer is a generic text with the
// right HTTP status, the details (URL, cURL error) go to the PHP error log only, a failed public key fetch is
// not repeated for a minute, and a callback with a field MIA POS does not sign is refused and logged as an
// error. Usage: php examples_test.php <SDK tree>
$tree = $argv[1];
$port = 8098;
$work = sys_get_temp_dir() . '/mia-sdk-examples-' . getmypid();
$serverLog = $work . '.log';
$pass = 0;
$fail = 0;

function h_report($ok, $text)
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    printf("%-4s %s\n", $ok ? 'PASS' : 'FAIL', $text);
}

function h_copy_php($from, $to)
{
    mkdir($to, 0700, true);
    foreach (scandir($from) as $name) {
        if ($name === '.' || $name === '..') {
            continue;
        }
        if (is_dir("$from/$name")) {
            h_copy_php("$from/$name", "$to/$name");
        } elseif (substr($name, -4) === '.php') {
            copy("$from/$name", "$to/$name");
        }
    }
}

function h_remove($path)
{
    if (is_dir($path)) {
        foreach (scandir($path) as $name) {
            if ($name !== '.' && $name !== '..') {
                h_remove("$path/$name");
            }
        }
        rmdir($path);
    } elseif (file_exists($path)) {
        unlink($path);
    }
}

/** @return array [HTTP status, body, what the server logged during the request] */
function h_get($path)
{
    global $port, $serverLog;
    clearstatcache();
    $before = filesize($serverLog);
    $ctx = stream_context_create(array('http' => array('ignore_errors' => true, 'timeout' => 60)));
    $body = @file_get_contents("http://127.0.0.1:$port$path", false, $ctx);
    $code = isset($http_response_header[0]) && preg_match('/^HTTP\/\S+ (\d{3})/', $http_response_header[0], $m) ? (int)$m[1] : 0;
    usleep(200000);
    clearstatcache();
    $log = (string)file_get_contents($serverLog, false, null, $before);
    return array($code, trim((string)$body), $log);
}

function h_generic($body)
{
    return !preg_match('/miapos\.md|curl|resolve|response|merchant|https?:/i', $body);
}

h_copy_php($tree . '/src', $work . '/src');
h_copy_php($tree . '/examples', $work . '/examples');
// A callback with a field MIA POS does not sign (it may have added one).
$callback = file_get_contents($work . '/examples/process_callback.php');
file_put_contents($work . '/examples/unsigned_field_callback.php', str_replace('"paymentType": "qr",', '"paymentType": "qr", "testExtraField": "x",', $callback));
file_put_contents($serverLog, '');

$server = proc_open('exec php -S 127.0.0.1:' . $port . ' -t ' . escapeshellarg($work), array(0 => array('file', '/dev/null', 'r'), 1 => array('file', '/dev/null', 'w'), 2 => array('file', $serverLog, 'a')), $pipes);
for ($i = 0; $i < 50; $i++) {
    $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
    if ($socket) {
        fclose($socket);
        break;
    }
    usleep(100000);
}

foreach (array('create_payment', 'get_payment_status') as $example) {
    list($code, $body, $log) = h_get("/examples/$example.php");
    h_report(h_generic($body) && $body !== '', "$example: generic text \"$body\" (HTTP $code)");
    h_report((bool)preg_match('/API error: .*(resolve|curl)/i', $log), "$example: the API error details are logged");
}

list($code, $body, $log) = h_get('/examples/process_callback.php');
h_report($code === 503 && $body === 'The payment service is not available.', "process_callback, API not reachable: HTTP $code \"$body\" (want 503)");
h_report((bool)preg_match('/API error: .*(resolve|curl)/i', $log), 'process_callback: the API error details are logged');
$cacheFile = $work . '/examples/var/mia_pos_public_key.json';
$cache = is_file($cacheFile) ? json_decode((string)file_get_contents($cacheFile), true) : null;
h_report(is_array($cache) && isset($cache['failedAt']), 'process_callback: the failed key fetch is kept in examples/var/mia_pos_public_key.json');

list($code, $body, $log) = h_get('/examples/process_callback.php');
h_report($code === 503 && $body === 'The payment service is not available.', "process_callback within a minute: HTTP $code \"$body\" (want 503)");
h_report(strpos($log, 'not fetched again') !== false && !preg_match('/resolve|curl/i', $log), 'process_callback within a minute: the key is not fetched again');

list($code, $body, $log) = h_get('/examples/unsigned_field_callback.php');
h_report($code === 400 && $body === 'Invalid callback.', "callback with a field MIA POS does not sign: HTTP $code \"$body\" (want 400)");
h_report(strpos($log, '[error]: callback refused') !== false && strpos($log, 'testExtraField') !== false, 'callback with a field MIA POS does not sign: logged as an error');

proc_terminate($server);
proc_close($server);
h_remove($work);
h_remove($serverLog);
printf("examples on PHP %s: %d passed, %d failed\n", PHP_VERSION, $pass, $fail);
exit($fail ? 1 : 0);
