### MIA POS PHP SDK

MIA POS, предоставляемая Finergy Tech, позволяет безопасно обрабатывать платежи с использованием QR-кодов и прямых запросов на оплату.

Этот SDK позволяет продавцам интегрировать систему электронной коммерции MIA POS. Он упрощает процесс регистрации платежей, получения их статусов и проверки подписей для обработки callback-запросов. SDK разработан так, чтобы быть лёгким в использовании и совместимым с PHP-приложениями.

---

## Требования

- Версия PHP: **>= 5.6**
- Расширения PHP:
    - `curl`
    - `json`
    - `openssl`

Убедитесь, что эти расширения включены в конфигурации PHP (`php.ini`).

---

## Установка

### С использованием Composer

1. Выполните следующую команду, чтобы добавить SDK в ваш проект:
   ```bash
   composer require miapos/mia-pos-sdk
   ```

2. Подключите autoloader Composer в вашем проекте:
   ```php
   require_once __DIR__ . '/vendor/autoload.php';
   ```

### Ручная установка

1. Скачайте или клонируйте этот репозиторий.
2. Добавьте папку `src` в директорию вашего проекта.
3. Подключите файлы SDK вручную:
   ```php
   require_once __DIR__ . '/путь-к-sdk/src/MiaPosSdk.php';
   require_once __DIR__ . '/путь-к-sdk/src/Exceptions/ValidationException.php';
   require_once __DIR__ . '/путь-к-sdk/src/Exceptions/ClientApiException.php';
   ```

---

## Начало работы

### Получение API-ключей

Чтобы использовать систему MIA POS, необходимо получить следующие данные у банка:

- `baseUrl` (Адрес API)
- `merchantId` (Идентификатор продавца)
- `secretKey` (Ключ для аутентификации)

Все интеграции должны быть сначала протестированы в **тестовой среде**, предоставленной банком.

---

## Процесс использования

### 1. Регистрация платежа

Когда клиент выбирает способ оплаты через MIA POS на вашем сайте, необходимо зарегистрировать платёж в системе MIA POS.

- **Входные данные**: Информация о платеже (например, сумма, валюта, orderId).
- **Выходные данные**: `paymentId` и URL `checkoutPage` для перенаправления клиента на страницу подтверждения оплаты.

В примерах ниже заказ — массив с ключами `orderId`, `paymentId`, `returnToken`, `amount` и `currency`. Используйте своё хранилище.

Пример:

```php
require_once __DIR__ . '/src/MiaPosSdk.php';

use Finergy\MiaPosSdk\MiaPosSdk;

$baseUrl = 'https://ecomm-test.miapos.md/';
$merchantId = 'ваш_merchant_id';
$secretKey = 'ваш_secret_key';

$sdk = MiaPosSdk::getInstance($baseUrl, $merchantId, $secretKey);

// Случайный токен для URL возврата: его получит обратно только клиент, начавший оплату
// (random_bytes требует PHP 7; на PHP 5.6 используйте bin2hex(openssl_random_pseudo_bytes(16)))
$returnToken = bin2hex(random_bytes(16));

$paymentData = [
    'terminalId' => 'TE0001',
    'orderId' => 'order12345',
    'amount' => 150.75,
    'currency' => 'MDL',
    'language' => 'ru',
    'payDescription' => 'Оплата заказа #12345',
    'callbackUrl' => 'https://ваш_callback_url',
    'successUrl' => 'https://ваш_success_url?orderId=order12345&token=' . $returnToken,
    'failUrl' => 'https://ваш_fail_url?orderId=order12345&token=' . $returnToken,
    'directRedirect' => false, // Опционально. Только QR. Если true, мобильные пользователи автоматически перенаправляются в банковское приложение.
];

$response = $sdk->createPayment($paymentData);

$paymentId = $response['paymentId'];
$checkoutPage = $response['checkoutPage'];

// Сохраните $paymentId и $returnToken вместе с заказом и перенаправьте клиента на $checkoutPage
header("Location: $checkoutPage");
```

> **`directRedirect`** *(опционально, boolean, по умолчанию: `false`, только QR)*: Если установлено `true`, страница оплаты автоматически перенаправит мобильных пользователей в банковское приложение, без необходимости нажимать кнопку вручную. Страница продолжает отслеживать статус платежа в фоне и перенаправляет на `successUrl`/`failUrl` по завершении.

---

### 2. Обработка ошибки оплаты (failUrl)

Если платёж не удался, клиент будет перенаправлен на `failUrl`, указанный при регистрации платежа. Параметры запроса будут содержать те же данные, что передавались при регистрации, например, `orderId`.

