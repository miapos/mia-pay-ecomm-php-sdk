<?php

namespace Finergy\MiaPosSdk;

require_once 'MiaPosApiClient.php';
require_once 'MiaPosAuthClient.php';

use Finergy\MiaPosSdk\Exceptions\ValidationException;
use Finergy\MiaPosSdk\Exceptions\ClientApiException;

/**
 * Class MiaPosSdk
 *
 * Main SDK class for interacting with the Mia POS Ecomm API.
 * Provides methods to create payments, check payment statuses,
 * verify signatures, and manage result strings.
 */
class MiaPosSdk
{
    /**
     * Fields of a payment result that MIA POS signs. Only the values are signed, sorted by field name
     * and joined with ';', so neither the names nor the separator are protected by the signature.
     */
    const SIGNED_RESULT_FIELDS = [
        'amount', 'currency', 'orderId', 'paymentDate', 'paymentId',
        'paymentType', 'status', 'swiftMessageId', 'swiftPayerBank', 'terminalId'
    ];

    /**
     * Fields every callback result carries. Without them the signed values could be moved between
     * the optional fields of another genuine result, so a result missing any of them is refused.
     */
    const REQUIRED_RESULT_FIELDS = [
        'terminalId', 'orderId', 'paymentId', 'status', 'amount', 'currency'
    ];

    /**
     * Limits of the field names a ValidationException quotes from a result: the names come from the request
     * (see quoteFieldNames()).
     */
    const MAX_QUOTED_FIELDS = 10;
    const MAX_QUOTED_NAME = 32;

    /**
     * @var MiaPosSdk|null Singleton instance of the SDK
     */
    private static $instance = null;
    private $apiClient;
    private $authClient;

    /**
     * MiaPosSdk constructor.
     *
     * Initializes the SDK with the base URL, Merchant ID, and Secret Key.
     *
     * @param string $baseUrl Base URL for the Mia POS API.
     * @param string $merchantId Merchant ID provided by Mia POS.
     * @param string $secretKey Secret Key for authentication.
     *
     * @throws ValidationException If any of the required parameters are missing.
     */
    private function __construct($baseUrl, $merchantId, $secretKey)
    {
        if (empty($baseUrl)) {
            throw new ValidationException('Base URL is required.');
        }

        if (empty($merchantId)) {
            throw new ValidationException('Merchant ID is required.');
        }

        if (empty($secretKey)) {
            throw new ValidationException('Secret Key is required.');
        }

        $this->authClient = new MiaPosAuthClient($baseUrl, $merchantId, $secretKey);
        $this->apiClient = new MiaPosApiClient($baseUrl);
    }

    /**
     * Returns a singleton instance of MiaPosSdk.
     *
     * @param string $baseUrl Base URL for the Mia POS API.
     * @param string $merchantId Merchant ID provided by Mia POS.
     * @param string $secretKey Secret Key for authentication.
     *
     * @return MiaPosSdk
     *
     * @throws ValidationException If required parameters are missing.
     */
    public static function getInstance($baseUrl, $merchantId, $secretKey)
    {
        if (self::$instance === null) {
            self::$instance = new MiaPosSdk($baseUrl, $merchantId, $secretKey);
        }
        return self::$instance;
    }

    /**
     * Creates a new payment.
     *
     * @param array $paymentData An associative array containing payment details by miaEcomm protocol
     * @return array Response from the API.
     *
     * @throws ValidationException If required parameters are missing.
     * @throws ClientApiException If there is an API error during the request.
     */
    public function createPayment($paymentData)
    {
        $requiredFields = [
            'terminalId', 'orderId', 'amount', 'currency', 'payDescription'
        ];

        $this->validateParameters($paymentData, $requiredFields);
        $token = $this->getAccessToken();
        return $this->apiClient->createPayment($token, $paymentData);
    }

