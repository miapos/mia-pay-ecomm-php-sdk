### MIA POS PHP SDK

MIA POS, furnizat de Finergy Tech, permite procesarea sigură a plăților folosind coduri QR și cereri directe de plată.

Acest SDK permite comercianților să integreze sistemul de plăți online MIA POS. Simplifică procesul de înregistrare a plăților, obținerea statusurilor acestora și verificarea semnăturilor pentru callback-uri. SDK-ul este conceput să fie ușor de utilizat și compatibil cu aplicațiile PHP.

---

## Cerințe

- Versiune PHP: **>= 5.6**
- Extensii PHP:
    - `curl`
    - `json`
    - `openssl`

Asigurați-vă că aceste extensii sunt activate în configurația PHP (`php.ini`).

---

## Instalare

### Utilizând Composer

1. Rulați următoarea comandă pentru a adăuga SDK-ul în proiectul dvs.:
   ```bash
   composer require miapos/mia-pos-sdk
   ```

2. Includeți autoloader-ul Composer în proiect:
   ```php
   require_once __DIR__ . '/vendor/autoload.php';
   ```

### Instalare Manuală

1. Descărcați sau clonați acest repository.
2. Adăugați folderul `src` în directorul proiectului dvs.
3. Includeți manual fișierele SDK:
   ```php
   require_once __DIR__ . '/cale-către-sdk/src/MiaPosSdk.php';
   require_once __DIR__ . '/cale-către-sdk/src/Exceptions/ValidationException.php';
   require_once __DIR__ . '/cale-către-sdk/src/Exceptions/ClientApiException.php';
   ```

---

## Începeți Utilizarea

### Obținerea Credențialelor API

Pentru a utiliza sistemul de plăți online MIA POS, trebuie să obțineți următoarele credențiale de la bancă:

- `baseUrl` (Endpoint API)
- `merchantId` (Identificatorul comerciantului)
- `secretKey` (Cheia de autentificare)

Toate integrările trebuie testate mai întâi în **mediul de testare** furnizat de bancă.

---

## Fluxul de Utilizare

### 1. Înregistrarea unei Plăți

Când un client alege să plătească prin MIA POS pe site-ul dvs., trebuie să înregistrați plata în sistemul MIA POS.

- **Input**: Datele plății (de ex., sumă, monedă, orderId).
- **Output**: Un `paymentId` și un URL `checkoutPage` pentru redirecționarea clientului pentru confirmarea plății.

În exemplele de mai jos comanda este un array cu cheile `orderId`, `paymentId`, `returnToken`, `amount` și `currency`. Folosiți propria stocare.

Exemplu:

```php
require_once __DIR__ . '/src/MiaPosSdk.php';

use Finergy\MiaPosSdk\MiaPosSdk;

$baseUrl = 'https://ecomm-test.miapos.md/';
$merchantId = 'merchantul_dvs';
$secretKey = 'cheia_secretă';

$sdk = MiaPosSdk::getInstance($baseUrl, $merchantId, $secretKey);

// Token aleatoriu pentru URL-urile de revenire: îl primește înapoi doar clientul care a inițiat plata
// (random_bytes cere PHP 7; pe PHP 5.6 folosiți bin2hex(openssl_random_pseudo_bytes(16)))
$returnToken = bin2hex(random_bytes(16));

$paymentData = [
    'terminalId' => 'TE0001',
    'orderId' => 'comanda12345',
    'amount' => 150.75,
    'currency' => 'MDL',
    'language' => 'ro',
    'payDescription' => 'Plată pentru comanda #12345',
    'callbackUrl' => 'https://callback_url_dvs',
    'successUrl' => 'https://success_url_dvs?orderId=comanda12345&token=' . $returnToken,
    'failUrl' => 'https://fail_url_dvs?orderId=comanda12345&token=' . $returnToken,
    'directRedirect' => false, // Opțional. Doar QR. Dacă true, utilizatorii mobili sunt redirecționați automat către aplicația bancară.
];

$response = $sdk->createPayment($paymentData);

$paymentId = $response['paymentId'];
$checkoutPage = $response['checkoutPage'];

// Salvați $paymentId și $returnToken împreună cu comanda și redirecționați clientul la $checkoutPage
header("Location: $checkoutPage");
```

