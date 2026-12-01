<?php
require_once __DIR__ . '/../src/MiaPosSdk.php';
require_once __DIR__ . '/../src/Exceptions/ValidationException.php';
require_once __DIR__ . '/../src/Exceptions/ClientApiException.php';

use Finergy\MiaPosSdk\MiaPosSdk;
use Finergy\MiaPosSdk\Exceptions\ValidationException;
use Finergy\MiaPosSdk\Exceptions\ClientApiException;

// Input callback JSON (replace with actual input)
$jsonInput = <<<JSON
{
  "result": {
    "terminalId": "TRMW0001",
    "orderId": "108",
    "paymentId": "2a663962-c954-4984-90e5-1d24c3305f7b",
    "status": "EXPIRED",
    "amount": 1775.00,
    "currency": "MDL",
    "paymentType": "qr",
    "paymentDate": "2024-12-17T11:54:23"
  },
  "signature": "gtWkQdF2X2oCwO/+a+DJxpDc5DhjC1PMVWrnCXsCX54qOo24siRTy4PAjHoYet1r0KERVEL65p7UZuHcaK+TOiJptlalMUVZWbGLPf05WpyKPOPSPI1P4ZoADzJpceYsKjjZImB/+ft6OAF+ahxazhHkiT1Ze05vwD2L1D6zRohcxZl9XRJMChZcVD9bdNy23ozwuq6FwlnneJJeCPNvqveg7f5e0CD1NXWdLJ3WryP0ypcGtQGZAY+PrhkdVG5SWhYr0FFniAZIrp9yOFn3vrsUP4rpZmeqIahSV6x12pyyRsm+bs/tjw/kPR34ygG7ksXsrpwhQbltAHWeWwnOmg=="
}
JSON;

$baseUrl = 'https://ecomm-test.miapos.md/'; // Mia POS API URL
$merchantId = 'YOUR_MERCHANT_ID'; // Replace with your Merchant ID
$secretKey = 'YOUR_SECRET_KEY';   // Replace with your Secret Key; keep it out of source control
$terminalId = 'TRMW0001'; // Replace with your Terminal ID

// The MIA POS public key is not secret: keep it between callbacks instead of fetching it every time. Keep it
// outside the web root, where only your application can write (not a shared temporary directory): a key put
// there by someone else would make forged callbacks pass. examples/var/ is for this example only: the
// examples are not meant to be deployed on a web server.
$keyCacheFile = __DIR__ . '/var/mia_pos_public_key.json';
const KEY_MAX_AGE = 86400;        // fetch the key again when it is a day old
const KEY_MIN_REFETCH_AGE = 300;  // or when a signature does not match a key at least 5 minutes old
const KEY_RETRY_SECONDS = 60;     // after a failed fetch, do not fetch again for a minute

// The order as stored in your database when the payment was created (replace with your lookup)
$order = [
    'orderId' => '108',
    'paymentId' => '2a663962-c954-4984-90e5-1d24c3305f7b',
    'amount' => 1775.00,
    'currency' => 'MDL',
];

/**
 * Ends the request with an HTTP status and a short text. MIA POS sends the callback again after 503. Print
 * nothing before it: once output has started, PHP can no longer set the status (with output buffering off,
 * as with `php -S` or PHP-FPM without a php.ini), the answer stays 200 and MIA POS does not send the callback
 * again.
 */
function answer($httpCode, $text)
{
    http_response_code($httpCode);
    echo $text . "\n";
    exit;
}

/**
 * Refuses the callback: answer HTTP 400. Every refusal gets the same answer, so a caller cannot tell which
 * terminals or orders are yours; the reason goes to your log only.
 */
function refuseCallback($reason, $level = 'warning')
{
    error_log("Mia POS example [$level]: callback refused: $reason");
    answer(400, 'Invalid callback.');
}

/**
 * Writes the key cache. Without it every callback fetches the key, so a failure is logged as an error.
 */
function saveKeyCache($keyCacheFile, array $data)
{
    $dir = dirname($keyCacheFile);
    if ((!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir))
        || @file_put_contents($keyCacheFile, json_encode($data), LOCK_EX) === false) {
        error_log('Mia POS example [error]: the public key cache cannot be written: ' . $keyCacheFile);
    }
}

/**
 * Verifies the signature with the cached public key. The key is fetched only when there is none, it is a day
 * old, or the signature does not match a key at least 5 minutes old (MIA POS may have changed it), so forged
 * callbacks cannot make you call the API on every request. After a failed fetch, the key is not fetched again
 * for a minute: callbacks in that minute get HTTP 503 at once.
 */
