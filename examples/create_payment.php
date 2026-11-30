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
    // Initialize the SDK
    $sdk = MiaPosSdk::getInstance($baseUrl, $merchantId, $secretKey);

    // Data for creating a payment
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
        'failUrl' => 'https://your_fail_url?orderId=order12345',
        'directRedirect' => false // Optional. QR only. If true, mobile users are automatically redirected to the banking app.
    ];

    // Create the payment
    $response = $sdk->createPayment($paymentData);

    // Save the result in your system
    $orderId = $response['orderId'];
    $paymentId = $response['paymentId'];
    $checkoutPage = $response['checkoutPage'];

    // Redirect the client to the Mia POS checkout page
    header("Location: " . $checkoutPage);

    // Output the result
    echo "Payment created successfully:\n";
    print_r($response);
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