    /**
     * Retrieves the status of a payment by its ID.
     *
     * @param string $paymentId The unique payment ID.
     *
     * @return array Response from the API.
     *
     * @throws ValidationException If the payment ID is empty.
     * @throws ClientApiException If there is an API error during the request.
     */
    public function getPaymentStatus($paymentId)
    {
        if (empty($paymentId)) {
            throw new ValidationException('Payment ID is required.');
        }
        $token = $this->getAccessToken();
        return $this->apiClient->getPaymentStatus($token, $paymentId);
    }

    /**
     * Fetches the public key MIA POS signs callbacks with (base64 DER, without the PEM header). The key is
     * not secret: cache it. Fetch it again when it is older than a day, or when a signature does not match a
     * cached key that is at least 5 minutes old (MIA POS may have changed the key); never on every request,
     * so forged callbacks cannot make you call the API.
     *
     * @return string
     *
     * @throws ValidationException If the API answer holds no key.
     * @throws ClientApiException If there is an API error during the request.
     */
    public function getPublicKey()
    {
        $publicKey = $this->apiClient->getPublicKey($this->getAccessToken());
        if (!is_string($publicKey) || $publicKey === '') {
            throw new ValidationException('Public key is missing in the response.');
        }
        return $publicKey;
    }

    /**
     * Verifies the signature of a payment result with a public key fetched from the API now. A callback
     * handler should keep the key instead: see getPublicKey() and verifySignatureWithKey().
     *
     * @param string $result_str The result string to verify.
     * @param string $signature The provided signature.
     *
     * @return bool True if the signature is valid; otherwise, false.
     *
     * @throws ValidationException If required parameters are missing.
     * @throws ClientApiException If there is an API error during the request.
     */
    public function verifySignature($result_str, $signature)
    {
        self::checkSignatureInput($result_str, $signature);
        return $this->verifySignatureWithKey($result_str, $signature, $this->getPublicKey());
    }

    /**
     * Verifies the signature of a payment result with a public key you already have (from getPublicKey()),
     * without calling the API.
     *
     * @param string $result_str The result string to verify.
     * @param string $signature The provided signature.
     * @param string $publicKey The key as getPublicKey() returns it.
     *
     * @return bool True if the signature is valid; otherwise, false.
     *
     * @throws ValidationException If a parameter is missing or the key cannot be parsed.
     */
    public function verifySignatureWithKey($result_str, $signature, $publicKey)
    {
        self::checkSignatureInput($result_str, $signature);
        if (!is_string($publicKey) || $publicKey === '') {
            throw new ValidationException('Public key is required.');
        }

        $publicKeyPem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split($publicKey, 64, "\n") . "-----END PUBLIC KEY-----";
        $publicKeyResource = openssl_pkey_get_public($publicKeyPem);

        if ($publicKeyResource === false) {
            throw new ValidationException('Failed to parse the public key.');
        }

        // A signature that is not valid base64 is a signature that does not match, not an error:
        // the caller answers it like any other invalid signature.
        $decodedSignature = base64_decode($signature, true);
        if ($decodedSignature === false || $decodedSignature === '') {
            if (PHP_VERSION_ID < 80000) {
                openssl_free_key($publicKeyResource);
            }
            return false;
        }

        $verified = openssl_verify(
            $result_str,
            $decodedSignature,
            $publicKeyResource,
            OPENSSL_ALGO_SHA256
        );

        if (PHP_VERSION_ID < 80000) {
            openssl_free_key($publicKeyResource);
        }

        return $verified === 1;
    }

    /**
     * @throws ValidationException If the result string is empty or the signature is not a non-empty string.
     */
    private static function checkSignatureInput($result_str, $signature)
    {
        if (empty($result_str)) {
            throw new ValidationException('Result string is required.');
        }

        if (!is_string($signature) || $signature === '') {
            throw new ValidationException('Signature is required.');
        }
    }