Этот URL может открыть кто угодно, поэтому не доверяйте его параметрам: проверьте токен, который вы добавили в URL, затем запросите у API статус платежа, сохранённого для заказа. Меняйте заказ, только пока он ждёт оплаты, и только по ответу API. Если API недоступен или статус неизвестен, оставьте заказ как есть.

Пример:

```php
require_once __DIR__ . '/src/MiaPosSdk.php';

use Finergy\MiaPosSdk\MiaPosSdk;
use Finergy\MiaPosSdk\Exceptions\ClientApiException;

$baseUrl = 'https://ecomm-test.miapos.md/';
$merchantId = 'ваш_merchant_id';
$secretKey = 'ваш_secret_key';

$sdk = MiaPosSdk::getInstance($baseUrl, $merchantId, $secretKey);

// Найдите заказ с сохранёнными для него paymentId и токеном
$order = getOrderFromDatabase(isset($_GET['orderId']) && is_string($_GET['orderId']) ? $_GET['orderId'] : '');
$token = isset($_GET['token']) && is_string($_GET['token']) ? $_GET['token'] : '';

if (!$order || $token === '' || !hash_equals((string)$order['returnToken'], $token)) {
    exit('Неверный запрос');
}

try {
    $payment = $sdk->getPaymentStatus($order['paymentId']);
} catch (ClientApiException $e) {
    exit('Платёж пока не удалось проверить. Обновите страницу позже.');
}

$status = isset($payment['status']) ? $payment['status'] : '';
if (in_array($status, ['FAILED', 'DECLINED', 'EXPIRED'], true)) {
    echo "Оплата не удалась. Попробуйте ещё раз.";
    // Если заказ ещё ждёт оплаты, отметьте его неоплаченным
} else {
    echo "Платёж обрабатывается.";
    // Успешный платёж подтверждается как на successUrl (раздел 3)
}
```

---

### 3. Обработка успешной оплаты (successUrl)

Если платёж успешно завершён, клиент будет перенаправлен на `successUrl`. Параметры запроса будут содержать те же данные, что передавались при регистрации, например, `orderId`.

Проверьте токен и получите статус платежа, как в разделе 2. Отмечайте заказ оплаченным, только когда ответ API совпадает с заказом, как проверяет `isPaymentConfirmed()` ниже; callback (раздел 4) использует ту же проверку. `paymentId` и код валюты сравнивайте без учёта регистра.

Пример:

```php
// Токен проверен и $payment = $sdk->getPaymentStatus($order['paymentId']) получен, как в разделе 2
$terminalId = 'ваш_terminal_id';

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
    echo "Оплата прошла успешно! Номер заказа: " . htmlspecialchars($order['orderId']);
    // Отметьте заказ оплаченным, если он ещё ждёт оплаты (сначала заблокируйте строку заказа, см. раздел 4)
} else {
    echo "Платёж не удалось подтвердить. Обратитесь в поддержку.";
}
```

---

### 4. Обработка callback-запросов (callbackUrl)

После завершения платежа система MIA POS отправит подписанный callback на `callbackUrl`. Используйте SDK для проверки подписи и обработки данных из callback.

Один ключ подписывает callback всех мерчантов банка, поэтому верная подпись не доказывает, что платёж ваш. Перед отгрузкой заказа:

1. Сначала проверьте, что `terminalId` из callback — ваш терминал, а `paymentId` совпадает с сохранённым для заказа. На любой отказ отвечайте одним и тем же HTTP 400, а причину пишите только в лог, чтобы отправитель не узнал, какие терминалы и заказы ваши. Тогда поддельный callback не стоит вам ни одного запроса к API.
2. `formSignStringByResult()` принимает только поля, которые подписывает MIA POS (`amount`, `currency`, `orderId`, `paymentDate`, `paymentId`, `paymentType`, `status`, `swiftMessageId`, `swiftPayerBank`, `terminalId`). Он бросает `ValidationException` на любое другое поле, на значение с `;` и когда `terminalId`, `orderId`, `paymentId`, `status`, `amount` или `currency` отсутствует или пусто. Верните тот же HTTP 400 и запишите этот отказ в лог как ошибку: если MIA POS начнёт присылать новое поле, каждый callback будет отклоняться здесь, пока вы не обновите SDK. Не используйте `;` в `orderId`.
3. Проверяйте подпись публичным ключом MIA POS из вашего кэша: `getPublicKey()` получает ключ, `verifySignatureWithKey()` проверяет им подпись. Ключ не секретный, но храните его там, куда может писать только ваше приложение: подложенный туда ключ пропустит поддельные callback. Держите кэш вне корня сайта. Получайте его заново, когда ему исполнился день или когда подпись не совпала с ключом, полученным не меньше 5 минут назад (MIA POS мог его сменить), и никогда чаще: иначе поддельные callback заставят вас обращаться к API на каждый запрос. Если получить ключ не удалось, не пытайтесь снова в течение минуты и отвечайте всё это время HTTP 503. `verifySignature()` получает ключ при каждом вызове.
4. Подтвердите платёж через `getPaymentStatus()`: статус `SUCCESS`, тот же `paymentId`, `terminalId`, `orderId`, та же сумма и валюта, что в заказе. Если API не отвечает или ещё не показывает платёж завершённым (`CREATED`, `PENDING`), верните HTTP 503, и MIA POS пришлёт callback повторно.
5. Отмечайте заказ оплаченным, только пока он ждёт оплаты, и под блокировкой заказа: callback и возврат клиента могут прийти одновременно.
6. Если API показывает успешный платёж, который нельзя применить, потому что заказ уже закрыт (например, отменён или оплачен другим платежом: возможна двойная оплата) или платёж не совпадает с заказом, не меняйте заказ. Добавьте заметку, которую видят только ваши сотрудники, «платёж получен, но не применён - проверьте вручную», запишите ошибку в лог и верните HTTP 200.

