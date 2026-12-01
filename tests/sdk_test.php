<?php
// The SDK's callback checks: formSignStringByResult(), verifySignature(), verifySignatureWithKey() and
// getPublicKey() of src/MiaPosSdk.php, with a stubbed API client (stubs/) that returns the test public key.
// Usage: php sdk_test.php <SDK tree>
require __DIR__ . '/common.php';

$sdkDir = $argv[1];

set_include_path(__DIR__ . '/stubs');
require $sdkDir . '/src/Exceptions/ValidationException.php';
require $sdkDir . '/src/Exceptions/ClientApiException.php';
require $sdkDir . '/src/MiaPosSdk.php';

use Finergy\MiaPosSdk\MiaPosSdk;
use Finergy\MiaPosSdk\Exceptions\ValidationException;

$sdk = MiaPosSdk::getInstance('https://ecomm.invalid', 'm1', 's1');
$pass = 0;
$fail = 0;

/** @return array [sign string or null, exception message or null, invalid fields, exception class or null] */
function h_form($sdk, $result)
{
    try {
        return array($sdk->formSignStringByResult($result), null, array(), null);
    } catch (ValidationException $e) {
        return array(null, $e->getMessage(), $e->getInvalidFields(), 'ValidationException');
    } catch (Throwable $e) {
        return array(null, get_class($e) . ': ' . $e->getMessage(), array(), get_class($e));
    }
}

/** Runs a call: [result, exception class or null, message]. A missing method is a failure, not a fatal error. */
function h_call($fn)
{
    try {
        return array($fn(), null, '');
    } catch (Throwable $e) {
        return array(null, get_class($e), $e->getMessage());
    }
}

function h_check($name, $ok, $detail)
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    printf("%-4s %-52s %s\n", $ok ? 'PASS' : 'FAIL', $name, $ok ? '' : $detail);
}

$vex = 'Finergy\MiaPosSdk\Exceptions\ValidationException';
$genuine = h_result(H_P_VIC, 'SUCCESS', 150.75, H_T_VIC, 5);
$sig = h_sign($genuine);
$str = h_ecomm_sign_string($genuine);
$right = h_keys();
$other = h_keys('other_');

// The sign string of genuine results is the string MIA POS signs, and the signature verifies.
foreach (h_sign_vectors() as $name => $result) {
    list($s, $err) = h_form($sdk, $result);
    h_check("sign string: $name", $s === h_ecomm_sign_string($result), var_export($s, true) . ' ' . $err);
}
list($s, $err) = h_form($sdk, $genuine);
h_check('genuine: verifySignature true', $s !== null && $sdk->verifySignature($s, $sig) === true, (string)$err);
$all = array_merge($genuine, array('swiftMessageId' => 'MSG1', 'swiftPayerBank' => 'BANKMD2X'));
list($s) = h_form($sdk, $all);
h_check('all ten fields: verifies', $s !== null && $sdk->verifySignature($s, h_sign($all)), (string)$s);
list($s) = h_form($sdk, array_merge($genuine, array('amount' => 150)));
h_check('integer amount formatted 150.00', $s !== null && strpos($s, '150.00;') === 0, (string)$s);
list($s, $err) = h_form($sdk, array_merge($genuine, array('swiftMessageId' => null)));
h_check('null field left out, verifies', $s !== null && $sdk->verifySignature($s, $sig), (string)$s . ' ' . $err);

// A body re-split so that it carries the signature of another (the attacker's) result is refused.
foreach (array('semicolon', 'extra') as $kind) {
    list($g, $f) = h_forgery($kind);
    list($s, $err, $fields, $cls) = h_form($sdk, $f);
    h_check("forgery $kind: rejected with ValidationException", $cls === 'ValidationException', $err . ' fields=' . implode(',', $fields));
}

