<?php
// HTML-листи у стилі сайту. Верстка таблицями з inline-стилями — так лист однаково виглядає в Gmail, Outlook і на телефоні.

/** Спільні стилі листа: кольори теми основного товару замовлення, шрифти, форматування грошей. */
function email_style(array $order): array
{
    $main = find_product($order['product'] ?? '');
    return [
        'main'  => $main,
        'c'     => theme_palette($main['theme'] ?? null),
        'head'  => "font-family:Montserrat,'Segoe UI',Arial,sans-serif;",
        'body'  => "font-family:Inter,'Segoe UI',Arial,sans-serif;",
        'money' => fn($n) => number_format((int) $n, 0, ',', ' ') . '&nbsp;грн',
    ];
}

/** Ім'я для звертання: «Дякуємо, Олена!» замість повного ПІБ. */
function email_first_name(array $order): string
{
    return explode(' ', trim($order['name']))[0] ?: $order['name'];
}

/** Підпис секції листа дрібними великими літерами. */
function email_label(array $s, string $text): string
{
    return '<div style="' . $s['body'] . 'font-size:11px;font-weight:700;letter-spacing:.8px;text-transform:uppercase;color:' . $s['c']['muted'] . ';margin-bottom:6px;">' . $text . '</div>';
}

/**
 * Рядки таблиці з позиціями замовлення: фото, назва, комплект, ціна.
 * Картинки — повні адреси сайту; SVG пропускаємо (Gmail і Outlook їх не показують).
 */
function email_item_rows(array $order, array $s): string
{
    $c = $s['c'];
    $rows = '';
    foreach (order_items($order) as $item) {
        $img = null;
        foreach (find_product($item['product'])['images'] ?? [] as $file) {
            if (!str_ends_with(strtolower($file), '.svg')) {
                $img = absolute_url(image_url($file));
                break;
            }
        }
        $pic = $img
            ? '<img src="' . h($img) . '" width="64" height="64" alt="" style="display:block;width:64px;height:64px;border-radius:12px;object-fit:cover;border:0;">'
            : '<div style="width:64px;height:64px;border-radius:12px;background:' . $c['subtle'] . ';text-align:center;line-height:64px;font-size:28px;">📦</div>';
        $rows .= '<tr>'
            . '<td width="64" style="padding:12px 0;vertical-align:top;">' . $pic . '</td>'
            . '<td style="padding:12px 12px;vertical-align:top;' . $s['body'] . '">'
            . ($item['addon'] ? '<div style="font-size:11px;font-weight:700;letter-spacing:.5px;text-transform:uppercase;color:' . $c['accent'] . ';">+ Додатково</div>' : '')
            . '<div style="' . $s['head'] . 'font-size:15px;font-weight:700;color:' . $c['text'] . ';line-height:1.3;">' . h($item['product_name']) . '</div>'
            . '<div style="font-size:13px;color:' . $c['muted'] . ';margin-top:2px;">' . h($item['bundle']) . '</div>'
            . '</td>'
            . '<td align="right" style="padding:12px 0;vertical-align:top;white-space:nowrap;' . $s['head'] . 'font-size:15px;font-weight:800;color:' . $c['text'] . ';">' . ($s['money'])($item['price']) . '</td>'
            . '</tr>';
    }
    return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border-top:1px solid ' . $c['border'] . ';">' . $rows . '</table>';
}

/** Кнопка-посилання листа. */
function email_button(array $s, string $url, string $text): string
{
    return '<tr><td align="center" style="padding:16px 24px 32px;">'
        . '<a href="' . h($url) . '" style="display:inline-block;background:' . $s['c']['primary'] . ';color:#ffffff;text-decoration:none;' . $s['head'] . 'font-weight:700;font-size:15px;padding:14px 28px;border-radius:12px;">' . h($text) . '</a>'
        . '</td></tr>';
}

/**
 * Обгортка листа: шапка з логотипом, біла картка з вмістом ($rows — рядки <tr> картки), підвал.
 * $preheader — прихований текст-прев'ю, який поштовик показує у списку листів.
 */