    /**
     * Forms a signature string based on result data.
     *
     * Only the fields in SIGNED_RESULT_FIELDS are accepted, and no value may contain ';'. Otherwise
     * extra fields or a value split across fields could rebuild the string of another genuine result.
     * The fields in REQUIRED_RESULT_FIELDS must be present and not empty. An optional field that is
     * absent or null is left out, as MIA POS does when it signs.
     *
     * A valid signature does not prove that the payment belongs to your shop: one signing key serves
     * all merchants of the bank. Compare paymentId and terminalId with your order and confirm the
     * payment with getPaymentStatus() before you ship.
     *
     * @param array $result_data The `result` object of a callback received on callbackUrl. The response
     *                           of getPaymentStatus() is not signed and is not meant for this method.
     *
     * @return string Generated string for the data set, for signature verification.
     *
     * @throws ValidationException If the result data is invalid, has a field MIA POS does not sign,
     *                             a value with ';' or misses a required field.
     */
    public function formSignStringByResult($result_data)
    {
        if (empty($result_data) || !is_array($result_data)) {
            throw new ValidationException('Result data must be a non-empty array.');
        }

        $invalidFields = [];
        foreach ($result_data as $key => $value) {
            if (!in_array((string)$key, self::SIGNED_RESULT_FIELDS, true) || !self::isSignableValue($key, $value)) {
                $invalidFields[] = (string)$key;
            }
        }

        if (!empty($invalidFields)) {
            $quoted = self::quoteFieldNames($invalidFields);
            throw new ValidationException(
                'Result data has fields that MIA POS does not sign or values that cannot be signed: ' . implode(', ', $quoted),
                $quoted
            );
        }

        $missingFields = [];
        foreach (self::REQUIRED_RESULT_FIELDS as $field) {
            if (!isset($result_data[$field]) || (string)$result_data[$field] === '') {
                $missingFields[] = $field;
            }
        }

        if (!empty($missingFields)) {
            throw new ValidationException(
                'Result data misses required fields: ' . implode(', ', $missingFields),
                $missingFields
            );
        }

        $result_data = array_filter($result_data, function ($value) {
            return $value !== null;
        });
        ksort($result_data);

        $result_str = implode(
            ';',
            array_map(function ($key, $value) {
                if ($key === 'amount') {
                    return number_format((float)$value, 2, '.', '');
                }
                return (string)$value;
            }, array_keys($result_data), $result_data)
        );

        return $result_str;
    }

    /**
     * Field names of the request as a ValidationException may quote them: at most MAX_QUOTED_FIELDS names,
     * then '...'; each one cut to MAX_QUOTED_NAME characters, other characters than letters, digits, '_' and
     * '-' replaced by '?'.
     *
     * @param string[] $names
     * @return string[]
     */
    private static function quoteFieldNames(array $names)
    {
        $quoted = [];
        foreach (array_slice($names, 0, self::MAX_QUOTED_FIELDS) as $name) {
            $quoted[] = substr(preg_replace('/[^A-Za-z0-9_-]/', '?', (string)$name), 0, self::MAX_QUOTED_NAME);
        }
        if (count($names) > self::MAX_QUOTED_FIELDS) {
            $quoted[] = '...';
        }
        return $quoted;
    }

    /**
     * A value can be signed when it is null (left out), a string or a number without ';'.
     * The amount must be numeric.
     *
     * @param string $key Field name.
     * @param mixed $value Field value.
     * @return bool
     */
    private static function isSignableValue($key, $value)
    {
        if ($value === null) {
            return true;
        }
        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            return false;
        }
        if ($key === 'amount' && !is_numeric($value)) {
            return false;
        }
        return strpos((string)$value, ';') === false;
    }

    /**
     * Validate the required parameters.
     *
     * @param array $data Input data to validate.
     * @param array $requiredFields List of required fields.
     * @throws ValidationException If a required field is missing.
     */
    private function validateParameters($data, $requiredFields)
    {
        $missingFields = [];

        foreach ($requiredFields as $field) {
            if (!isset($data[$field]) || empty($data[$field])) {
                $missingFields[] = $field;
            }
        }

        if (!empty($missingFields)) {
            throw new ValidationException(
                'Missing required fields: ' . implode(', ', $missingFields)
            );
        }
    }


    private function getAccessToken()
    {
        return $this->authClient->getAccessToken();
    }
} 