// The six fields every callback carries must be present and not empty; other values must be signable.
$bad = array(
    'missing currency' => array_diff_key($genuine, array('currency' => 1)),
    'empty currency' => array_merge($genuine, array('currency' => '')),
    'null amount' => array_merge($genuine, array('amount' => null)),
    'missing terminalId' => array_diff_key($genuine, array('terminalId' => 1)),
    'empty status' => array_merge($genuine, array('status' => '')),
    'missing orderId' => array_diff_key($genuine, array('orderId' => 1)),
    'unknown field' => array_merge($genuine, array('extra' => 'x')),
    'semicolon in orderId' => array_merge($genuine, array('orderId' => '5;6')),
    'non-numeric amount' => array_merge($genuine, array('amount' => '1.00;MDL')),
    'array value' => array_merge($genuine, array('status' => array('SUCCESS'))),
    'boolean value' => array_merge($genuine, array('status' => true)),
    'list instead of map' => array_values($genuine),
    'empty array' => array(),
);
foreach ($bad as $name => $r) {
    list($s, $err, $fields, $cls) = h_form($sdk, $r);
    h_check("rejected: $name", $cls === 'ValidationException', $err . ' fields=' . implode(',', $fields));
}

// Field names a ValidationException quotes: at most 10, each at most 32 characters, only letters, digits, '_'
// and '-' (others replaced), then '...'.
$many = $genuine;
$many["evil\nname<script>\x1b[31m"] = 'x';
$many[str_repeat('L', 100)] = 'x';
for ($i = 0; $i < 13; $i++) {
    $many['extra' . $i] = 'x';
}
list($s, $err, $fields, $cls) = h_form($sdk, $many);
$namesOk = $cls === 'ValidationException' && count($fields) === 11 && end($fields) === '...';
foreach ($fields as $f) {
    $namesOk = $namesOk && strlen($f) <= 32 && preg_match('/^([A-Za-z0-9_?-]+|\.\.\.)$/', $f);
}
$msgOk = $err !== null && !preg_match('/[\x00-\x1F\x7F<]/', $err) && strpos($err, str_repeat('L', 33)) === false && strpos($err, 'extra12') === false;
h_check('quoted field names bounded and sanitised', $namesOk && $msgOk, json_encode($fields) . ' / ' . json_encode($err));
list($s, $err, $fields, $cls) = h_form($sdk, array_merge($genuine, array('x;y' => '1')));
h_check('one bad field name quoted sanitised', $cls === 'ValidationException' && $fields === array('x?y'), json_encode($fields));

// getPublicKey(): the key from the API; a missing key is a ValidationException.
$GLOBALS['H_SDK_KEY_CALLS'] = 0;
list($k, $cls, $msg) = h_call(function () use ($sdk) { return $sdk->getPublicKey(); });
h_check('getPublicKey returns the API key', $k === $right['pub_b64'] && $GLOBALS['H_SDK_KEY_CALLS'] === 1, (string)$cls . ' ' . $msg);
foreach (array('empty' => '', 'null' => null, 'array' => array('k')) as $what => $value) {
    $GLOBALS['H_SDK_KEY'] = $value;
    list($k, $cls, $msg) = h_call(function () use ($sdk) { return $sdk->getPublicKey(); });
    h_check("getPublicKey: $what key refused", $cls === $vex, (string)$cls . ' ' . $msg);
}
unset($GLOBALS['H_SDK_KEY']);