function email_layout(array $s, string $title, string $preheader, string $rows): string
{
    $cfg = config();
    $c = $s['c'];
    $footer = implode('<br>', array_map('h', $cfg['footer_lines'] ?? []));

    return '<!DOCTYPE html><html lang="uk"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">'
        . '<meta name="color-scheme" content="light"><meta name="supported-color-schemes" content="light">'
        . '<title>' . h($title) . '</title>'
        . '<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;600&family=Montserrat:wght@700;800&display=swap" rel="stylesheet">'
        . '</head><body style="margin:0;padding:0;background:' . $c['bg'] . ';">'
        . '<div style="display:none;max-height:0;overflow:hidden;opacity:0;">' . h($preheader) . '</div>'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:' . $c['bg'] . ';">'
        . '<tr><td align="center" style="padding:24px 12px;">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:600px;width:100%;">'

        // Шапка з логотипом, як на сайті
        . '<tr><td style="padding:0 4px 16px;">'
        . '<table role="presentation" cellpadding="0" cellspacing="0" border="0"><tr>'
        . '<td style="width:36px;height:36px;border-radius:9px;background:' . $c['primary'] . ';color:#ffffff;text-align:center;vertical-align:middle;font-size:18px;">' . h($cfg['shop_logo']) . '</td>'
        . '<td style="padding-left:10px;' . $s['body'] . '">'
        . '<div style="' . $s['head'] . 'font-size:17px;font-weight:800;color:' . $c['text'] . ';line-height:1.1;">' . h($cfg['shop_name']) . '</div>'
        . '<div style="font-size:11px;color:' . $c['muted'] . ';margin-top:2px;">' . h($cfg['shop_tagline']) . '</div>'
        . '</td></tr></table></td></tr>'

        // Картка
        . '<tr><td style="background:' . $c['card'] . ';border:1px solid ' . $c['border'] . ';border-radius:20px;overflow:hidden;">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">' . $rows . '</table>'
        . '</td></tr>'

        // Підвал
        . '<tr><td align="center" style="padding:20px 12px 0;' . $s['body'] . 'font-size:12px;line-height:1.6;color:' . $c['muted'] . ';">'
        . ($footer ? $footer . '<br>' : '')
        . 'Є питання? Просто дайте відповідь на цей лист.<br>'
        . '<span style="color:' . $c['muted'] . ';">© ' . date('Y') . ' ' . h($cfg['shop_name']) . '</span>'
        . '</td></tr>'

        . '</table></td></tr></table></body></html>';
}

