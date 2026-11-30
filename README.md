# MIA POS PHP SDK
MIA POS, provided by Finergy Tech, allows secure payment processing using QR codes and direct payment requests.

This SDK allows merchants to integrate with the MIA POS ecommerce payment system. It simplifies the process of registering payments, retrieving payment statuses, and verifying signatures for callbacks. The SDK is designed to be lightweight and compatible with PHP applications.

---

## Requirements

- PHP version: **>= 5.6**
- PHP Extensions:
    - `curl`
    - `json`

Ensure that these extensions are enabled in your PHP configuration (`php.ini`).

---

## Installation

### Using Composer

1. Run the following command to add the SDK to your project:
   ```bash
   composer require miapos/mia-pos-sdk
   ```

2. Include the Composer autoloader in your project:
   ```php
   require_once __DIR__ . '/vendor/autoload.php';
   ```

### Manual Installation

1. Download or clone this repository.
2. Add the `src` folder to your project directory.
3. Include the SDK files manually:
   ```php
   require_once __DIR__ . '/path-to-sdk/src/MiaPosSdk.php';
   require_once __DIR__ . '/path-to-sdk/src/Exceptions/ValidationException.php';
   require_once __DIR__ . '/path-to-sdk/src/Exceptions/ClientApiException.php';
   ```

---

## Getting Started

### Obtaining API Credentials

To use the MIA POS ecommerce system, you must obtain the following credentials from the bank:

- `baseUrl` (API Endpoint)
- `merchantId` (Merchant Identifier)
- `secretKey` (Authentication Key)

All integrations must first be tested on the **test environment** provided by the bank.

---

## Usage Flow

### 1. Registering a Payment

When a client chooses to pay via MIA POS on your website, you must register the payment with the MIA POS system.

- **Input**: Payment data (e.g., amount, currency, orderId).
- **Output**: A `paymentId` and a `checkoutPage` URL for redirecting the client to confirm the payment.

Example:

```php
require_once __DIR__ . '/src/MiaPosSdk.php';

use Finergy\MiaPosSdk\MiaPosSdk;

$baseUrl = 'https://ecomm-test.miapos.md/';
$merchantId = 'your_merchant_id';
$secretKey = 'your_secret_key';

$sdk = MiaPosSdk::getInstance($baseUrl, $merchantId, $secretKey);

// Random token for the return URLs: only the client who started the payment gets it back
// (random_bytes needs PHP 7; on PHP 5.6 use bin2hex(openssl_random_pseudo_bytes(16)))
$returnToken = bin2hex(random_bytes(16));

$paymentData = [
    'terminalId' => 'TE0001',
    'orderId' => 'order12345',
    'amount' => 150.75,
    'currency' => 'MDL',
    'language' => 'ro',
    'payDescription' => 'Payment for order #12345',
    'callbackUrl' => 'http://your_callback_url',
    'successUrl' => 'http://your_success_url?orderId=order12345&token=' . $returnToken,
    'failUrl' => 'http://your_fail_url?orderId=order12345&token=' . $returnToken,
    'directRedirect' => false, // Optional. QR only. If true, mobile users are automatically redirected to the banking app.
];

$response = $sdk->createPayment($paymentData);

$paymentId = $response['paymentId'];
$checkoutPage = $response['checkoutPage'];

// Save $paymentId and $returnToken with the order and redirect the client to $checkoutPage
header("Location: $checkoutPage");
```

> **`directRedirect`** *(optional, boolean, default: `false`, QR only)*: When set to `true`, the checkout page will automatically redirect mobile users to the banking app without requiring a manual button tap. The page continues polling payment status in the background and redirects to `successUrl`/`failUrl` upon completion.

---


### 2. Handling Payment Failure (failUrl)

When the payment fails, the client will be redirected to the `failUrl` specified during payment registration. The request parameters will include the same data passed during the payment registration, such as the `orderId`.

Anyone can open this URL, so do not trust its parameters: check the token you added to the URL, then ask the API for the status of the payment you saved for the order. Change the order only while it waits for payment and only by the API answer. If the API cannot be reached or the status is unknown, leave the order as it is.

Example:

```php
require_once __DIR__ . '/src/MiaPosSdk.php';

use Finergy\MiaPosSdk\MiaPosSdk;
use Finergy\MiaPosSdk\Exceptions\ClientApiException;

$baseUrl = 'https://ecomm-test.miapos.md/';
$merchantId = 'your_merchant_id';
$secretKey = 'your_secret_key';

$sdk = MiaPosSdk::getInstance($baseUrl, $merchantId, $secretKey);

// Fetch the order with the paymentId and the token you saved for it
$order = getOrderFromDatabase(isset($_GET['orderId']) ? (string)$_GET['orderId'] : '');
$token = isset($_GET['token']) && is_string($_GET['token']) ? $_GET['token'] : '';

if (!$order || $token === '' || !hash_equals($order['returnToken'], $token)) {
    exit('Invalid request');
}

try {
    $payment = $sdk->getPaymentStatus($order['paymentId']);
} catch (ClientApiException $e) {
    exit('The payment could not be checked yet. Please refresh the page later.');
}

$status = isset($payment['status']) ? $payment['status'] : '';
if (in_array($status, ['FAILED', 'DECLINED', 'EXPIRED'], true)) {
    echo "Payment failed. Please try again.";
    // If the order still waits for payment, mark it failed
} else {
    echo "The payment is being processed.";
    // A successful payment is confirmed as on the successUrl (section 3)
}
```

