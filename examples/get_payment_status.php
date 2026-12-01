<?php
require_once __DIR__ . '/../src/MiaPosSdk.php';
require_once __DIR__ . '/../src/Exceptions/ValidationException.php';
require_once __DIR__ . '/../src/Exceptions/ClientApiException.php';

use Finergy\MiaPosSdk\MiaPosSdk;
use Finergy\MiaPosSdk\Exceptions\ValidationException;
use Finergy\MiaPosSdk\Exceptions\ClientApiException;

$baseUrl = 'https://ecomm-test.miapos.md/'; // Mia POS API URL
$merchantId = 'YOUR_MERCHANT_ID'; // Replace with your Merchant ID
$secretKey = 'YOUR_SECRET_KEY';   // Replace with your Secret Key; keep it out of source control

try {
    // Step 1: Initialize the SDK
    $sdk = MiaPosSdk::getInstance($baseUrl, $merchantId, $secretKey);

    // Step 2: Create a payment
    $paymentData = [
        'terminalId' => 'TE0001',
        'orderId' => 'order12345',
        'amount' => 150.75,
        'currency' => 'MDL',
        'language' => 'ro',
        'payDescription' => 'Payment for order #12345',
        'paymentType' => 'qr',
        'clientName' => 'Test Client',
        'clientPhone' => '00000000',
        'clientEmail' => 'test@test.com',
        'callbackUrl' => 'https://your_callback_url',
        'successUrl' => 'https://your_success_url?orderId=order12345',
        'failUrl' => 'https://your_fail_url?orderId=order12345'
    ];

    $response = $sdk->createPayment($paymentData);

    // Extract paymentId from the response
    $paymentId = $response['paymentId'];

    echo "Payment created successfully. Payment ID: {$paymentId}\n";

    // Step 3: Get payment status when redirecting a client to a success or fail URL. To find out the exact payment status and process the payment correctly
    $statusResponse = $sdk->getPaymentStatus($paymentId);

    // Example read the response fields into variables
    $terminalId = $statusResponse['terminalId'];
    $orderId = $statusResponse['orderId'];
    $payId = $statusResponse['paymentId'];
    $status = $statusResponse['status'];
    $amount = $statusResponse['amount'];
    $currency = $statusResponse['currency'];
    $paymentType = $statusResponse['paymentType'];
    $paymentDate = $statusResponse['paymentDate'];
    $swiftMessageId = isset($statusResponse['swiftMessageId']) ? $statusResponse['swiftMessageId'] : null;
    $swiftPayerBank = isset($statusResponse['swiftPayerBank']) ? $statusResponse['swiftPayerBank'] : null;

    // Print the retrieved status information
    echo "Payment Status Details:\n";
    print_r($statusResponse);

} catch (ValidationException $e) {
    // Error in input validation. Details go to your log, the caller gets a generic text.
    error_log('Mia POS example: validation error: ' . $e->getMessage());
    echo "Invalid payment data.\n";
} catch (ClientApiException $e) {
    // API-related error. The message can hold the API URL and response: keep it in your log only.
    error_log('Mia POS example: API error: ' . $e->getMessage());
    echo "The payment service is not available. Please try again later.\n";
} catch (Exception $e) {
    // Other errors
    error_log('Mia POS example: error: ' . $e->getMessage());
    echo "The payment could not be processed.\n";
}
die;