/** Лист покупцю «Замовлення прийнято». */
function order_email_html(array $order): string
{
    $cfg = config();
    $s = email_style($order);
    $c = $s['c'];
    $num = '#' . $order['id'];
    $isNp = ($order['delivery_type'] ?? 'np') === 'np';
    $address = $isNp ? "{$order['city']}, {$order['point']}" : "{$order['city']}, індекс {$order['point']}";

    $deliveryText = $cfg[!empty($order['free_shipping']) ? 'delivery_free_text' : 'delivery_paid_text'];
    $intro = !empty($order['no_call'])
        ? 'Ви попросили не телефонувати — тож відправимо замовлення найближчим часом без дзвінка.'
        : 'Менеджер зателефонує вам найближчим часом, щоб підтвердити деталі доставки.';
    $steps = [
        !empty($order['no_call'])
            ? ['Відправка без дзвінка', 'Збираємо замовлення і відправляємо за вказаними даними.']
            : ['Дзвінок менеджера', 'Підтвердимо замовлення і відділення доставки.'],
        $isNp
            ? ['Відправка Новою Поштою', 'Номер ТТН Нова Пошта надішле вам у SMS / Viber.']
            : ['Відправка Укрпоштою', 'Надішлемо трек-номер для відстеження посилки.'],
        ['Оплата при отриманні', 'Оглядаєте товар у відділенні — і лише тоді оплачуєте.'],
    ];
    $stepsHtml = '';
    foreach ($steps as $i => [$title, $text]) {
        $bg = $i === 2 ? $c['accent'] : $c['primary'];
        $stepsHtml .= '<tr>'
            . '<td width="40" style="padding:8px 0;vertical-align:top;"><div style="width:32px;height:32px;border-radius:16px;background:' . $bg . ';color:#ffffff;text-align:center;line-height:32px;' . $s['head'] . 'font-weight:700;font-size:14px;">' . ($i + 1) . '</div></td>'
            . '<td style="padding:8px 0 8px 8px;vertical-align:top;' . $s['body'] . '">'
            . '<div style="' . $s['head'] . 'font-size:14px;font-weight:700;color:' . $c['text'] . ';">' . h($title) . '</div>'
            . '<div style="font-size:13px;color:' . $c['muted'] . ';margin-top:2px;line-height:1.45;">' . h($text) . '</div>'
            . '</td></tr>';
    }

    $shopUrl = $s['main'] ? absolute_url(product_url($s['main'])) : absolute_url(base_url());
    $preheader = "Замовлення {$num} прийнято · " . number_format((int) $order['price'], 0, ',', ' ') . ' грн при отриманні';

    return email_layout($s, "Замовлення {$num}", $preheader,
        // Привітання
        '<tr><td align="center" style="padding:32px 24px 8px;' . $s['body'] . '">'
        . '<div style="width:56px;height:56px;border-radius:28px;background:#D1FAE5;color:#059669;font-size:28px;line-height:56px;text-align:center;margin:0 auto 14px;">✓</div>'
        . '<div style="' . $s['head'] . 'font-size:24px;font-weight:800;color:' . $c['text'] . ';line-height:1.25;">Дякуємо, ' . h(email_first_name($order)) . '!</div>'
        . '<div style="font-size:15px;color:' . $c['muted'] . ';margin-top:8px;line-height:1.5;">Ваше замовлення <strong style="color:' . $c['text'] . ';">' . h($num) . '</strong> прийнято.<br>' . h($intro) . '</div>'
        . '</td></tr>'

        // Позиції
        . '<tr><td style="padding:20px 24px 0;">' . email_label($s, 'Ваше замовлення') . email_item_rows($order, $s) . '</td></tr>'

        // Разом
        . '<tr><td style="padding:8px 24px 0;">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:' . $c['subtle'] . ';border:1px solid ' . $c['border'] . ';border-radius:14px;">'
        . '<tr><td style="padding:16px;' . $s['body'] . '">'
        . '<div style="font-size:12px;color:' . $c['muted'] . ';">До сплати при отриманні</div>'
        . '<div style="font-size:13px;color:' . $c['text'] . ';margin-top:3px;font-weight:600;">' . h($deliveryText) . '</div>'
        . '</td><td align="right" style="padding:16px;white-space:nowrap;' . $s['head'] . 'font-size:26px;font-weight:800;color:' . $c['accent'] . ';">' . ($s['money'])($order['price']) . '</td></tr>'
        . '</table></td></tr>'

        // Доставка й отримувач
        . '<tr><td style="padding:20px 24px 0;">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr>'
        . '<td width="50%" style="vertical-align:top;padding-right:8px;' . $s['body'] . '">' . email_label($s, 'Доставка')
        . '<div style="font-size:14px;font-weight:600;color:' . $c['text'] . ';">' . h($order['delivery']) . '</div>'
        . '<div style="font-size:13px;color:' . $c['muted'] . ';margin-top:2px;line-height:1.45;">' . h($address) . '</div></td>'
        . '<td width="50%" style="vertical-align:top;padding-left:8px;' . $s['body'] . '">' . email_label($s, 'Отримувач')
        . '<div style="font-size:14px;font-weight:600;color:' . $c['text'] . ';">' . h($order['name']) . '</div>'
        . '<div style="font-size:13px;color:' . $c['muted'] . ';margin-top:2px;">' . h($order['phone']) . '</div></td>'
        . '</tr></table></td></tr>'

        // Що далі
        . '<tr><td style="padding:24px 24px 8px;">' . email_label($s, 'Що далі')
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">' . $stepsHtml . '</table>'
        . '</td></tr>'

        . email_button($s, $shopUrl, 'Повернутися до магазину')
    );
}

