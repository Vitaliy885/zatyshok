<?php
// Приймає замовлення з форми лендінгу (JSON POST), зберігає, надсилає листи та SMS покупцю.

require __DIR__ . '/lib.php';
require __DIR__ . '/mail_templates.php';

header('Content-Type: application/json; charset=utf-8');

function respond(int $code, array $data): never
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(405, ['ok' => false, 'error' => 'Method not allowed']);
}

$cfg = config();
$in = json_decode(file_get_contents('php://input'), true) ?: [];

$spam = $cfg['antispam'];

// Пастки для ботів — їм відповідаємо фальшивим «успіхом», щоб не підказувати, що їх розпізнали:
// приховане поле, яке людина не бачить і не заповнює, та надто швидке (або без JS) відправлення форми
$elapsed = $in['elapsed'] ?? null;
if (!empty($in['website']) || !is_numeric($elapsed) || $elapsed < $spam['min_fill_seconds']) {
    error_log('Order rejected as bot from ' . ($_SERVER['REMOTE_ADDR'] ?? '?'));
    respond(200, ['ok' => true, 'order_id' => '0']);
}

$name     = trim(mb_substr((string) ($in['name'] ?? ''), 0, 100));
$phone    = trim(mb_substr((string) ($in['phone'] ?? ''), 0, 30));
$email    = trim(mb_substr((string) ($in['email'] ?? ''), 0, 150));
$bundleId = (int) ($in['bundle'] ?? -1);
$delivery = (string) ($in['delivery'] ?? '');
$city     = trim(mb_substr((string) ($in['city'] ?? ''), 0, 150));
$point    = trim(mb_substr((string) ($in['point'] ?? ''), 0, 250));
$noCall   = !empty($in['no_call']);
$refRe    = '/^[0-9a-f-]{36}$/i';
$npRefs   = [
    'city'      => preg_match($refRe, (string) ($in['np_city_ref'] ?? '')) ? $in['np_city_ref'] : '',
    'warehouse' => preg_match($refRe, (string) ($in['np_warehouse_ref'] ?? '')) ? $in['np_warehouse_ref'] : '',
];

$product = find_product((string) ($in['product'] ?? ''));
if (!$product || empty($product['active'])) {
    respond(422, ['ok' => false, 'error' => 'Цей товар зараз недоступний. Оновіть сторінку.']);
}

$errors = [];
if (mb_strlen($name) < 2) {
    $errors[] = "Вкажіть ім'я";
}
if (strlen(preg_replace('/\D/', '', $phone)) < 10) {
    $errors[] = 'Вкажіть коректний номер телефону';
}
if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    $errors[] = 'Email вказано некоректно';
}
if (!isset($product['bundles'][$bundleId])) {
    $errors[] = 'Оберіть комплект';
}
if (!isset($cfg['delivery_options'][$delivery])) {
    $errors[] = 'Оберіть спосіб доставки';
} elseif ($delivery === 'up' && !preg_match('/^\d{5}$/', $point)) {
    $errors[] = 'Індекс Укрпошти — це 5 цифр';
}
if (mb_strlen($city) < 2 || $point === '') {
    $errors[] = 'Вкажіть місто та відділення доставки';
}
if ($errors) {
    respond(422, ['ok' => false, 'error' => implode('. ', $errors)]);
}

$bundle = $product['bundles'][$bundleId];

// Позиції: основний комплект + обрані додаткові товари (лише ті, що справді пропонуються для цього товару).
// Ціну й собівартість беремо з наших даних, а не з браузера.
$items = [[
    'product'      => $product['slug'],
    'product_name' => $product['name'],
    'bundle'       => $bundle['title'],
    'price'        => (int) $bundle['price'],
    // собівартість на момент замовлення — щоб зміна ціни закупки потім не переписувала минулий прибуток
    'cost'         => isset($bundle['cost']) && $bundle['cost'] !== '' ? (int) $bundle['cost'] : null,
    'addon'        => false,
]];
$freeShipping = !empty($bundle['free_shipping']);
$offers = product_addons($product);

