<?php
namespace Finergy\MiaPosSdk;

class MiaPosAuthClient
{
    public function __construct($baseUrl, $merchantId, $secretKey)
    {
    }

    public function getAccessToken()
    {
        return 'synthetic-token';
    }
}