/** Тема листа «Товару немає в наявності». */
function out_of_stock_email_subject(array $order): string
{
    return "Замовлення #{$order['id']}: товару немає в наявності — " . config()['shop_name'];
}

/** Текстова версія листа «Товару немає в наявності» — для поштовиків без HTML. */
function out_of_stock_email_text(array $order): string
{
    $items = implode('', array_map(fn($i) => " • {$i['product_name']} — {$i['bundle']}\n", order_items($order)));
    return "Вітаємо, {$order['name']}!\n\n"
        . "На жаль, товару з вашого замовлення #{$order['id']} зараз немає в наявності, тому ми не можемо його відправити.\n\n"
        . "Ваше замовлення:\n{$items}\n"
        . "Ви нічого не сплачували — оплата лише при отриманні, тож нічого повертати не потрібно.\n"
        . "Щойно товар з'явиться, ми можемо повідомити вас — просто дайте відповідь на цей лист.\n"
        . "Також можете обрати інший товар у нашому магазині: " . absolute_url(base_url()) . "\n\n"
        . "Вибачте за незручності!\n"
        . "З повагою,\n" . config()['shop_name'] . "\n";
}

/** Лист покупцю «Товару немає в наявності» (надсилається вручну з адмінки). */
function out_of_stock_email_html(array $order): string
{
    $s = email_style($order);
    $c = $s['c'];
    $num = '#' . $order['id'];
    $notes = [
        ['💳', 'Нічого повертати не потрібно', 'Оплата лише при отриманні, тож ви нічого не сплачували.'],
        ['🔔', 'Повідомимо, коли з’явиться', 'Дайте відповідь на цей лист — і ми напишемо, щойно товар знову буде в наявності.'],
        ['🛍', 'Можна обрати інше', 'Подивіться інші товари в магазині — оформимо нове замовлення з доставкою як завжди.'],
    ];
    $notesHtml = '';
    foreach ($notes as [$icon, $title, $text]) {
        $notesHtml .= '<tr>'
            . '<td width="40" style="padding:8px 0;vertical-align:top;"><div style="width:32px;height:32px;border-radius:16px;background:' . $c['subtle'] . ';text-align:center;line-height:32px;font-size:16px;">' . $icon . '</div></td>'
            . '<td style="padding:8px 0 8px 8px;vertical-align:top;' . $s['body'] . '">'
            . '<div style="' . $s['head'] . 'font-size:14px;font-weight:700;color:' . $c['text'] . ';">' . h($title) . '</div>'
            . '<div style="font-size:13px;color:' . $c['muted'] . ';margin-top:2px;line-height:1.45;">' . h($text) . '</div>'
            . '</td></tr>';
    }

    return email_layout($s, "Замовлення {$num}: немає в наявності", "На жаль, товару із замовлення {$num} зараз немає в наявності",
        '<tr><td align="center" style="padding:32px 24px 8px;' . $s['body'] . '">'
        . '<div style="width:56px;height:56px;border-radius:28px;background:#FEF3C7;color:#B45309;font-size:28px;line-height:56px;text-align:center;margin:0 auto 14px;">!</div>'
        . '<div style="' . $s['head'] . 'font-size:24px;font-weight:800;color:' . $c['text'] . ';line-height:1.25;">' . h(email_first_name($order)) . ', нам дуже прикро</div>'
        . '<div style="font-size:15px;color:' . $c['muted'] . ';margin-top:8px;line-height:1.5;">На жаль, товару з вашого замовлення <strong style="color:' . $c['text'] . ';">' . h($num) . '</strong> зараз немає в наявності, тому ми не можемо його відправити. Вибачте за незручності!</div>'
        . '</td></tr>'

        . '<tr><td style="padding:20px 24px 0;">' . email_label($s, 'Ваше замовлення') . email_item_rows($order, $s) . '</td></tr>'

        . '<tr><td style="padding:24px 24px 8px;">' . email_label($s, 'Що далі')
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">' . $notesHtml . '</table>'
        . '</td></tr>'

        . email_button($s, absolute_url(base_url()), 'Переглянути інші товари')
    );
}