// Інші товари, додані зі сторінок інших товарів (спільне замовлення): [{product: slug, bundle: індекс}]
$extraSlugs = [$product['slug']];
foreach (array_slice((array) ($in['extra'] ?? []), 0, 10) as $line) {
    $ep = is_array($line) ? find_product((string) ($line['product'] ?? '')) : null;
    $eb = $ep['bundles'][(int) ($line['bundle'] ?? -1)] ?? null;
    if (!$ep || empty($ep['active']) || !$eb || in_array($ep['slug'], $extraSlugs, true)) {
        continue; // товар прибрали з сайту, неіснуючий комплект або повтор
    }
    $extraSlugs[] = $ep['slug'];
    $items[] = ['product' => $ep['slug'], 'product_name' => $ep['name'], 'bundle' => $eb['title'], 'price' => (int) $eb['price'],
                'cost' => isset($eb['cost']) && $eb['cost'] !== '' ? (int) $eb['cost'] : null, 'addon' => false];
    $freeShipping = $freeShipping || !empty($eb['free_shipping']); // посилка одна: безкоштовна доставка хоч одного комплекту діє на все
    $offers += product_addons($ep); // додаткові товари — від усіх товарів замовлення
}

foreach (array_unique(array_filter((array) ($in['addons'] ?? []), 'is_string')) as $addonId) {
    if (isset($offers[$addonId])) {
        $a = $offers[$addonId];
        $items[] = ['product' => $a['slug'], 'product_name' => $a['name'], 'bundle' => $a['bundle'],
                    'price' => $a['price'], 'cost' => $a['cost'], 'addon' => true];
    }
}
$total = array_sum(array_column($items, 'price'));
$costs = array_column($items, 'cost');
$totalCost = in_array(null, $costs, true) ? null : array_sum($costs);
$deliveryName = ['np' => 'Нова Пошта', 'up' => 'Укрпошта'][$delivery] ?? $cfg['delivery_options'][$delivery];
$address = $delivery === 'up' ? "{$city}, індекс {$point}" : "{$city}, {$point}";

$ip = $_SERVER['REMOTE_ADDR'] ?? '';
$phoneKey = ua_phone($phone) ?? preg_replace('/\D/', '', $phone);

try {
    $order = with_orders(function (array $orders) use ($name, $phone, $email, $bundle, $items, $total, $totalCost, $freeShipping, $delivery, $deliveryName, $city, $point, $npRefs, $noCall, $product, $ip, $phoneKey, $spam) {
        // Ліміти рахуємо по вже збережених замовленнях (під тим самим блокуванням файлу)
        $hourAgo = date('Y-m-d H:i:s', time() - 3600);
        $dayAgo  = date('Y-m-d H:i:s', time() - 86400);
        $today   = date('Y-m-d');
        $byIp = $byPhone = $smsToday = 0;
        foreach ($orders as $o) {
            $samePhone = (ua_phone($o['phone']) ?? preg_replace('/\D/', '', $o['phone'])) === $phoneKey;
            $byIp     += $ip !== '' && ($o['ip'] ?? '') === $ip && $o['created_at'] >= $hourAgo;
            $byPhone  += $samePhone && $o['created_at'] >= $dayAgo;
            $smsToday += in_array($o['sms'] ?? '', ['pending', 'sent'], true) && str_starts_with($o['created_at'], $today);
        }
        if ($byIp >= $spam['orders_per_ip_hour'] || $byPhone >= $spam['orders_per_phone_day']) {
            return 'limit'; // не масив — нічого не записується
        }

        $last = $orders ? max(array_column($orders, 'id')) : 1000;
        $orders[] = [
            'id'         => $last + 1,
            'created_at' => date('Y-m-d H:i:s'),
            'product'    => $product['slug'],
            'product_name' => $product['name'],
            'name'       => $name,
            'phone'      => $phone,
            'email'      => $email,
            'bundle'     => $bundle['title'],
            'price'      => $total,     // повна сума до сплати (основний комплект + додаткові товари)
            'cost'       => $totalCost, // сумарна собівартість; null, якщо хоч в однієї позиції вона не вказана
            'items'      => $items,     // позиції окремо — для аналітики по товарах
            'free_shipping' => $freeShipping, // доставку оплачує магазин
            'delivery'   => $deliveryName,
            'delivery_type' => $delivery,
            'city'       => $city,
            'point'      => $point,
            'np_refs'    => $delivery === 'np' ? $npRefs : null,
            'no_call'    => $noCall,
            'status'     => 'new',
            'note'       => '',
            'ip'         => $ip,
            // SMS — лише перше замовлення з цього номера за добу і в межах денного ліміту.
            // pending → sent | failed (після відправки); skipped_repeat | skipped_limit — не надсилалось
            'sms'        => match (true) {
                $byPhone > 0                        => 'skipped_repeat',
                $smsToday >= $spam['sms_per_day']   => 'skipped_limit',
                default                             => 'pending',
            },
        ];
        return $orders;
    });
    if ($order === 'limit') {
        error_log("Order rate-limited: ip {$ip}, phone {$phoneKey}");
        respond(429, ['ok' => false, 'error' => 'Забагато замовлень за короткий час. Якщо це помилка — зателефонуйте нам.']);
    }
    $order = end($order);
} catch (Throwable $e) {
    error_log('Order save failed: ' . $e->getMessage());
    respond(500, ['ok' => false, 'error' => 'Не вдалося зберегти замовлення. Спробуйте ще раз або зателефонуйте нам.']);
}