Пример (полный код, с `verifyWithCachedKey()`, — в `examples/process_callback.php` этого репозитория; файлы в `examples/` показывают, как вызывать SDK, не входят в dist-пакет Composer и не предназначены для размещения на веб-сервере):

```php
require_once __DIR__ . '/src/MiaPosSdk.php';

use Finergy\MiaPosSdk\MiaPosSdk;
use Finergy\MiaPosSdk\Exceptions\ValidationException;
use Finergy\MiaPosSdk\Exceptions\ClientApiException;

$baseUrl = 'https://ecomm-test.miapos.md/';
$merchantId = 'ваш_merchant_id';
$secretKey = 'ваш_secret_key';
$terminalId = 'ваш_terminal_id';
$keyCacheFile = '/path/outside/the/web/root/mia_pos_public_key.json'; // писать туда может только ваше приложение

$sdk = MiaPosSdk::getInstance($baseUrl, $merchantId, $secretKey);

// Один и тот же ответ на любой отказ; причина — только в лог
function refuseCallback($reason, $level = 'warning')
{
    error_log("MIA POS callback refused [$level]: $reason");
    http_response_code(400);
    exit('Invalid callback');
}

// Прочитайте тело callback
$callbackData = json_decode(file_get_contents('php://input'), true);

if (!is_array($callbackData) || !isset($callbackData['result'], $callbackData['signature'])
    || !is_array($callbackData['result']) || !is_string($callbackData['signature'])) {
    refuseCallback('invalid body');
}

$result = $callbackData['result'];

// 1. Ваш терминал и сохранённый для заказа paymentId
$order = isset($result['orderId']) && is_scalar($result['orderId'])
    ? getOrderFromDatabase((string)$result['orderId']) : null;

if (!$order || !isset($result['terminalId'], $result['paymentId'])
    || $result['terminalId'] !== $terminalId || !is_string($result['paymentId'])
    || strtolower($result['paymentId']) !== strtolower($order['paymentId'])) {
    refuseCallback('not the payment of this order on this terminal');
}

// 2. Только поля, которые подписывает MIA POS; заодно проверяет, что terminalId, orderId, paymentId,
// status, amount и currency на месте
try {
    $signString = $sdk->formSignStringByResult($result);
} catch (ValidationException $e) {
    refuseCallback('result not accepted, update the SDK if MIA POS added a field: ' . $e->getMessage(), 'error');
}

// 3. Подпись, проверенная публичным ключом из кэша
try {
    $isValidSignature = verifyWithCachedKey($sdk, $signString, $callbackData['signature'], $keyCacheFile);
} catch (ClientApiException $e) {
    http_response_code(503); // публичный ключ недоступен, MIA POS повторит callback
    exit('Retry later');
} catch (ValidationException $e) {
    http_response_code(503); // ключ из API нельзя использовать, MIA POS повторит callback
    exit('Retry later');
}

if (!$isValidSignature) {
    refuseCallback('invalid signature');
}

// 4. API
if ($result['status'] === 'SUCCESS') {
    try {
        $payment = $sdk->getPaymentStatus($order['paymentId']);
    } catch (ClientApiException $e) {
        http_response_code(503); // MIA POS повторит callback
        exit('Retry later');
    }

    $status = isset($payment['status']) ? $payment['status'] : '';
    if (!in_array($status, ['SUCCESS', 'FAILED', 'DECLINED', 'EXPIRED'], true)) {
        http_response_code(503); // платёж ещё не завершён, MIA POS повторит callback
        exit('Retry later');
    }

    if (isPaymentConfirmed($payment, $order, $terminalId)) { // см. раздел 3
        // Заблокируйте строку заказа (SELECT ... FOR UPDATE). Если заказ ещё ждёт оплаты, отметьте его оплаченным.
        // Если он уже закрыт (например, отменён или оплачен другим платежом), оставьте его как есть, добавьте
        // заметку только для сотрудников «платёж получен, но не применён - проверьте вручную» и запишите ошибку в лог.
    } elseif ($status === 'SUCCESS') {
        // Оплачено, но не так, как ждёт заказ (сумма, валюта, терминал): оставьте заказ как есть,
        // добавьте ту же заметку только для сотрудников и запишите ошибку в лог.
    }
    // Любой другой финальный статус оставляет заказ без изменений: повтор получит тот же ответ
}
echo 'OK';
```

