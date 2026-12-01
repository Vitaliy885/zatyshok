<?php
// Адмінка → Замовлення: перегляд, статуси, нотатки, ТТН і відстеження посилок Нової Пошти, SMS, експорт у CSV.

require __DIR__ . '/admin_boot.php';
require __DIR__ . '/mail_templates.php';

const TRACK_FILE = __DIR__ . '/data/np_last_track.txt';
const TRACK_EVERY = 30 * 60; // автоматично оновлювати статуси НП не частіше ніж раз на 30 хв

$filter = (string) ($_GET['status'] ?? '');
$productFilter = (string) ($_GET['product'] ?? '');
$npFilter = (string) ($_GET['np'] ?? '');
$query = fn(array $extra = []) => http_build_query(array_filter(['status' => $filter, 'product' => $productFilter, 'np' => $npFilter] + $extra, 'strlen'));

/** Чи відстежувати це замовлення: є ТТН НП, замовлення не закрите і посилку ще не отримано. */
function needs_tracking(array $o): bool
{
    return !empty($o['ttn']) && ($o['delivery_type'] ?? 'np') === 'np' && is_np_ttn($o['ttn'])
        && !in_array($o['status'], ['done', 'cancelled'], true)
        && np_status_group($o['np_status']['code'] ?? 0) !== 'done';
}

/**
 * Оновлює статуси НП для замовлень (усіх, що потребують, або лише $onlyId).
 * Отримані посилки автоматично переводить у статус «Виконано». Повертає [оновлено, отримано] або null при збої API.
 */
function refresh_tracking(?int $onlyId = null): ?array
{
    $docs = [];
    foreach (read_orders() as $o) {
        if (($onlyId === null || $o['id'] === $onlyId) && needs_tracking($o)) {
            $docs[] = ['ttn' => $o['ttn'], 'phone' => $o['phone']];
        }
    }
    if ($onlyId === null) {
        @file_put_contents(TRACK_FILE, (string) time());
    }
    if (!$docs) {
        return [0, 0];
    }
    $statuses = np_track($docs);
    if (!$statuses) {
        return null;
    }
    $updated = $delivered = 0;
    with_orders(function (array $orders) use ($statuses, &$updated, &$delivered) {
        foreach ($orders as &$o) {
            if (empty($o['ttn']) || !isset($statuses[$o['ttn']])) {
                continue;
            }
            $o['np_status'] = $statuses[$o['ttn']];
            $updated++;
            if (np_status_group($o['np_status']['code']) === 'done' && $o['status'] === 'shipped') {
                $o['status'] = 'done';
                $delivered++;
            }
        }
        return $orders;
    });
    return [$updated, $delivered];
}

// --- Кнопка «Оновити статуси НП» ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'track') {
    require_csrf();
    $r = refresh_tracking();
    flash($r === null
        ? '⚠️ Не вдалося отримати статуси з Нової Пошти. Спробуйте пізніше.'
        : "Статуси Нової Пошти оновлено: {$r[0]} посилок" . ($r[1] ? ", {$r[1]} отримано — переведено у «Виконано»" : ''));
    header('Location: admin.php?' . $query());
    exit;
}

// --- Перегляд листа, який отримав (або отримав би) покупець ---
if (isset($_GET['email'])) {
    $order = current(array_filter(read_orders(), fn($o) => $o['id'] === (int) $_GET['email']));
    if (!$order) {
        http_response_code(404);
        exit('Замовлення не знайдено');
    }
    echo ($_GET['type'] ?? '') === 'oos' ? out_of_stock_email_html($order) : order_email_html($order);
    exit;
}

// --- Кнопка «Немає в наявності»: лист покупцю, результат записується в замовлення (oos_mail, oos_mail_at) ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'send_oos') {
    require_csrf();
    $id = (int) ($_POST['id'] ?? 0);
    $order = current(array_filter(read_orders(), fn($o) => $o['id'] === $id));
    if ($order && $order['email'] !== '') {
        $ok = send_mail($order['email'], out_of_stock_email_subject($order), out_of_stock_email_text($order),
            $cfg['owner_email'], out_of_stock_email_html($order));
        with_orders(function (array $orders) use ($id, $ok) {
            foreach ($orders as &$o) {
                if ($o['id'] === $id) {
                    $o['oos_mail'] = $ok ? 'sent' : 'failed';
                    $o['oos_mail_at'] = date('Y-m-d H:i:s');
                }
            }
            return $orders;
        });
        flash($ok
            ? "📭 Замовлення #{$id}: лист «Немає в наявності» надіслано на {$order['email']}"
            : "⚠️ Замовлення #{$id}: лист не надіслано — перевірте SMTP у config.php (деталі в error_log)");
    }
    header('Location: admin.php?' . $query() . '#o' . $id);
    exit;
}

