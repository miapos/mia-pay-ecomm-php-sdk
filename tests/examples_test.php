<?php
// The examples, served by `php -S` from a temporary copy of src/ and examples/, in a place where the MIA POS
// API cannot be reached (run the tests without network access): every answer is a generic text with the
// right HTTP status, the details (URL, cURL error) go to the PHP error log only, a failed public key fetch is
// not repeated for a minute, and a callback with a field MIA POS does not sign is refused and logged as an
// error. A signed SUCCESS callback with the key cached gets a real 503 when the API cannot be reached or shows
// the payment not finished yet: the server runs with output buffering off, as `php -S` and PHP-FPM do without
// a php.ini, so anything printed before the answer would leave it at 200. The fake API of run.sh
// (127.0.0.1:8099) must be running. Usage: php examples_test.php <SDK tree>
require __DIR__ . '/common.php';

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

/** The callback example with a SUCCESS callback of its order signed with the test key, or null. */
function h_signed_example($source)
{
    $result = array(
        'terminalId' => 'TRMW0001', 'orderId' => '108', 'paymentId' => '2a663962-c954-4984-90e5-1d24c3305f7b',
        'status' => 'SUCCESS', 'amount' => 1775.00, 'currency' => 'MDL', 'paymentType' => 'qr', 'paymentDate' => '2024-12-17T11:54:23',
    );
    $json = json_encode(array('result' => $result, 'signature' => h_sign($result)), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    $signed = preg_replace_callback('/\$jsonInput = <<<JSON\n.*?\nJSON;/s', function () use ($json) {
        return '$jsonInput = <<<JSON' . "\n" . $json . "\nJSON;";
    }, $source, 1, $count);
    return $count === 1 ? $signed : null;
}

h_copy_php($tree . '/src', $work . '/src');
h_copy_php($tree . '/examples', $work . '/examples');
// A callback with a field MIA POS does not sign (it may have added one).
$callback = file_get_contents($work . '/examples/process_callback.php');
file_put_contents($work . '/examples/unsigned_field_callback.php', str_replace('"paymentType": "qr",', '"paymentType": "qr", "testExtraField": "x",', $callback));
// A signed SUCCESS callback: the API host cannot be reached, or the fake API shows the payment pending.
$signed = h_signed_example($callback);
h_report($signed !== null, 'process_callback: the sample callback can be replaced with a signed one');
file_put_contents($work . '/examples/signed_api_down_callback.php', (string)$signed);
$pending = str_replace("\$baseUrl = 'https://ecomm-test.miapos.md/';", "\$baseUrl = 'http://127.0.0.1:8099/pending/';", (string)$signed, $count);
h_report($count === 1, 'process_callback: the API URL can be replaced with the fake API');
file_put_contents($work . '/examples/signed_api_pending_callback.php', $pending);
file_put_contents($serverLog, '');

$server = proc_open('exec php -d output_buffering=0 -S 127.0.0.1:' . $port . ' -t ' . escapeshellarg($work), array(0 => array('file', '/dev/null', 'r'), 1 => array('file', '/dev/null', 'w'), 2 => array('file', $serverLog, 'a')), $pipes);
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

// The test public key, cached a moment ago: the signature is checked without the API.
$keys = h_keys();
file_put_contents($cacheFile, json_encode(array('key' => $keys['pub_b64'], 'fetchedAt' => time())));
list($code, $body, $log) = h_get('/examples/signed_api_down_callback.php');
h_report($code === 503 && $body === 'The payment service is not available.', "signed SUCCESS callback, key cached, API not reachable: HTTP $code \"$body\" (want 503)");
h_report(strpos($log, 'signature verification: VALID') !== false && stripos($log, 'headers already sent') === false,
    'signed SUCCESS callback, API not reachable: the signature was valid and nothing was printed before the answer');
list($code, $body, $log) = h_get('/examples/signed_api_pending_callback.php');
h_report($code === 503 && $body === 'Payment not finished in MIA POS yet', "signed SUCCESS callback, key cached, API shows the payment pending: HTTP $code \"$body\" (want 503)");
h_report(strpos($log, 'signature verification: VALID') !== false && stripos($log, 'headers already sent') === false,
    'signed SUCCESS callback, API shows the payment pending: the signature was valid and nothing was printed before the answer');

proc_terminate($server);
proc_close($server);
h_remove($work);
h_remove($serverLog);
printf("examples on PHP %s: %d passed, %d failed\n", PHP_VERSION, $pass, $fail);
exit($fail ? 1 : 0);
