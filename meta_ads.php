<?php
// Meta Pixel (реклама Facebook / Instagram). ID пікселя — Адмінка → Налаштування (data/settings.json, не в репо).
// Порожньо — піксель на сайт не підключається.
//
// Події: PageView — на всіх сторінках вітрини; ViewContent — сторінка товару; InitiateCheckout — почали заповнювати
// форму; Purchase — замовлення оформлено (сума, товари, eventID «order-<номер>»). Останні дві — з JS у index.php.

/** ID пікселя з адмінки або ''. */
function meta_pixel_id(): string
{
    return (string) (read_settings()['meta_pixel_id'] ?? '');
}

/**
 * Код пікселя для <head> вітрини — стандартний код Meta (fbevents.js вантажиться одразу, асинхронно) + події цієї
 * сторінки. $events: [['ViewContent', [...]], ...]; PageView — завжди.
 *
 * Свідоме рішення власника: дані для реклами важливіші за PageSpeed. Відкладене завантаження («після прокрутки або 5 с»)
 * губило в статистиці Meta відвідувачів, що пішли за перші секунди, і діагностика пікселя скаржилась. Ціна — мобільний
 * PageSpeed картки товару нижчий (у тестах LCP ~2,9 → ~5 с: скрипт Meta забирає канал у фото на повільному інтернеті).
 */
function meta_pixel_tags(array $events = []): string
{
    $id = meta_pixel_id();
    if ($id === '') {
        return '';
    }
    $calls = 'fbq("init",' . json_encode($id) . ');fbq("track","PageView");';
    foreach ($events as [$name, $params]) {
        $calls .= 'fbq("track",' . json_encode($name) . ',' . json_encode($params, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) . ');';
    }
    return "<script>\n!function(f,b,e,v,n,t,s){if(f.fbq)return;n=f.fbq=function(){n.callMethod?n.callMethod.apply(n,arguments):n.queue.push(arguments)};"
        . "if(!f._fbq)f._fbq=n;n.push=n;n.loaded=!0;n.version='2.0';n.queue=[];t=b.createElement(e);t.async=!0;t.src=v;"
        . "s=b.getElementsByTagName(e)[0];s.parentNode.insertBefore(t,s)}(window,document,'script','https://connect.facebook.net/en_US/fbevents.js');\n"
        . $calls . "\n</script>\n";
}