// --- Кнопка «Надіслати SMS» (повторно) для одного замовлення ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'resend_sms') {
    require_csrf();
    $id = (int) ($_POST['id'] ?? 0);
    $order = current(array_filter(read_orders(), fn($o) => $o['id'] === $id));
    if ($order) {
        $error = send_order_sms($order);
        flash($error === null
            ? "💬 Замовлення #{$id}: SMS надіслано"
            : "⚠️ Замовлення #{$id}: SMS не надіслано — {$error}");
    }
    header('Location: admin.php?' . $query() . '#o' . $id);
    exit;
}

// --- Зміна статусу / нотатки / ТТН одного замовлення ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['id'])) {
    require_csrf();
    $id = (int) $_POST['id'];
    $ttnAdded = false;
    with_orders(function (array $orders) use ($id, $cfg, &$ttnAdded) {
        foreach ($orders as &$o) {
            if ($o['id'] !== $id) {
                continue;
            }
            if (isset($_POST['status'], $cfg['statuses'][$_POST['status']])) {
                $o['status'] = $_POST['status'];
            }
            if (isset($_POST['note'])) {
                $o['note'] = mb_substr(trim($_POST['note']), 0, 500);
            }
            if (isset($_POST['ttn'])) {
                $ttn = preg_replace('/\s+/', '', strtoupper((string) $_POST['ttn']));
                $isNp = ($o['delivery_type'] ?? 'np') === 'np';
                if ($ttn !== '' && ($isNp ? !is_np_ttn($ttn) : !preg_match('/^[A-Z0-9]{8,20}$/', $ttn))) {
                    flash("⚠️ Замовлення #{$id}: ТТН «{$ttn}» схожа на помилкову" . ($isNp ? ' (у Нової Пошти це 14 цифр)' : ''));
                } elseif ($ttn !== ($o['ttn'] ?? '')) {
                    $o['ttn'] = $ttn;
                    $o['np_status'] = null;
                    // додали ТТН — замовлення відправлено
                    if ($ttn !== '' && in_array($o['status'], ['new', 'confirmed'], true)) {
                        $o['status'] = 'shipped';
                    }
                    $ttnAdded = $ttn !== '' && $isNp;
                }
            }
        }
        return $orders;
    });
    if ($ttnAdded) {
        refresh_tracking($id); // одразу підтягуємо статус нової ТТН
    }
    header('Location: admin.php?' . $query() . '#o' . $id);
    exit;
}

// --- Автооновлення статусів НП при відкритті сторінки (раз на 30 хв) ---
$lastTrack = is_file(TRACK_FILE) ? (int) file_get_contents(TRACK_FILE) : 0;
if ($_SERVER['REQUEST_METHOD'] === 'GET' && !isset($_GET['csv']) && time() - $lastTrack > TRACK_EVERY) {
    refresh_tracking();
    $lastTrack = time();
}

$all = array_reverse(read_orders());

// --- Експорт CSV ---
/** Стан SMS покупцю: [текст, класи бейджа, підказка] або null для старих замовлень без цього поля. */
function sms_label(array $o): ?array
{
    return match ($o['sms'] ?? null) {
        'sent'           => ['SMS надіслано', 'bg-green-100 text-green-800', 'TurboSMS прийняв повідомлення'
                                . (!empty($o['sms_at']) ? ' ' . date('d.m H:i', strtotime($o['sms_at'])) : '')],
        'failed'         => ['SMS не надіслано', 'bg-red-100 text-red-800', $o['sms_error'] ?? ''],
        'pending'        => ['SMS надсилається…', 'bg-stone-100 text-stone-600', 'Результату ще немає — оновіть сторінку'],
        'skipped_repeat' => ['SMS не надсилалось', 'bg-stone-100 text-stone-600', 'Повторне замовлення з цього номера за добу'],
        'skipped_limit'  => ['SMS не надсилалось', 'bg-stone-100 text-stone-600', 'Вичерпано денний ліміт SMS (antispam.sms_per_day)'],
        default          => null,
    };
}