$num = '#' . $order['id'];

// Відповідаємо покупцю одразу, а листи й SMS надсилаємо вже після — форма не чекає на SMTP і TurboSMS
http_response_code(200);
echo json_encode([
    'ok'       => true,
    'order_id' => $num,
    'free_shipping' => $order['free_shipping'],
    'bundle'   => $order['bundle'] . implode('', array_map(fn($i) => ' + ' . $i['product_name'], array_slice($items, 1))),
    'price'    => $order['price'],
], JSON_UNESCAPED_UNICODE);
ignore_user_abort(true);
if (function_exists('fastcgi_finish_request')) {
    fastcgi_finish_request();
}

// SMS покупцю
if ($order['sms'] === 'pending') {
    send_order_sms($order); // результат записується в замовлення — його видно в адмінці
}

// Позиції для текстових листів
$itemsText = implode('', array_map(fn($i) => ' • ' . ($i['addon'] ? '+ ' : '') . "{$i['product_name']} — {$i['bundle']} — {$i['price']} грн\n", $items));

// Лист власнику
send_mail(
    $cfg['owner_email'],
    "Нове замовлення {$num} — {$order['price']} грн" . ($order['no_call'] ? ' — НЕ ДЗВОНИТИ' : ''),
    "Нове замовлення {$num}\n\n"
    . ($order['no_call'] ? "🔕 Покупець просить НЕ телефонувати для підтвердження — відправляти одразу.\n\n" : '')
    . "Товари:\n{$itemsText}"
    . "Сума: {$order['price']} грн (оплата при отриманні)\n"
    . ($order['free_shipping'] ? "🎁 БЕЗКОШТОВНА ДОСТАВКА — у ТТН платник доставки: відправник\n\n" : "Доставку оплачує покупець\n\n")
    . "Ім'я: {$order['name']}\n"
    . "Телефон: {$order['phone']}\n"
    . 'Email: ' . ($order['email'] ?: '—') . "\n"
    . "Доставка: {$order['delivery']}\n"
    . "Адреса: {$address}\n"
    . "Час: {$order['created_at']}\n",
    $order['email'] ?: null
);

// Лист покупцю (якщо вказав email)
if ($order['email'] !== '') {
    send_mail(
        $order['email'],
        "Ваше замовлення {$num} прийнято — {$cfg['shop_name']}",
        "Вітаємо, {$order['name']}!\n\n"
        . "Дякуємо за замовлення {$num}. "
        . ($order['no_call']
            ? "Ми не телефонуватимемо — відправимо замовлення найближчим часом, а номер ТТН надішлемо в SMS / Viber.\n\n"
            : "Менеджер зателефонує вам найближчим часом, щоб підтвердити деталі доставки.\n\n")
        . "Ваше замовлення:\n{$itemsText}"
        . "До сплати при отриманні: {$order['price']} грн "
        . $cfg[$order['free_shipping'] ? 'delivery_free_text' : 'delivery_paid_text'] . "\n"
        . "Доставка: {$order['delivery']} — {$address}\n"
        . "Телефон для зв'язку: {$order['phone']}\n\n"
        . "З повагою,\n{$cfg['shop_name']}\n",
        $cfg['owner_email'],
        order_email_html($order) // гарна HTML-версія у стилі сайту; текст вище — для клієнтів без HTML
    );
}