---

### 3. Handling Payment Success (successUrl)

When the payment succeeds, the client will be redirected to the `successUrl`. The request parameters will include the same data passed during the payment registration, such as the `orderId`.

Check the token and get the payment status as in section 2. Mark the order paid only when the API answer matches the order, as `isPaymentConfirmed()` below checks; the callback (section 4) uses the same check.

Example:

```php
// The token is checked and $payment = $sdk->getPaymentStatus($order['paymentId']) is read as in section 2
$terminalId = 'your_terminal_id';

function isPaymentConfirmed($payment, $order, $terminalId)
{
    return isset($payment['status'], $payment['paymentId'], $payment['terminalId'], $payment['orderId'], $payment['amount'], $payment['currency'])
        && $payment['status'] === 'SUCCESS'
        && $payment['paymentId'] === $order['paymentId']
        && $payment['terminalId'] === $terminalId
        && (string)$payment['orderId'] === (string)$order['id']
        && number_format((float)$payment['amount'], 2, '.', '') === number_format((float)$order['amount'], 2, '.', '')
        && $payment['currency'] === $order['currency'];
}

if (isPaymentConfirmed($payment, $order, $terminalId)) {
    echo "Payment successful! Order ID: " . $payment['orderId'];
    // Mark the order paid if it still waits for payment (lock the order row first, see section 4)
} else {
    echo "Payment could not be verified. Please contact support.";
}
```

---

### 4. Handling Callbacks (callbackUrl)

After the payment is finalized, the MIA POS system will send a signed callback to the `callbackUrl`. Use the SDK to verify the signature and process the callback data.

One key signs the callbacks of all merchants of the bank, so a valid signature does not prove that the payment is yours. Before you ship:

1. `formSignStringByResult()` accepts only the fields MIA POS signs (`amount`, `currency`, `orderId`, `paymentDate`, `paymentId`, `paymentType`, `status`, `swiftMessageId`, `swiftPayerBank`, `terminalId`) and throws `ValidationException` for any other field or a value with `;`. Do not use `;` in your `orderId`.
2. The callback `paymentId` must be the one you saved for the order, and `terminalId` must be your terminal.
3. Confirm the payment with `getPaymentStatus()`: status `SUCCESS`, the same `paymentId`, `terminalId`, `orderId`, amount and currency as your order. If the API cannot be reached or does not show the payment as finished yet (`CREATED`, `PENDING`), answer HTTP 503 and MIA POS sends the callback again later.
4. Mark the order paid only while it waits for payment, under a lock on the order: the callback and the client's return can arrive at the same time.

Example:

```php
require_once __DIR__ . '/src/MiaPosSdk.php';

use Finergy\MiaPosSdk\MiaPosSdk;
use Finergy\MiaPosSdk\Exceptions\ValidationException;
use Finergy\MiaPosSdk\Exceptions\ClientApiException;

$baseUrl = 'https://ecomm-test.miapos.md/';
$merchantId = 'your_merchant_id';
$secretKey = 'your_secret_key';
$terminalId = 'your_terminal_id';

$sdk = MiaPosSdk::getInstance($baseUrl, $merchantId, $secretKey);

// Retrieve callback data (replace with actual input)
$inputJson = file_get_contents('php://input');
$callbackData = json_decode($inputJson, true);

$result = $callbackData['result'];
$signature = $callbackData['signature'];

try {
    $signString = $sdk->formSignStringByResult($result);
    $isValidSignature = $sdk->verifySignature($signString, $signature);
} catch (ValidationException $e) {
    $isValidSignature = false;
} catch (ClientApiException $e) {
    http_response_code(503); // public key not available, MIA POS will retry
    exit('Retry later');
}

// Fetch the order and the paymentId you saved for it
$order = getOrderFromDatabase($result['orderId']);

if (!$isValidSignature || !$order
    || $result['paymentId'] !== $order['paymentId']
    || $result['terminalId'] !== $terminalId) {
    http_response_code(400);
    exit('Invalid callback');
}

if ($result['status'] === 'SUCCESS') {
    try {
        $payment = $sdk->getPaymentStatus($order['paymentId']);
    } catch (ClientApiException $e) {
        http_response_code(503); // MIA POS will retry
        exit('Retry later');
    }

    $status = isset($payment['status']) ? $payment['status'] : '';
    if (!in_array($status, ['SUCCESS', 'FAILED', 'DECLINED', 'EXPIRED'], true)) {
        http_response_code(503); // not finished yet, MIA POS will retry
        exit('Retry later');
    }

    if (isPaymentConfirmed($payment, $order, $terminalId)) { // see section 3
        // Lock the order row (SELECT ... FOR UPDATE) and mark the order paid if it still waits for payment
    }
    // Otherwise leave the order unchanged and log it: a retry would get the same answer
}
echo 'OK';
```

---

## Notes

1. Always test your integration in the **test environment** before going live.
2. Ensure secure storage of your API credentials (`merchantId`, `secretKey`) and do not expose them in client-side code.