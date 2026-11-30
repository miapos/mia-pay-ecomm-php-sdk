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

// The order as stored in your database when the payment was created (replace with your lookup)
$order = [
    'orderId' => '108',
    'paymentId' => '2a663962-c954-4984-90e5-1d24c3305f7b',
    'amount' => 1775.00,
    'currency' => 'MDL',
];

try {
    // Step 1: Initialize the SDK
    $sdk = MiaPosSdk::getInstance($baseUrl, $merchantId, $secretKey);

    // Step 2: Parse the input JSON
    $callbackData = json_decode($jsonInput, true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        throw new Exception('Invalid JSON input: ' . json_last_error_msg());
    }

    $result = isset($callbackData['result']) ? $callbackData['result'] : null;
    $signature = isset($callbackData['signature']) ? $callbackData['signature'] : null;

    if (!$result || !$signature) {
        throw new ValidationException('Missing result or signature in callback data.');
    }

    // Step 3: Form the signature string from the result.
    // Throws ValidationException for a field MIA POS does not sign, a value with ';' or a missing required field.
    $signString = $sdk->formSignStringByResult($result);

    // Step 4: Verify the signature (a ClientApiException here means the public key could not be fetched: answer HTTP 503)
    if (!$sdk->verifySignature($signString, $signature)) {
        echo "Signature verification: INVALID\n"; // answer HTTP 400
        die;
    }
    echo "Signature verification: VALID\n";

    // Step 5: One key signs the callbacks of all merchants of the bank, so a valid signature does not
    // prove the payment is yours. It must be the payment you created for this order, on your terminal.
    if (!isset($result['paymentId'], $result['terminalId'])
        || strtolower($result['paymentId']) !== strtolower($order['paymentId'])
        || $result['terminalId'] !== $terminalId) {
        echo "Callback is not for this order's payment: ignored\n"; // answer HTTP 400, order unchanged
        die;
    }

    if (!isset($result['status']) || $result['status'] !== 'SUCCESS') {
        echo "Payment is not successful: nothing to ship\n";
        die;
    }

    // Step 6: Before shipping, confirm the payment with the API. It answers only your own payments.
    // If the API cannot be reached, answer HTTP 503: MIA POS sends the callback again later.
    $payment = $sdk->getPaymentStatus($order['paymentId']);

    $apiStatus = isset($payment['status']) ? $payment['status'] : '';
    if (!in_array($apiStatus, ['SUCCESS', 'FAILED', 'DECLINED', 'EXPIRED'], true)) {
        echo "Payment not finished in MIA POS yet\n"; // answer HTTP 503, MIA POS retries
        die;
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
        echo "Payment confirmed: mark the order paid if it still waits for payment\n";
    } else {
        echo "Payment not confirmed by the API: order unchanged\n"; // log it, answer HTTP 200
    }
} catch (ValidationException $e) {
    // Invalid callback: answer HTTP 400. The message can quote the request, so it is not logged or echoed.
    error_log('Mia POS example: callback refused: invalid result data');
    echo "Invalid callback.\n";
} catch (ClientApiException $e) {
    // API-related error: answer HTTP 503 so that MIA POS retries. The message can hold the API URL and
    // response: keep it in your log only.
    error_log('Mia POS example: API error: ' . $e->getMessage());
    echo "The payment service is not available.\n";
} catch (Exception $e) {
    // Other errors: answer HTTP 500
    error_log('Mia POS example: error: ' . $e->getMessage());
    echo "The callback could not be processed.\n";
}
die;