if (isset($_GET['csv'])) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="orders-' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF"); // BOM, щоб Excel коректно показав кирилицю
    fputcsv($out, ['№', 'Дата', 'Товар', "Ім'я", 'Телефон', 'Email', 'Комплект', 'Додатково', 'Сума', 'Доставка', 'Місто', 'Відділення / індекс',
        'ТТН', 'Статус посилки', 'Не дзвонити', 'SMS', 'Статус', 'Нотатка'], ';', '"', '');
    foreach ($all as $o) {
        $sms = sms_label($o);
        fputcsv($out, [$o['id'], $o['created_at'], $o['product_name'] ?? '', $o['name'], $o['phone'], $o['email'], $o['bundle'],
            order_other_items_text($o), $o['price'], $o['delivery'], $o['city'] ?? '', $o['point'] ?? '', $o['ttn'] ?? '', $o['np_status']['text'] ?? '',
            !empty($o['no_call']) ? 'так' : '', $sms ? trim("{$sms[0]} {$sms[2]}") : '',
            $cfg['statuses'][$o['status']] ?? $o['status'], $o['note']], ';', '"', '');
    }
    exit;
}

// Посилання на товар з замовлення: є на сайті — його сторінка; прихований або видалений — картка в адмінці / без посилання
$productsBySlug = array_column(read_products(), null, 'slug');
$productLink = function (string $slug, string $name, string $class = '') use ($productsBySlug): string {
    $p = $productsBySlug[$slug] ?? null;
    if (!$p) {
        return '<span class="' . $class . '" title="Товар видалено">' . h($name) . '</span>';
    }
    [$url, $title] = !empty($p['active'])
        ? [product_url($p), 'Відкрити сторінку товару на сайті']
        : ['admin-products.php?edit=' . urlencode($p['id']), 'Прихований товар — відкрити в адмінці'];
    return '<a href="' . h($url) . '" target="_blank" title="' . $title . '" class="hover:underline ' . $class . '">' . h($name) . '</a>';
};

// --- Фільтри і підрахунки ---
$productNames = [];
foreach ($all as $o) {
    if (!empty($o['product'])) {
        $productNames[$o['product']] ??= $o['product_name'] ?? $o['product'];
    }
}

$npGroup = fn(array $o) => !empty($o['np_status']) ? np_status_group($o['np_status']['code']) : '';
$byProduct = $productFilter !== '' ? array_filter($all, fn($o) => ($o['product'] ?? '') === $productFilter) : $all;
$counts = array_count_values(array_column($byProduct, 'status'));
$active = array_filter($byProduct, fn($o) => !in_array($o['status'], ['done', 'cancelled'], true));
$npCounts = array_count_values(array_filter(array_map($npGroup, $active)));

$orders = $byProduct;
if ($filter !== '') {
    $orders = array_filter($orders, fn($o) => $o['status'] === $filter);
}
if ($npFilter !== '') {
    $orders = array_filter($active, fn($o) => $npGroup($o) === $npFilter);
}

$today = date('Y-m-d');
$todayOrders = array_filter($byProduct, fn($o) => str_starts_with($o['created_at'], $today) && $o['status'] !== 'cancelled');
$todaySum = array_sum(array_column($todayOrders, 'price'));

$badge = [
    'new'       => 'bg-amber-100 text-amber-800',
    'confirmed' => 'bg-blue-100 text-blue-800',
    'shipped'   => 'bg-violet-100 text-violet-800',
    'done'      => 'bg-emerald-100 text-emerald-800',
    'cancelled' => 'bg-stone-200 text-stone-600',
];
$npBadge = [
    'done'      => 'bg-emerald-50 text-emerald-800 border-emerald-200',
    'refused'   => 'bg-red-50 text-red-700 border-red-200',
    'at_branch' => 'bg-amber-50 text-amber-800 border-amber-200',
    'moving'    => 'bg-sky-50 text-sky-800 border-sky-200',
    'other'     => 'bg-stone-50 text-stone-600 border-stone-200',
];
$npTabs = ['at_branch' => '📦 Чекають у відділенні', 'refused' => '⛔ Відмова / повернення', 'moving' => '🚚 В дорозі'];