> **`directRedirect`** *(opțional, boolean, implicit: `false`, doar QR)*: Când este setat la `true`, pagina de checkout redirecționează automat utilizatorii mobili către aplicația bancară, fără a fi necesară apăsarea manuală a unui buton. Pagina continuă să verifice statusul plății în fundal și redirecționează către `successUrl`/`failUrl` la finalizare.

---

### 2. Gestionarea Eșecului Plății (failUrl)

Când plata eșuează, clientul va fi redirecționat către `failUrl` specificat în timpul înregistrării plății. Parametrii cererii vor include aceleași date transmise în timpul înregistrării plății, cum ar fi `orderId`.

Oricine poate deschide acest URL, deci nu vă bazați pe parametrii lui: verificați tokenul adăugat în URL, apoi cereți API-ului statusul plății salvate pentru comandă. Modificați comanda doar cât timp așteaptă plata și doar după răspunsul API-ului. Dacă API-ul nu răspunde sau statusul este necunoscut, lăsați comanda neschimbată.

Exemplu:

```php
require_once __DIR__ . '/src/MiaPosSdk.php';

use Finergy\MiaPosSdk\MiaPosSdk;
use Finergy\MiaPosSdk\Exceptions\ClientApiException;

$baseUrl = 'https://ecomm-test.miapos.md/';
$merchantId = 'merchantul_dvs';
$secretKey = 'cheia_secretă';

$sdk = MiaPosSdk::getInstance($baseUrl, $merchantId, $secretKey);

// Găsiți comanda cu paymentId și tokenul salvate pentru ea
$order = getOrderFromDatabase(isset($_GET['orderId']) && is_string($_GET['orderId']) ? $_GET['orderId'] : '');
$token = isset($_GET['token']) && is_string($_GET['token']) ? $_GET['token'] : '';

if (!$order || $token === '' || !hash_equals((string)$order['returnToken'], $token)) {
    exit('Cerere invalidă');
}

try {
    $payment = $sdk->getPaymentStatus($order['paymentId']);
} catch (ClientApiException $e) {
    exit('Plata nu a putut fi verificată încă. Reîncărcați pagina mai târziu.');
}

$status = isset($payment['status']) ? $payment['status'] : '';
if (in_array($status, ['FAILED', 'DECLINED', 'EXPIRED'], true)) {
    echo "Plata a eșuat. Încercați din nou.";
    // Dacă comanda încă așteaptă plata, marcați-o ca eșuată
} else {
    echo "Plata este în curs de procesare.";
    // O plată reușită se confirmă ca pe successUrl (secțiunea 3)
}
```

---

### 3. Gestionarea Plății Reușite (successUrl)

Când plata reușește, clientul va fi redirecționat către `successUrl`. Parametrii cererii vor include aceleași date transmise în timpul înregistrării plății, cum ar fi `orderId`.

Verificați tokenul și obțineți statusul plății ca în secțiunea 2. Marcați comanda ca achitată doar când răspunsul API-ului corespunde comenzii, cum verifică `isPaymentConfirmed()` mai jos; callback-ul (secțiunea 4) folosește aceeași verificare. Comparați `paymentId` și codul valutei fără a ține cont de majuscule.

Exemplu:

```php
// Tokenul este verificat și $payment = $sdk->getPaymentStatus($order['paymentId']) este obținut ca în secțiunea 2
$terminalId = 'terminalul_dvs';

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
    echo "Plata a fost efectuată cu succes! Comanda: " . htmlspecialchars($order['orderId']);
    // Marcați comanda ca achitată dacă încă așteaptă plata (blocați mai întâi rândul comenzii, vezi secțiunea 4)
} else {
    echo "Plata nu a putut fi verificată. Contactați suportul.";
}
```

---

### 4. Gestionarea Callback-urilor (callbackUrl)

