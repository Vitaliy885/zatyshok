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
 * Код пікселя для <head> вітрини. $events — додаткові події цієї сторінки: [['ViewContent', [...]], ...].
 *
 * Швидкість: скрипт Meta (fbevents.js, ~100 КБ JS) вантажиться не одразу, а після першої дії відвідувача (прокрутка,
 * дотик, клавіша) або через 5 с — щоб не псувати PageSpeed. Події до того стають у чергу fbq і не губляться.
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
    return '<script>!function(f){if(f.fbq)return;var n=f.fbq=function(){n.callMethod?n.callMethod.apply(n,arguments):n.queue.push(arguments)};'
        . 'if(!f._fbq)f._fbq=n;n.push=n;n.loaded=!0;n.version="2.0";n.queue=[]}(window);' . $calls
        . '(()=>{let done=0;const load=()=>{if(done++)return;const s=document.createElement("script");s.async=true;'
        . 's.src="https://connect.facebook.net/en_US/fbevents.js";document.head.appendChild(s)};'
        . '["scroll","pointerdown","keydown","touchstart"].forEach(e=>addEventListener(e,load,{once:true,passive:true}));setTimeout(load,5000)})();'
        . "</script>\n";
}