admin_header('Замовлення', 'admin.php');
?>
    <div class="bg-white rounded-xl p-4 shadow-sm flex flex-wrap items-center justify-between gap-3">
        <div>Сьогодні: <strong><?= count($todayOrders) ?></strong> замовлень на <strong><?= $todaySum ?> грн</strong></div>
        <div class="flex flex-wrap items-center gap-3">
            <?php if (count($productNames) > 1): ?>
            <form method="get">
                <?php if ($filter !== ''): ?><input type="hidden" name="status" value="<?= h($filter) ?>"><?php endif; ?>
                <select name="product" onchange="this.form.submit()" class="border rounded-lg px-2 py-1.5">
                    <option value="">Усі товари</option>
                    <?php foreach ($productNames as $slug => $pname): ?>
                        <option value="<?= h($slug) ?>" <?= $productFilter === $slug ? 'selected' : '' ?>><?= h($pname) ?></option>
                    <?php endforeach; ?>
                </select>
            </form>
            <?php endif; ?>
            <form method="post" action="?<?= h($query()) ?>" class="flex items-center gap-2">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="track">
                <button class="border rounded-lg px-3 py-1.5 hover:bg-stone-50">🔄 Оновити статуси НП</button>
                <span class="text-xs text-stone-400"><?= $lastTrack ? 'оновлено о ' . date('H:i', $lastTrack) : '' ?></span>
            </form>
            <a href="?csv=1" class="underline">Експорт CSV</a>
        </div>
    </div>

    <nav class="flex flex-wrap gap-2">
        <a href="?<?= http_build_query(array_filter(['product' => $productFilter], 'strlen')) ?>" class="px-3 py-1.5 rounded-full <?= $filter === '' && $npFilter === '' ? 'bg-stone-900 text-white' : 'bg-white' ?>">
            Усі (<?= array_sum($counts) ?>)
        </a>
        <?php foreach ($cfg['statuses'] as $key => $label): ?>
            <a href="?<?= http_build_query(array_filter(['status' => $key, 'product' => $productFilter], 'strlen')) ?>" class="px-3 py-1.5 rounded-full <?= $filter === $key ? 'bg-stone-900 text-white' : 'bg-white' ?>">
                <?= h($label) ?> (<?= $counts[$key] ?? 0 ?>)
            </a>
        <?php endforeach; ?>
        <?php foreach ($npTabs as $key => $label): if (empty($npCounts[$key])) continue; ?>
            <a href="?<?= http_build_query(array_filter(['np' => $key, 'product' => $productFilter], 'strlen')) ?>" class="px-3 py-1.5 rounded-full border <?= $npFilter === $key ? 'bg-stone-900 text-white' : $npBadge[$key] ?>">
                <?= $label ?> (<?= $npCounts[$key] ?>)
            </a>
        <?php endforeach; ?>
    </nav>

    <?php if (!$orders): ?>
        <p class="bg-white rounded-xl p-8 text-center text-stone-500">Замовлень поки немає</p>
    <?php endif; ?>

    <div class="space-y-2">
    <?php foreach ($orders as $o):
        $isNp = ($o['delivery_type'] ?? 'np') === 'np';
        $group = $npGroup($o);
        $trackUrl = empty($o['ttn']) ? '' : ($isNp
            ? 'https://novaposhta.ua/tracking/?cargo_number=' . urlencode($o['ttn'])
            : 'https://track.ukrposhta.ua/tracking_UA.html?barcode=' . urlencode($o['ttn']));
    ?>
        <div id="o<?= $o['id'] ?>" class="bg-white rounded-xl shadow-sm p-4 grid gap-3 md:grid-cols-[90px_1fr_1fr_240px] items-start <?= $group === 'refused' ? 'ring-2 ring-red-300' : '' ?>">
            <div>
                <div class="font-bold">#<?= $o['id'] ?></div>
                <div class="text-xs text-stone-500"><?= h(date('d.m H:i', strtotime($o['created_at']))) ?></div>
                <span class="inline-block mt-1 text-xs px-2 py-0.5 rounded-full <?= $badge[$o['status']] ?? '' ?>">
                    <?= h($cfg['statuses'][$o['status']] ?? $o['status']) ?>
                </span>
            </div>
            <div>
                <div class="font-semibold"><?= h($o['name']) ?></div>
                <a href="tel:<?= h(preg_replace('/[^\d+]/', '', $o['phone'])) ?>" class="text-blue-700"><?= h($o['phone']) ?></a>
                <?php if (!empty($o['no_call'])): ?>
                    <div class="mt-1 inline-block text-xs font-semibold px-2 py-0.5 rounded-full bg-orange-100 text-orange-800" title="Покупець просить не телефонувати для підтвердження">🔕 Не дзвонити</div>
                <?php endif; ?>
                <?php if ($sms = sms_label($o)): ?>
                    <div class="mt-1 inline-block text-xs px-2 py-0.5 rounded-full <?= $sms[1] ?>" title="<?= h($sms[2]) ?>">💬 <?= h($sms[0]) ?></div>
                    <?php if (($o['sms'] ?? '') === 'failed' && !empty($o['sms_error'])): ?>
                        <div class="text-xs text-red-700"><?= h($o['sms_error']) ?></div>
                    <?php endif; ?>
                <?php endif; ?>
                <?php $smsSent = ($o['sms'] ?? '') === 'sent'; ?>
                <form method="post" action="?<?= h($query()) ?>"
                      onsubmit="<?= $smsSent ? "if (!confirm('SMS вже надіслано. Надіслати ще раз?')) return false;" : '' ?> this.querySelector('button').disabled = true">
                    <input type="hidden" name="action" value="resend_sms">
                    <input type="hidden" name="id" value="<?= $o['id'] ?>">
                    <?= csrf_field() ?>
                    <button class="mt-1 text-xs text-blue-700 hover:underline disabled:opacity-50">
                        ↻ <?= $smsSent || in_array($o['sms'] ?? '', ['failed', 'pending'], true) ? 'Надіслати SMS повторно' : 'Надіслати SMS' ?>
                    </button>
                </form>
                <?php if ($o['email']): ?><div class="text-xs text-stone-500"><?= h($o['email']) ?></div><?php endif; ?>
                <a href="?email=<?= $o['id'] ?>" target="_blank" class="text-xs text-blue-700 hover:underline" title="<?= $o['email'] ? 'Лист, надісланий покупцю' : 'Покупець не вказав email — так виглядав би лист' ?>">✉️ Лист покупцю<?= $o['email'] ? '' : ' (перегляд)' ?></a>
                <?php $oosSent = ($o['oos_mail'] ?? '') === 'sent'; ?>
                <div class="mt-1 flex flex-wrap items-center gap-x-2 text-xs">
                    <a href="?email=<?= $o['id'] ?>&type=oos" target="_blank" class="text-blue-700 hover:underline" title="Перегляд листа «Товару немає в наявності»">📭 Немає в наявності</a>
                    <?php if ($o['email']): ?>
                        <form method="post" action="?<?= h($query()) ?>" class="inline"
                              onsubmit="if (!confirm('<?= $oosSent ? 'Лист «Немає в наявності» вже надсилали. Надіслати ще раз?' : 'Надіслати покупцю лист «Товару немає в наявності»?' ?>')) return false; this.querySelector('button').disabled = true">
                            <input type="hidden" name="action" value="send_oos">
                            <input type="hidden" name="id" value="<?= $o['id'] ?>">
                            <?= csrf_field() ?>
                            <button class="text-blue-700 hover:underline disabled:opacity-50">→ <?= $oosSent ? 'надіслати ще раз' : 'надіслати' ?></button>
                        </form>
                    <?php else: ?>
                        <span class="text-stone-400" title="Покупець не вказав email">(немає email)</span>
                    <?php endif; ?>
                </div>
                <?php if (!empty($o['oos_mail'])): ?>
                    <div class="mt-1 inline-block text-xs px-2 py-0.5 rounded-full <?= $oosSent ? 'bg-amber-100 text-amber-800' : 'bg-red-100 text-red-800' ?>">
                        📭 <?= $oosSent ? 'Лист «немає в наявності» надіслано' : 'Лист «немає в наявності» не надіслано' ?>
                        <span class="opacity-60">· <?= h(date('d.m H:i', strtotime($o['oos_mail_at']))) ?></span>
                    </div>
                <?php endif; ?>
                <?php if (!empty($o['np_status'])): ?>
                    <div class="mt-2 inline-block text-xs px-2 py-1 rounded-lg border <?= $npBadge[$group] ?>">
                        <?= h($o['np_status']['text']) ?>
                        <span class="opacity-60">· <?= h(date('d.m H:i', strtotime($o['np_status']['checked_at']))) ?></span>
                    </div>
                <?php endif; ?>
            </div>
            <div>
                <?php if (!empty($o['product_name'])): ?><div class="text-xs"><?= $productLink($o['product'] ?? '', $o['product_name'], 'text-blue-700') ?></div><?php endif; ?>
                <div><?= h($o['bundle']) ?></div>
                <?php foreach (array_slice(order_items($o), 1) as $item): // інші товари (🛍) і додаткові з форми (➕) ?>
                    <div class="<?= $item['addon'] ? 'text-violet-700' : 'text-blue-700' ?>">
                        <?= $item['addon'] ? '➕' : '🛍' ?> <?= $productLink($item['product'], $item['product_name']) ?>
                        <span class="text-stone-500"><?= $item['addon'] ? '' : '· ' . h($item['bundle']) . ' ' ?>(<?= (int) $item['price'] ?> грн)</span>
                    </div>
                <?php endforeach; ?>
                <div class="font-bold"><?= (int) $o['price'] ?> грн</div>
                <?php if (!empty($o['free_shipping'])): ?>
                    <div class="mt-0.5 inline-block text-xs font-semibold px-2 py-0.5 rounded-full bg-violet-100 text-violet-800" title="Доставку оплачує магазин — у ТТН платник доставки: відправник">🎁 Безкоштовна доставка</div>
                <?php endif; ?>
                <div class="text-xs text-stone-500 mt-1">
                    <strong class="text-stone-700"><?= h($o['delivery']) ?></strong>
                    <?php if (!empty($o['city'])): ?>
                        <div><?= h($o['city']) ?></div>
                        <div><?= !$isNp ? 'Індекс ' : '' ?><?= h($o['point']) ?></div>
                    <?php endif; ?>
                </div>
            </div>
            <form method="post" action="?<?= h($query()) ?>" class="space-y-1.5">
                <input type="hidden" name="id" value="<?= $o['id'] ?>">
                <?= csrf_field() ?>
                <select name="status" onchange="this.form.submit()" class="w-full border rounded-lg px-2 py-1.5">
                    <?php foreach ($cfg['statuses'] as $key => $label): ?>
                        <option value="<?= $key ?>" <?= $o['status'] === $key ? 'selected' : '' ?>><?= h($label) ?></option>
                    <?php endforeach; ?>
                </select>
                <div class="flex gap-1.5">
                    <input type="text" name="ttn" value="<?= h($o['ttn'] ?? '') ?>" placeholder="<?= $isNp ? 'ТТН Нової Пошти' : 'Трек-номер Укрпошти' ?>"
                           inputmode="<?= $isNp ? 'numeric' : 'text' ?>" onchange="this.form.submit()" class="w-full border rounded-lg px-2 py-1.5 text-xs font-mono">
                    <?php if ($trackUrl): ?>
                        <a href="<?= h($trackUrl) ?>" target="_blank" rel="noopener" title="Відкрити на сайті перевізника" class="shrink-0 border rounded-lg px-2 py-1.5 text-xs hover:bg-stone-50">↗</a>
                    <?php endif; ?>
                </div>
                <textarea name="note" rows="1" placeholder="Нотатка…" onchange="this.form.submit()"
                          class="w-full border rounded-lg px-2 py-1.5 text-xs"><?= h($o['note']) ?></textarea>
            </form>
        </div>
    <?php endforeach; ?>
    </div>
<?php
admin_footer();
