# MIA POS PHP SDK
MIA POS, provided by Finergy Tech, allows secure payment processing using QR codes and direct payment requests.

This SDK allows merchants to integrate with the MIA POS ecommerce payment system. It simplifies the process of registering payments, retrieving payment statuses, and verifying signatures for callbacks. The SDK is designed to be lightweight and compatible with PHP applications.

---

## Requirements

- PHP version: **>= 5.6**
- PHP Extensions:
    - `curl`
    - `json`
    - `openssl`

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

In the examples below the order is an array with the keys `orderId`, `paymentId`, `returnToken`, `amount` and `currency`. Use your own storage.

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
    'callbackUrl' => 'https://your_callback_url',
    'successUrl' => 'https://your_success_url?orderId=order12345&token=' . $returnToken,
    'failUrl' => 'https://your_fail_url?orderId=order12345&token=' . $returnToken,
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
$order = getOrderFromDatabase(isset($_GET['orderId']) && is_string($_GET['orderId']) ? $_GET['orderId'] : '');
$token = isset($_GET['token']) && is_string($_GET['token']) ? $_GET['token'] : '';

if (!$order || $token === '' || !hash_equals((string)$order['returnToken'], $token)) {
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

Check the token and get the payment status as in section 2. Mark the order paid only when the API answer matches the order, as `isPaymentConfirmed()` below checks; the callback (section 4) uses the same check. Compare `paymentId` and the currency code without regard to letter case.

Example:

```php
// The token is checked and $payment = $sdk->getPaymentStatus($order['paymentId']) is read as in section 2
$terminalId = 'your_terminal_id';

function isPaymentConfirmed($payment, $order, $terminalId)
{
    return isset($payment['status'], $payment['paymentId'], $payment['terminalId'], $payment['orderId'], $payment['amount'], $payment['currency'])
        && $payment['status'] === 'SUCCESS'
        && strtolower($payment['paymentId']) === strtolower($order['paymentId'])
        && $payment['terminalId'] === $terminalId
        && (string)$payment['orderId'] === (string)$order['orderId']
        && number_format((float)$payment['amount'], 2, '.', '') === number_format((float)$order['amount'], 2, '.', '')
        && strtoupper($payment['currency']) === strtoupper($order['currency']);
}

if (isPaymentConfirmed($payment, $order, $terminalId)) {
    echo "Payment successful! Order ID: " . htmlspecialchars($order['orderId']);
    // Mark the order paid if it still waits for payment (lock the order row first, see section 4)
} else {
    echo "Payment could not be verified. Please contact support.";
}
```

---

### 4. Handling Callbacks (callbackUrl)

After the payment is finalized, the MIA POS system will send a signed callback to the `callbackUrl`. Use the SDK to verify the signature and process the callback data.

One key signs the callbacks of all merchants of the bank, so a valid signature does not prove that the payment is yours. Before you ship:

1. Check first that the callback `terminalId` is your terminal and that `paymentId` is the one you saved for the order. Answer every refusal with the same HTTP 400 and keep the reason in your log only, so that a caller cannot learn which terminals and orders are yours. A forged callback then costs you no API request.
2. `formSignStringByResult()` accepts only the fields MIA POS signs (`amount`, `currency`, `orderId`, `paymentDate`, `paymentId`, `paymentType`, `status`, `swiftMessageId`, `swiftPayerBank`, `terminalId`). It throws `ValidationException` for any other field, for a value with `;` and when `terminalId`, `orderId`, `paymentId`, `status`, `amount` or `currency` is missing or empty. Answer the same HTTP 400 and log this refusal as an error: if MIA POS starts sending a new field, every callback fails here until you update the SDK. Do not use `;` in your `orderId`.
3. Verify the signature with the MIA POS public key kept in your cache: `getPublicKey()` fetches the key, `verifySignatureWithKey()` checks a signature with it. The key is not secret, but keep it where only your application can write: a key planted there would make forged callbacks pass. Keep the cache outside the web root. Fetch it again when it is a day old, or when a signature does not match a key fetched at least 5 minutes ago (MIA POS may have changed it), never more often: otherwise forged callbacks make you call the API on every request. After a failed fetch, do not fetch again for a minute and answer HTTP 503 meanwhile. `verifySignature()` fetches the key on every call.
4. Confirm the payment with `getPaymentStatus()`: status `SUCCESS`, the same `paymentId`, `terminalId`, `orderId`, amount and currency as your order. If the API cannot be reached or does not show the payment as finished yet (`CREATED`, `PENDING`), answer HTTP 503 and MIA POS sends the callback again later.
5. Mark the order paid only while it waits for payment, under a lock on the order: the callback and the client's return can arrive at the same time.
6. If the API shows a successful payment that you cannot apply, because the order is already closed (for example cancelled, or paid by another payment: a possible double payment) or the payment does not match it, do not change the order. Add a note that only your staff can see, "payment received but not applied - check manually", log an error and answer HTTP 200.

Example (`examples/process_callback.php` in this repository has the full code, with `verifyWithCachedKey()`; the files in `examples/` show how to call the SDK, are not included in the Composer dist package and are not meant to be deployed on a web server):

```php
require_once __DIR__ . '/src/MiaPosSdk.php';

use Finergy\MiaPosSdk\MiaPosSdk;
use Finergy\MiaPosSdk\Exceptions\ValidationException;
use Finergy\MiaPosSdk\Exceptions\ClientApiException;

$baseUrl = 'https://ecomm-test.miapos.md/';
$merchantId = 'your_merchant_id';
$secretKey = 'your_secret_key';
$terminalId = 'your_terminal_id';
$keyCacheFile = '/path/outside/the/web/root/mia_pos_public_key.json'; // only your application may write there

$sdk = MiaPosSdk::getInstance($baseUrl, $merchantId, $secretKey);

// The same answer for every refusal; the reason goes to your log only
function refuseCallback($reason, $level = 'warning')
{
    error_log("MIA POS callback refused [$level]: $reason");
    http_response_code(400);
    exit('Invalid callback');
}

// Read the callback body
$callbackData = json_decode(file_get_contents('php://input'), true);

if (!is_array($callbackData) || !isset($callbackData['result'], $callbackData['signature'])
    || !is_array($callbackData['result']) || !is_string($callbackData['signature'])) {
    refuseCallback('invalid body');
}

$result = $callbackData['result'];

// 1. Your terminal, and the paymentId you saved for the order
$order = isset($result['orderId']) && is_scalar($result['orderId'])
    ? getOrderFromDatabase((string)$result['orderId']) : null;

if (!$order || !isset($result['terminalId'], $result['paymentId'])
    || $result['terminalId'] !== $terminalId || !is_string($result['paymentId'])
    || strtolower($result['paymentId']) !== strtolower($order['paymentId'])) {
    refuseCallback('not the payment of this order on this terminal');
}

// 2. Only the fields MIA POS signs; also checks that terminalId, orderId, paymentId, status, amount
// and currency are present
try {
    $signString = $sdk->formSignStringByResult($result);
} catch (ValidationException $e) {
    refuseCallback('result not accepted, update the SDK if MIA POS added a field: ' . $e->getMessage(), 'error');
}

// 3. The signature, checked with the cached public key
try {
    $isValidSignature = verifyWithCachedKey($sdk, $signString, $callbackData['signature'], $keyCacheFile);
} catch (ClientApiException $e) {
    http_response_code(503); // public key not available, MIA POS will retry
    exit('Retry later');
} catch (ValidationException $e) {
    http_response_code(503); // the key the API returned cannot be used, MIA POS will retry
    exit('Retry later');
}

if (!$isValidSignature) {
    refuseCallback('invalid signature');
}

// 4. The API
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
        // Lock the order row (SELECT ... FOR UPDATE). If the order still waits for payment, mark it paid.
        // If it is already closed (for example cancelled, or paid by another payment), leave it as it is,
        // add a staff-only note "payment received but not applied - check manually" and log an error.
    } elseif ($status === 'SUCCESS') {
        // Paid, but not as the order expects (amount, currency, terminal): leave the order as it is,
        // add the same staff-only note and log an error.
    }
    // Any other final status leaves the order unchanged: a retry would get the same answer
}
echo 'OK';
```

---

## Notes

1. Always test your integration in the **test environment** before going live.
2. Ensure secure storage of your API credentials (`merchantId`, `secretKey`) and do not expose them in client-side code.
3. `MiaPosSdk::SIGNED_RESULT_FIELDS` lists exactly the fields MIA POS signs in a callback `result`. When MIA POS adds a field there, the SDK list is updated in the same release; an older SDK refuses such callbacks with `ValidationException`. Log these refusals as errors, so that you notice when you need to update.
4. API requests time out after 5 seconds to connect and 10 seconds in total. A callback handler answers HTTP 503 in that case, and MIA POS sends the callback again.
5. A `ValidationException` quotes at most 10 field names from the callback, each cut to 32 characters, with every character other than a letter, a digit, `_` or `-` replaced by `?`.

---

## Changelog

### 1.1.0

This is a security release. It is numbered 1.1.0, not 2.0.0, so that projects that require `^1.0` receive it; read the behaviour changes below before you upgrade.

- **Behaviour change - review before upgrade:** `formSignStringByResult()` accepts only the `result` object of a callback. It throws `ValidationException` for a field MIA POS does not sign, a value with `;`, a value that is not a string or a number, a non-numeric `amount`, and a missing or empty `terminalId`, `orderId`, `paymentId`, `status`, `amount` or `currency`. If your code passes anything else, for example the whole callback body, pass only `result`.
- **The signed field set is fixed:** `MiaPosSdk::SIGNED_RESULT_FIELDS` lists the fields MIA POS signs today. If MIA POS adds a signed field, callbacks with it are refused until you install the SDK release that adds it; the MIA POS plugins for CS-Cart and OpenCart carry their own copy of the list and are released together with the SDK.
- `verifySignatureWithKey()` decodes the signature in strict base64 mode and returns `false` for a signature that is not valid base64, instead of decoding the characters it can.
- Composer requires the `openssl` extension, which the signature check uses.
- `examples/` is no longer in the Composer dist package (`.gitattributes` leaves it out, with `tests/`); read the examples in the repository.
- New `getPublicKey()` and `verifySignatureWithKey()`: verify callbacks with a public key you keep in a cache instead of fetching it for every callback, as `verifySignature()` does.
- `verifySignature()` throws `ValidationException` when the signature is not a non-empty string.
- `ValidationException` messages quote at most 10 field names from the callback, shortened and with unexpected characters replaced.
- **Behaviour change:** API requests time out: 5 seconds to connect, 10 seconds in total. Before, a request waited up to 60 seconds to connect and had no limit in total.
- `getPaymentStatus()` URL-encodes the payment id.
- README and examples: check `terminalId` and `paymentId` before the signature and answer every refusal with the same HTTP 400, verify the signature with a cached public key and wait a minute after a failed key fetch, confirm a callback with `getPaymentStatus()` before you ship, log refusals of unknown fields as errors, check a random token on the return URLs, keep error details in your log. The callback example sets the HTTP status of every answer (400, 503, 500, 200) and keeps the key in `examples/var/mia_pos_public_key.json`, which Git ignores. Keep your own key cache outside the web root, and do not deploy `examples/`.
