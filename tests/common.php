<?php
// Helpers of the SDK tests. PHP 7.2 or newer. Synthetic keys and data only: the RSA keys are generated for each
// run (run.sh) in the directory H_KEYS_DIR names, and nothing reaches a network.

define('H_T_VIC', 'TVIC0001');
define('H_T_ATT', 'TATT0002');
define('H_P_VIC', '11111111-1111-4111-8111-111111111111');
define('H_P_ATT', '22222222-2222-4222-8222-222222222222');
define('H_DATE', '2026-11-30T10:00:00');

function h_keys($which = '')
{
    static $keys = array();
    if (isset($keys[$which])) {
        return $keys[$which];
    }
    $dir = (string)getenv('H_KEYS_DIR');
    if ($dir === '' || !is_file($dir . '/' . $which . 'private.pem')) {
        fwrite(STDERR, "No test keys: run the tests with tests/run.sh, which generates them\n");
        exit(2);
    }
    $priv = file_get_contents($dir . '/' . $which . 'private.pem');
    $pub = file_get_contents($dir . '/' . $which . 'public.pem');
    $b64 = preg_replace('/-----[A-Z ]+-----|\s+/', '', $pub);
    $keys[$which] = array('priv' => $priv, 'pub' => $pub, 'pub_b64' => $b64);
    return $keys[$which];
}

/** String ecomm-svc signs: non-null fields sorted by name (TreeMap), values only, joined with ';'. */
function h_ecomm_sign_string(array $result)
{
    $r = array();
    foreach ($result as $k => $v) {
        if ($v !== null) {
            $r[$k] = $v;
        }
    }
    ksort($r, SORT_STRING);
    $parts = array();
    foreach ($r as $k => $v) {
        $parts[] = $k === 'amount' ? number_format((float)$v, 2, '.', '') : (string)$v;
    }
    return implode(';', $parts);
}

function h_sign(array $result)
{
    $k = h_keys();
    $pkey = openssl_pkey_get_private($k['priv']);
    openssl_sign(h_ecomm_sign_string($result), $sig, $pkey, OPENSSL_ALGO_SHA256);
    return base64_encode($sig);
}

function h_result($payId, $status, $amount, $terminal, $orderId)
{
    return array(
        'terminalId' => $terminal,
        'orderId' => (string)$orderId,
        'paymentId' => $payId,
        'status' => $status,
        'amount' => $amount,
        'currency' => 'MDL',
        'paymentType' => 'qr',
        'paymentDate' => H_DATE,
    );
}

/** The forged pair: G is the attacker's genuine (signed) result, F the forged body for the victim's order. */
function h_forgery($kind)
{
    // The attacker creates its own payment (own terminal, 1 MDL) with a crafted free-text orderId.
    $crafted = '5;2026-11-30T09:00:00;' . H_P_VIC . ';qr;SUCCESS';
    $g = h_result(H_P_ATT, 'SUCCESS', 1.00, H_T_ATT, $crafted);
    $f = array(
        'amount' => 1.00,
        'currency' => 'MDL',
        'orderId' => '5',
        'paymentDate' => '2026-11-30T09:00:00',
        'paymentId' => H_P_VIC,
        'paymentType' => 'qr',
        'status' => 'SUCCESS',
    );
    if ($kind === 'semicolon') {
        $f['swiftMessageId'] = H_DATE . ';' . H_P_ATT . ';qr;SUCCESS;' . H_T_ATT;
    } else {
        $f['sx1'] = H_DATE;
        $f['sx2'] = H_P_ATT;
        $f['sx3'] = 'qr';
        $f['sx4'] = 'SUCCESS';
        $f['sx5'] = H_T_ATT;
    }
    return array($g, $f);
}

/** Genuine results as ecomm-svc sends them (JSON numbers as Jackson writes them), for the sign-string identity check. */
function h_sign_vectors()
{
    $v = array();
    foreach (array('100', '100.5', '100.50', '0.01', '1234567.89') as $amount) {
        foreach (array(false, true) as $swift) {
            $json = '{"terminalId":"' . H_T_VIC . '","orderId":"5","paymentId":"' . H_P_VIC . '","status":"SUCCESS","amount":' . $amount
                . ',"currency":"MDL","paymentType":"qr","paymentDate":"' . H_DATE . '"'
                . ($swift ? ',"swiftMessageId":"MSG-0001","swiftPayerBank":"MICBMD2X"' : '') . '}';
            $v['amount ' . $amount . ($swift ? ' with swift' : ' no swift')] = json_decode($json, true);
        }
    }
    return $v;
}