După finalizarea plății, sistemul MIA POS va trimite un callback semnat către `callbackUrl`. Utilizați SDK-ul pentru a verifica semnătura și pentru a procesa datele din callback.

Aceeași cheie semnează callback-urile tuturor comercianților băncii, deci o semnătură validă nu dovedește că plata este a dvs. Înainte de a livra comanda:

1. Verificați mai întâi că `terminalId` din callback este terminalul dvs. și că `paymentId` este cel salvat pentru comandă. Întoarceți același HTTP 400 la orice refuz și păstrați motivul doar în log, ca cel care trimite cererea să nu afle ce terminale și comenzi sunt ale dvs. Un callback fals nu vă costă atunci nicio cerere către API.
2. `formSignStringByResult()` acceptă doar câmpurile semnate de MIA POS (`amount`, `currency`, `orderId`, `paymentDate`, `paymentId`, `paymentType`, `status`, `swiftMessageId`, `swiftPayerBank`, `terminalId`). Aruncă `ValidationException` pentru orice alt câmp, pentru o valoare cu `;` și când `terminalId`, `orderId`, `paymentId`, `status`, `amount` sau `currency` lipsește sau este gol. Întoarceți același HTTP 400 și scrieți acest refuz în log ca eroare: dacă MIA POS începe să trimită un câmp nou, fiecare callback va fi refuzat aici până când actualizați SDK-ul. Nu folosiți `;` în `orderId`.
3. Verificați semnătura cu cheia publică MIA POS păstrată în cache-ul dvs.: `getPublicKey()` obține cheia, `verifySignatureWithKey()` verifică semnătura cu ea. Cheia nu este secretă, dar păstrați-o acolo unde doar aplicația dvs. poate scrie: o cheie pusă acolo de altcineva ar face să treacă callback-uri false. Păstrați cache-ul în afara rădăcinii web. Obțineți-o din nou când are o zi sau când o semnătură nu corespunde unei chei obținute cu cel puțin 5 minute în urmă (MIA POS ar fi putut să o schimbe), niciodată mai des: altfel callback-urile false vă fac să apelați API-ul la fiecare cerere. După o obținere eșuată, nu încercați din nou timp de un minut și răspundeți între timp cu HTTP 503. `verifySignature()` obține cheia la fiecare apel.
4. Confirmați plata cu `getPaymentStatus()`: status `SUCCESS`, același `paymentId`, `terminalId`, `orderId`, aceeași sumă și valută ca în comandă. Dacă API-ul nu răspunde sau nu arată încă plata ca finalizată (`CREATED`, `PENDING`), întoarceți HTTP 503, iar MIA POS va retrimite callback-ul mai târziu.
5. Marcați comanda ca achitată doar cât timp așteaptă plata și sub un lock pe comandă: callback-ul și revenirea clientului pot sosi în același timp.
6. Dacă API-ul arată o plată reușită pe care nu o puteți aplica, pentru că comanda este deja închisă (de exemplu anulată sau achitată cu altă plată: o posibilă plată dublă) sau plata nu corespunde comenzii, nu modificați comanda. Adăugați o notă vizibilă doar personalului dvs., „plata a fost primită, dar nu a fost aplicată - verificați manual”, scrieți o eroare în log și întoarceți HTTP 200.

Exemplu (codul complet, cu `verifyWithCachedKey()`, este în `examples/process_callback.php` din acest repository; fișierele din `examples/` arată cum se apelează SDK-ul, nu sunt incluse în pachetul dist Composer și nu sunt făcute pentru a fi publicate pe un server web):