function verifyWithCachedKey(MiaPosSdk $sdk, $signString, $signature, $keyCacheFile)
{
    $cached = is_file($keyCacheFile) ? json_decode((string)file_get_contents($keyCacheFile), true) : null;
    $cached = is_array($cached) ? $cached : [];
    $age = isset($cached['key'], $cached['fetchedAt']) ? time() - (int)$cached['fetchedAt'] : null;
    if ($age !== null && $age < KEY_MAX_AGE) {
        try {
            if ($sdk->verifySignatureWithKey($signString, $signature, $cached['key'])) {
                return true;
            }
        } catch (ValidationException $e) {
            // A broken cached key: fetch it again below if it is old enough
        }
        if ($age < KEY_MIN_REFETCH_AGE) {
            return false;
        }
    }
    if (isset($cached['failedAt']) && time() - (int)$cached['failedAt'] < KEY_RETRY_SECONDS) {
        throw new ClientApiException('The public key could not be fetched less than a minute ago, not fetched again yet');
    }
    try {
        $publicKey = $sdk->getPublicKey(); // ClientApiException: answer HTTP 503, MIA POS retries
        // ValidationException when the key cannot be parsed, so a broken key is never kept
        $isValid = $sdk->verifySignatureWithKey($signString, $signature, $publicKey);
    } catch (Exception $e) {
        saveKeyCache($keyCacheFile, ['failedAt' => time()] + $cached);
        throw $e;
    }
    saveKeyCache($keyCacheFile, ['key' => $publicKey, 'fetchedAt' => time()]);
    return $isValid;
}

try {
    // Step 1: Initialize the SDK
    $sdk = MiaPosSdk::getInstance($baseUrl, $merchantId, $secretKey);

    // Step 2: Parse the input JSON
    $callbackData = json_decode($jsonInput, true);
    if (!is_array($callbackData) || !isset($callbackData['result'], $callbackData['signature'])
        || !is_array($callbackData['result']) || !is_string($callbackData['signature'])) {
        refuseCallback('invalid JSON or missing result or signature');
    }
    $result = $callbackData['result'];

    // Step 3: One key signs the callbacks of all merchants of the bank, so a valid signature does not prove
    // the payment is yours. Check first that it is the payment you created for this order, on your terminal.
    if (!isset($result['terminalId'], $result['paymentId']) || $result['terminalId'] !== $terminalId
        || !is_string($result['paymentId']) || strtolower($result['paymentId']) !== strtolower($order['paymentId'])) {
        refuseCallback('not the payment of this order on this terminal');
    }

    // Step 4: Form the signature string from the result. It throws ValidationException for a field MIA POS
    // does not sign, a value with ';' or a missing required field. If MIA POS starts sending a new field, every
    // callback fails here until you update the SDK: log it as an error, so that someone notices.
    try {
        $signString = $sdk->formSignStringByResult($result);
    } catch (ValidationException $e) {
        refuseCallback('result data not accepted (update the SDK if MIA POS added a field): ' . $e->getMessage(), 'error');
    }

    // Step 5: Verify the signature with the cached key
    if (!verifyWithCachedKey($sdk, $signString, $callbackData['signature'], $keyCacheFile)) {
        refuseCallback('invalid signature');
    }
    // Nothing is printed here: the answer may still have to be a 503 (see answer())
    error_log('Mia POS example: signature verification: VALID');

    if ($result['status'] !== 'SUCCESS') {
        answer(200, 'Payment is not successful: nothing to ship');
    }

    // Step 6: Before shipping, confirm the payment with the API. It answers only your own payments.
    // If the API cannot be reached, answer HTTP 503: MIA POS sends the callback again later.
    $payment = $sdk->getPaymentStatus($order['paymentId']);

    $apiStatus = isset($payment['status']) ? $payment['status'] : '';
    if (!in_array($apiStatus, ['SUCCESS', 'FAILED', 'DECLINED', 'EXPIRED'], true)) {
        answer(503, 'Payment not finished in MIA POS yet'); // MIA POS retries
    }

    $confirmed = isset($payment['paymentId'], $payment['status'], $payment['terminalId'], $payment['orderId'], $payment['amount'], $payment['currency'])
        && strtolower($payment['paymentId']) === strtolower($order['paymentId'])
        && $payment['status'] === 'SUCCESS'
        && $payment['terminalId'] === $terminalId
        && (string)$payment['orderId'] === $order['orderId']
        && number_format((float)$payment['amount'], 2, '.', '') === number_format((float)$order['amount'], 2, '.', '')
        && strtoupper($payment['currency']) === strtoupper($order['currency']);

    if ($confirmed) {
        // Lock the order row first: the callback and the client's return can arrive at the same time
        answer(200, 'Payment confirmed: mark the order paid if it still waits for payment');
    }
    // Log it as an error and add a note for your staff: a payment MIA POS shows as successful is not applied
    error_log('Mia POS example [error]: payment ' . $order['paymentId'] . ' not confirmed by the API, order unchanged');
    answer(200, 'Payment not confirmed by the API: order unchanged');
} catch (ClientApiException $e) {
    // API-related error: answer HTTP 503 so that MIA POS retries. The message can hold the API URL and
    // response: keep it in your log only.
    error_log('Mia POS example: API error: ' . $e->getMessage());
    answer(503, 'The payment service is not available.');
} catch (ValidationException $e) {
    // The SDK is not configured, or the public key the API returned is missing or cannot be parsed: answer
    // HTTP 503, MIA POS retries
    error_log('Mia POS example: SDK error: ' . $e->getMessage());
    answer(503, 'The payment service is not available.');
} catch (Exception $e) {
    // Other errors: answer HTTP 500
    error_log('Mia POS example: error: ' . $e->getMessage());
    answer(500, 'The callback could not be processed.');
}
