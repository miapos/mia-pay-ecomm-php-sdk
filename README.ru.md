### MIA POS PHP SDK

MIA POS, предоставляемая Finergy Tech, позволяет безопасно обрабатывать платежи с использованием QR-кодов и прямых запросов на оплату.

Этот SDK позволяет продавцам интегрировать систему электронной коммерции MIA POS. Он упрощает процесс регистрации платежей, получения их статусов и проверки подписей для обработки callback-запросов. SDK разработан так, чтобы быть лёгким в использовании и совместимым с PHP-приложениями.

---

## Требования

- Версия PHP: **>= 5.6**
- Расширения PHP:
    - `curl`
    - `json`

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
    'callbackUrl' => 'http://ваш_callback_url',
    'successUrl' => 'http://ваш_success_url?orderId=order12345&token=' . $returnToken,
    'failUrl' => 'http://ваш_fail_url?orderId=order12345&token=' . $returnToken,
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
$order = getOrderFromDatabase(isset($_GET['orderId']) ? (string)$_GET['orderId'] : '');
$token = isset($_GET['token']) && is_string($_GET['token']) ? $_GET['token'] : '';

if (!$order || $token === '' || !hash_equals($order['returnToken'], $token)) {
    exit('Invalid request');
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

Проверьте токен и получите статус платежа, как в разделе 2. Отмечайте заказ оплаченным, только когда ответ API совпадает с заказом, как проверяет `isPaymentConfirmed()` ниже; callback (раздел 4) использует ту же проверку.

Пример:

```php
// Токен проверен и $payment = $sdk->getPaymentStatus($order['paymentId']) получен, как в разделе 2
$terminalId = 'ваш_terminal_id';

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
    echo "Оплата прошла успешно! Номер заказа: " . $payment['orderId'];
    // Отметьте заказ оплаченным, если он ещё ждёт оплаты (сначала заблокируйте строку заказа, см. раздел 4)
} else {
    echo "Платёж не удалось подтвердить. Обратитесь в поддержку.";
}
```

---

### 4. Обработка callback-запросов (callbackUrl)

После завершения платежа система MIA POS отправит подписанный callback на `callbackUrl`. Используйте SDK для проверки подписи и обработки данных из callback.

Один ключ подписывает callback всех мерчантов банка, поэтому верная подпись не доказывает, что платёж ваш. Перед отгрузкой заказа:

1. `formSignStringByResult()` принимает только поля, которые подписывает MIA POS (`amount`, `currency`, `orderId`, `paymentDate`, `paymentId`, `paymentType`, `status`, `swiftMessageId`, `swiftPayerBank`, `terminalId`), и бросает `ValidationException` на любое другое поле или значение с `;`. Не используйте `;` в `orderId`.
2. `paymentId` из callback должен совпадать с сохранённым для заказа, а `terminalId` — с вашим терминалом.
3. Подтвердите платёж через `getPaymentStatus()`: статус `SUCCESS`, тот же `paymentId`, `terminalId`, `orderId`, та же сумма и валюта, что в заказе. Если API не отвечает или ещё не показывает платёж завершённым (`CREATED`, `PENDING`), верните HTTP 503, и MIA POS пришлёт callback повторно.
4. Отмечайте заказ оплаченным, только пока он ждёт оплаты, и под блокировкой заказа: callback и возврат клиента могут прийти одновременно.

Пример:

```php
require_once __DIR__ . '/src/MiaPosSdk.php';

use Finergy\MiaPosSdk\MiaPosSdk;
use Finergy\MiaPosSdk\Exceptions\ValidationException;
use Finergy\MiaPosSdk\Exceptions\ClientApiException;

$baseUrl = 'https://ecomm-test.miapos.md/';
$merchantId = 'ваш_merchant_id';
$secretKey = 'ваш_secret_key';
$terminalId = 'ваш_terminal_id';

$sdk = MiaPosSdk::getInstance($baseUrl, $merchantId, $secretKey);

// Получите данные из callback (замените на реальный ввод)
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

// Найдите заказ и сохранённый для него paymentId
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
        http_response_code(503); // MIA POS повторит callback
        exit('Retry later');
    }

    $status = isset($payment['status']) ? $payment['status'] : '';
    if (!in_array($status, ['SUCCESS', 'FAILED', 'DECLINED', 'EXPIRED'], true)) {
        http_response_code(503); // платёж ещё не завершён, MIA POS повторит callback
        exit('Retry later');
    }

    if (isPaymentConfirmed($payment, $order, $terminalId)) { // см. раздел 3
        // Заблокируйте строку заказа (SELECT ... FOR UPDATE) и отметьте заказ оплаченным, если он ещё ждёт оплаты
    }
    // Иначе оставьте заказ без изменений и запишите в лог: повтор получит тот же ответ
}
echo 'OK';
```

---

### Заметки

1. Всегда тестируйте вашу интеграцию в **тестовой среде** перед переходом в продакшн.
2. Убедитесь, что данные API (`merchantId`, `secretKey`) хранятся в безопасности и не отображаются в клиентском коде.