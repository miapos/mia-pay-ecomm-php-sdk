<?php
namespace Finergy\MiaPosSdk;

// Stub of the SDK API client: returns the test public key (or $GLOBALS['H_SDK_KEY'] when a test sets one),
// so the real verifySignature runs with openssl. Counts the key fetches.
class MiaPosApiClient
{
    public function __construct($baseUrl)
    {
    }

    public function getPublicKey($token)
    {
        $GLOBALS['H_SDK_KEY_CALLS'] = isset($GLOBALS['H_SDK_KEY_CALLS']) ? $GLOBALS['H_SDK_KEY_CALLS'] + 1 : 1;
        if (array_key_exists('H_SDK_KEY', $GLOBALS)) {
            return $GLOBALS['H_SDK_KEY'];
        }
        $k = \h_keys();
        return $k['pub_b64'];
    }
}