```php
require_once __DIR__ . '/src/MiaPosSdk.php';

use Finergy\MiaPosSdk\MiaPosSdk;
use Finergy\MiaPosSdk\Exceptions\ValidationException;
use Finergy\MiaPosSdk\Exceptions\ClientApiException;

$baseUrl = 'https://ecomm-test.miapos.md/';
$merchantId = 'merchantul_dvs';
$secretKey = 'cheia_secretă';
$terminalId = 'terminalul_dvs';
$keyCacheFile = '/path/outside/the/web/root/mia_pos_public_key.json'; // doar aplicația dvs. poate scrie acolo

$sdk = MiaPosSdk::getInstance($baseUrl, $merchantId, $secretKey);

// Același răspuns la orice refuz; motivul ajunge doar în log
function refuseCallback($reason, $level = 'warning')
{
    error_log("MIA POS callback refused [$level]: $reason");
    http_response_code(400);
    exit('Invalid callback');
}

// Citiți corpul callback-ului
$callbackData = json_decode(file_get_contents('php://input'), true);

if (!is_array($callbackData) || !isset($callbackData['result'], $callbackData['signature'])
    || !is_array($callbackData['result']) || !is_string($callbackData['signature'])) {
    refuseCallback('invalid body');
}

$result = $callbackData['result'];

// 1. Terminalul dvs. și paymentId salvat pentru comandă
$order = isset($result['orderId']) && is_scalar($result['orderId'])
    ? getOrderFromDatabase((string)$result['orderId']) : null;

if (!$order || !isset($result['terminalId'], $result['paymentId'])
    || $result['terminalId'] !== $terminalId || !is_string($result['paymentId'])
    || strtolower($result['paymentId']) !== strtolower($order['paymentId'])) {
    refuseCallback('not the payment of this order on this terminal');
}

// 2. Doar câmpurile semnate de MIA POS; verifică și prezența câmpurilor terminalId, orderId, paymentId,
// status, amount și currency
try {
    $signString = $sdk->formSignStringByResult($result);
} catch (ValidationException $e) {
    refuseCallback('result not accepted, update the SDK if MIA POS added a field: ' . $e->getMessage(), 'error');
}

// 3. Semnătura, verificată cu cheia publică din cache
try {
    $isValidSignature = verifyWithCachedKey($sdk, $signString, $callbackData['signature'], $keyCacheFile);
} catch (ClientApiException $e) {
    http_response_code(503); // cheia publică nu este disponibilă, MIA POS va reîncerca
    exit('Retry later');
} catch (ValidationException $e) {
    http_response_code(503); // cheia primită de la API nu poate fi folosită, MIA POS va reîncerca
    exit('Retry later');
}

if (!$isValidSignature) {
    refuseCallback('invalid signature');
}

// 4. API-ul
if ($result['status'] === 'SUCCESS') {
    try {
        $payment = $sdk->getPaymentStatus($order['paymentId']);
    } catch (ClientApiException $e) {
        http_response_code(503); // MIA POS va reîncerca
        exit('Retry later');
    }

    $status = isset($payment['status']) ? $payment['status'] : '';
    if (!in_array($status, ['SUCCESS', 'FAILED', 'DECLINED', 'EXPIRED'], true)) {
        http_response_code(503); // plata nu este încă finalizată, MIA POS va reîncerca
        exit('Retry later');
    }

    if (isPaymentConfirmed($payment, $order, $terminalId)) { // vezi secțiunea 3
        // Blocați rândul comenzii (SELECT ... FOR UPDATE). Dacă comanda încă așteaptă plata, marcați-o ca achitată.
        // Dacă este deja închisă (de exemplu anulată sau achitată cu altă plată), lăsați-o neschimbată, adăugați
        // o notă doar pentru personal „plata a fost primită, dar nu a fost aplicată - verificați manual” și scrieți
        // o eroare în log.
    } elseif ($status === 'SUCCESS') {
        // Plătită, dar nu așa cum așteaptă comanda (sumă, valută, terminal): lăsați comanda neschimbată,
        // adăugați aceeași notă doar pentru personal și scrieți o eroare în log.
    }
    // Orice alt status final lasă comanda neschimbată: o reîncercare ar primi același răspuns
}
echo 'OK';
```

---

### Note