// verifySignatureWithKey(): no API call; the right key verifies, another key does not.
$GLOBALS['H_SDK_KEY_CALLS'] = 0;
list($v, $cls, $msg) = h_call(function () use ($sdk, $str, $sig, $right) { return $sdk->verifySignatureWithKey($str, $sig, $right['pub_b64']); });
h_check('verifySignatureWithKey: right key true', $v === true, (string)$cls . ' ' . $msg);
list($v, $cls, $msg) = h_call(function () use ($sdk, $str, $sig, $other) { return $sdk->verifySignatureWithKey($str, $sig, $other['pub_b64']); });
h_check('verifySignatureWithKey: other key false', $v === false && $cls === null, (string)$cls . ' ' . $msg);
h_check('verifySignatureWithKey: no key fetch', $GLOBALS['H_SDK_KEY_CALLS'] === 0, 'fetches=' . $GLOBALS['H_SDK_KEY_CALLS']);
$refused = array(
    'unparsable key' => array($str, $sig, 'HARNESSBADKEY' . str_repeat('A', 40)),
    'empty key' => array($str, $sig, ''),
    'array signature' => array($str, array($sig), $right['pub_b64']),
    'empty result string' => array('', $sig, $right['pub_b64']),
);
foreach ($refused as $what => $args) {
    list($v, $cls, $msg) = h_call(function () use ($sdk, $args) { return $sdk->verifySignatureWithKey($args[0], $args[1], $args[2]); });
    h_check("verifySignatureWithKey: $what refused", $cls === $vex && strpos($msg, 'HARNESSBADKEY') === false, (string)$cls . ' ' . $msg);
}

// The signature is decoded in strict base64 mode: a character outside the base64 alphabet makes it a signature
// that does not match (false, no exception), not the same signature with the character skipped. Line breaks,
// as in a wrapped base64 text, are still allowed.
$half = (int)(strlen($sig) / 2);
foreach (array('*' => 'an asterisk', '.' => 'a dot', '%' => 'a percent sign', '!' => 'an exclamation mark') as $char => $name) {
    $junk = substr($sig, 0, $half) . $char . substr($sig, $half);
    list($v, $cls, $msg) = h_call(function () use ($sdk, $str, $junk, $right) { return $sdk->verifySignatureWithKey($str, $junk, $right['pub_b64']); });
    h_check("signature with $name inside does not verify", $v === false && $cls === null, var_export($v, true) . ' ' . $cls . ' ' . $msg);
}
list($v, $cls, $msg) = h_call(function () use ($sdk, $str, $right) { return $sdk->verifySignatureWithKey($str, '!!!!', $right['pub_b64']); });
h_check('signature with no base64 character does not verify', $v === false && $cls === null, var_export($v, true) . ' ' . $cls . ' ' . $msg);
$wrapped = chunk_split($sig, 64, "\n");
list($v, $cls, $msg) = h_call(function () use ($sdk, $str, $wrapped, $right) { return $sdk->verifySignatureWithKey($str, $wrapped, $right['pub_b64']); });
h_check('line-wrapped signature verifies', $v === true, var_export($v, true) . ' ' . $cls . ' ' . $msg);

// verifySignature() fetches the key and verifies with it; a signature that is not a string is refused.
$GLOBALS['H_SDK_KEY_CALLS'] = 0;
list($v, $cls, $msg) = h_call(function () use ($sdk, $str, $sig) { return $sdk->verifySignature($str, $sig); });
h_check('verifySignature: fetches the key once, true', $v === true && $GLOBALS['H_SDK_KEY_CALLS'] === 1, (string)$cls . ' ' . $msg);
list($v, $cls, $msg) = h_call(function () use ($sdk, $str, $sig) { return $sdk->verifySignature($str, array($sig)); });
h_check('verifySignature: array signature refused', $cls === $vex, (string)$cls . ' ' . $msg);
$GLOBALS['H_SDK_KEY'] = 'HARNESSBADKEY' . str_repeat('A', 40);
list($v, $cls, $msg) = h_call(function () use ($sdk, $str, $sig) { return $sdk->verifySignature($str, $sig); });
h_check('verifySignature: unparsable key not quoted', $cls === $vex && strpos($msg, 'HARNESSBADKEY') === false, (string)$cls . ' ' . $msg);
unset($GLOBALS['H_SDK_KEY']);

printf("SDK checks on PHP %s: %d passed, %d failed\n", PHP_VERSION, $pass, $fail);
exit($fail ? 1 : 0);