---

### Заметки

1. Всегда тестируйте вашу интеграцию в **тестовой среде** перед переходом в продакшн.
2. Убедитесь, что данные API (`merchantId`, `secretKey`) хранятся в безопасности и не отображаются в клиентском коде.
3. `MiaPosSdk::SIGNED_RESULT_FIELDS` содержит ровно те поля, которые MIA POS подписывает в `result` callback. Когда MIA POS добавляет туда поле, список в SDK обновляется в том же выпуске; более старый SDK отклоняет такие callback с `ValidationException`. Пишите эти отказы в лог как ошибки, чтобы заметить, когда пора обновить SDK.
4. Запросы к API прерываются через 5 секунд на подключение и 10 секунд в целом. В этом случае обработчик callback возвращает HTTP 503, и MIA POS присылает callback повторно.
5. `ValidationException` называет не больше 10 имён полей из callback, каждое обрезано до 32 символов, а любой символ, кроме букв, цифр, `_` и `-`, заменён на `?`.

---

## История версий

### 1.1.0

Это выпуск с исправлениями безопасности. У него номер 1.1.0, а не 2.0.0, чтобы его получили проекты, которые требуют `^1.0`; прочитайте изменения поведения ниже до обновления.

- **Изменение поведения — проверьте перед обновлением:** `formSignStringByResult()` принимает только объект `result` из callback. Он бросает `ValidationException` на поле, которое MIA POS не подписывает, на значение с `;`, на значение, которое не строка и не число, на нечисловой `amount` и когда `terminalId`, `orderId`, `paymentId`, `status`, `amount` или `currency` отсутствует или пусто. Если ваш код передаёт что-то другое, например всё тело callback, передавайте только `result`.
- **Набор подписанных полей фиксирован:** `MiaPosSdk::SIGNED_RESULT_FIELDS` перечисляет поля, которые MIA POS подписывает сегодня. Если MIA POS добавит подписанное поле, callback с ним будут отклоняться, пока вы не установите выпуск SDK, который его добавляет; модули MIA POS для CS-Cart и OpenCart несут свою копию списка и выпускаются вместе с SDK.
- `verifySignatureWithKey()` декодирует подпись в строгом режиме base64 и возвращает `false` для подписи, которая не является корректным base64, вместо того чтобы декодировать то, что получится.
- Composer требует расширение `openssl`, которым пользуется проверка подписи.
- `examples/` больше не входит в dist-пакет Composer (`.gitattributes` исключает его вместе с `tests/`); примеры смотрите в репозитории.
- Новые методы `getPublicKey()` и `verifySignatureWithKey()`: проверяйте callback публичным ключом из вашего кэша, а не получайте его на каждый callback, как делает `verifySignature()`.
- `verifySignature()` бросает `ValidationException`, когда подпись не непустая строка.
- Сообщения `ValidationException` называют не больше 10 имён полей из callback, обрезанных и с заменёнными неожиданными символами.
- **Изменение поведения:** у запросов к API есть таймаут: 5 секунд на подключение, 10 секунд в целом. Раньше запрос ждал подключения до 60 секунд, а общего ограничения не было.
- `getPaymentStatus()` кодирует id платежа в URL.
- README и примеры: проверяйте `terminalId` и `paymentId` до подписи и отвечайте на любой отказ одним и тем же HTTP 400, проверяйте подпись публичным ключом из кэша и ждите минуту после неудачной попытки получить ключ, подтверждайте callback через `getPaymentStatus()` перед отгрузкой, пишите в лог как ошибки отказы из-за неизвестных полей, проверяйте случайный токен на URL возврата, держите детали ошибок в логе. Пример callback задаёт HTTP-статус каждого ответа (400, 503, 500, 200) и хранит ключ в `examples/var/mia_pos_public_key.json`, который Git игнорирует. Держите свой кэш ключа вне корня сайта и не размещайте `examples/` на сервере.