1. Testați întotdeauna integrarea pe **mediul de testare** înainte de a trece la producție.
2. Asigurați stocarea sigură a credențialelor API (`merchantId`, `secretKey`) și nu le expuneți în codul clientului.
3. `MiaPosSdk::SIGNED_RESULT_FIELDS` conține exact câmpurile pe care MIA POS le semnează în `result` din callback. Când MIA POS adaugă un câmp acolo, lista din SDK se actualizează în aceeași versiune; un SDK mai vechi refuză astfel de callback-uri cu `ValidationException`. Scrieți aceste refuzuri în log ca erori, ca să observați când trebuie să actualizați SDK-ul.
4. Cererile către API expiră după 5 secunde pentru conectare și 10 secunde în total. În acest caz handler-ul de callback întoarce HTTP 503, iar MIA POS retrimite callback-ul.
5. Un `ValidationException` citează cel mult 10 nume de câmpuri din callback, fiecare scurtat la 32 de caractere, cu orice caracter în afară de litere, cifre, `_` și `-` înlocuit cu `?`.

---

## Istoricul versiunilor

### 1.1.0

Aceasta este o versiune de securitate. Are numărul 1.1.0, nu 2.0.0, ca proiectele care cer `^1.0` să o primească; citiți schimbările de comportament de mai jos înainte de actualizare.

- **Schimbare de comportament - verificați înainte de actualizare:** `formSignStringByResult()` acceptă doar obiectul `result` dintr-un callback. Aruncă `ValidationException` pentru un câmp pe care MIA POS nu îl semnează, o valoare cu `;`, o valoare care nu este șir sau număr, un `amount` nenumeric și pentru `terminalId`, `orderId`, `paymentId`, `status`, `amount` sau `currency` lipsă sau gol. Dacă codul dvs. transmite altceva, de exemplu tot corpul callback-ului, transmiteți doar `result`.
- **Setul de câmpuri semnate este fix:** `MiaPosSdk::SIGNED_RESULT_FIELDS` conține câmpurile pe care MIA POS le semnează astăzi. Dacă MIA POS adaugă un câmp semnat, callback-urile cu el sunt refuzate până instalați versiunea SDK care îl adaugă; modulele MIA POS pentru CS-Cart și OpenCart au propria copie a listei și se lansează împreună cu SDK-ul.
- `verifySignatureWithKey()` decodează semnătura în modul base64 strict și întoarce `false` pentru o semnătură care nu este base64 valid, în loc să decodeze caracterele pe care le poate.
- Composer cere extensia `openssl`, pe care o folosește verificarea semnăturii.
- `examples/` nu mai este în pachetul dist Composer (`.gitattributes` îl exclude, împreună cu `tests/`); citiți exemplele în repository.
- Metode noi `getPublicKey()` și `verifySignatureWithKey()`: verificați callback-urile cu o cheie publică păstrată în cache, în loc să o obțineți la fiecare callback, cum face `verifySignature()`.
- `verifySignature()` aruncă `ValidationException` când semnătura nu este un șir nevid.
- Mesajele `ValidationException` citează cel mult 10 nume de câmpuri din callback, scurtate și cu caracterele neașteptate înlocuite.
- **Schimbare de comportament:** cererile către API au timeout: 5 secunde pentru conectare, 10 secunde în total. Înainte, o cerere aștepta conectarea până la 60 de secunde și nu avea limită în total.
- `getPaymentStatus()` codifică id-ul plății în URL.
- README și exemplele: verificați `terminalId` și `paymentId` înainte de semnătură și întoarceți același HTTP 400 la orice refuz, verificați semnătura cu o cheie publică din cache și așteptați un minut după o obținere eșuată a cheii, confirmați callback-ul cu `getPaymentStatus()` înainte de livrare, scrieți în log ca erori refuzurile câmpurilor necunoscute, verificați un token aleatoriu pe URL-urile de revenire, păstrați detaliile erorilor în log. Exemplul de callback setează statusul HTTP al fiecărui răspuns (400, 503, 500, 200) și păstrează cheia în `examples/var/mia_pos_public_key.json`, pe care Git o ignoră. Păstrați propriul cache al cheii în afara rădăcinii web și nu publicați `examples/`.
