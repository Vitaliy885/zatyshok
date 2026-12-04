<?php
// Єдиний шаблон лендінгу. Дані товару беруться з data/products.json (редагуються в admin.php → Товари).

require __DIR__ . '/lib.php';
require __DIR__ . '/seo.php';
require __DIR__ . '/meta_ads.php';

$cfg = config();

// Адреса товару: /?p=slug, або /slug (на хостингу з .htaccess)
$slug = (string) ($_GET['p'] ?? '');
if ($slug === '') {
    $path = trim(rawurldecode(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH)), '/');
    $base = trim(base_url(), '/');
    $slug = trim($base !== '' && str_starts_with($path, $base) ? substr($path, strlen($base)) : $path, '/');
    if ($slug === 'index.php') {
        $slug = '';
    }
}
if ($slug === 'robots.txt') {
    render_robots();
}
if ($slug === 'sitemap.xml') {
    render_sitemap();
}

$active = array_values(array_filter(read_products(), fn($p) => !empty($p['active'])));

// Головна — каталог усіх товарів
if ($slug === '') {
    require __DIR__ . '/catalog.php';
    exit;
}

$p = null;
foreach ($active as $candidate) {
    if ($candidate['slug'] === $slug) {
        $p = $candidate;
        break;
    }
}

if (!$p) {
    http_response_code(404);
    ?><!DOCTYPE html><html lang="uk"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Товар не знайдено</title><?= favicon_tags() ?><?= stylesheet_tag() ?></head>
    <body class="bg-stone-100 min-h-screen flex items-center justify-center p-4 text-center">
    <div><h1 class="text-2xl font-bold mb-2">Товар не знайдено</h1>
    <p class="text-stone-500 mb-4"><?= $active ? 'Можливо, він закінчився або посилання застаріло.' : 'Поки що немає жодного активного товару.' ?></p>
    <a href="<?= h(base_url()) ?>" class="underline">Перейти до каталогу</a>
    </div></body></html><?php
    exit;
}

$bundles = $p['bundles'];
$defaultBundle = isset($bundles[$p['bundle_default'] ?? -1]) ? (int) $p['bundle_default'] : 0;
$first = $bundles[0];
$heroDiscount = discount_percent($first['price'], $first['old_price'] ?? 0);
$images = $p['images'] ?? [];
$theme = $p['theme'] ?? 'default';
$related = product_related($p);

// --- Картка ціни, липкі панелі, форма: усе рахується з $bundles (одне джерело цін) ---
$money = fn(int $n): string => number_format($n, 0, ',', ' ') . ' грн';
foreach ($bundles as &$b) {
    $b['price'] = (int) $b['price'];
    $b['old_price'] = (int) ($b['old_price'] ?? 0) > $b['price'] ? (int) $b['old_price'] : 0;
    // «2 шт. — Для вікна та ялинки» → кількість 2, коротка назва «2 шт.»
    $b['qty'] = preg_match('/^\s*(\d+)/u', $b['title'], $m) ? max(1, (int) $m[1]) : 0;
    $b['short'] = preg_split('/\s+[—–-]\s+/u', $b['title'])[0];
    $b['unit'] = $b['qty'] ? intdiv($b['price'], $b['qty']) : 0; // ціна за штуку, вниз до гривні (899/3 → 299)
    $b['off'] = discount_percent($b['price'], $b['old_price']); // реальна знижка саме цього комплекту
    $b['save'] = $b['old_price'] ? '✓ Ви економите ' . $money($b['old_price'] - $b['price'])
        . ($b['qty'] > 1 ? " · {$b['unit']} грн за штуку" : (!empty($p['unit_hint']) ? ' · ' . $p['unit_hint'] : '')) : '';
}
unset($b);
$sel = $bundles[$defaultBundle];
$promoLabel = ($p['promo_label'] ?? '') ?: 'Акційна ціна';
$trustBadges = ($p['trust_badges'] ?? []) ?: ['💵 Оплата на пошті', '🚚 Відправка сьогодні', '↩️ Огляд перед оплатою'];
$safePoints = ($p['safe_points'] ?? []) ?: ['💵 Без передоплати — оплата на пошті', '📦 Огляд і перевірка у відділенні перед оплатою', '🚚 Відправка в день замовлення'];
$galleryTitle = ($p['gallery_title'] ?? '') ?: 'Як це виглядає вдома';
// Рядок доставки під кнопкою «Замовити»: звичайний текст з адмінки; порожньо — не показується
$shipText = trim($p['ship_text'] ?? '');
/** «💵 Оплата на пошті» → ['💵', 'Оплата на пошті']; без емодзі на початку — ['', текст]. */
$iconSplit = fn(string $s): array => preg_match('/^([^\p{L}\p{N}\s]+)\s+(.+)$/u', $s, $m) ? [$m[1], $m[2]] : ['', $s];

// Спільне замовлення між сторінками: каталог активних товарів для блоку «Також у вашому замовленні» (JS)
// і додаткові товари від усіх товарів (картка показується, коли в замовленні є товар, до якого вона прив'язана)
$catalog = [];
$allAddons = [];
foreach (read_products() as $cp) {
    if (empty($cp['active']) || empty($cp['bundles'])) {
        continue;
    }
    $catalog[$cp['slug']] = [
        'id'      => $cp['id'], // для подій Meta Pixel (content_ids)
        'name'    => $cp['name'],
        'url'     => product_url($cp),
        'image'   => !empty($cp['images']) ? thumb_url($cp['images'][0]) : null,
        'default' => isset($cp['bundles'][$cp['bundle_default'] ?? -1]) ? (int) $cp['bundle_default'] : 0,
        'bundles' => array_map(fn($b) => ['title' => $b['title'], 'price' => (int) $b['price'], 'free' => !empty($b['free_shipping'])], $cp['bundles']),
    ];
    foreach (product_addons($cp) as $id => $a) {
        $allAddons[$id] ??= $a + ['for' => []];
        $allAddons[$id]['for'][] = $cp['slug'];
    }
}
$hasOwnAddons = (bool) array_filter($allAddons, fn($a) => in_array($p['slug'], $a['for'], true));
?><!DOCTYPE html>
<html lang="uk" class="scroll-smooth"<?= $theme !== 'default' ? ' data-theme="' . h($theme) . '"' : '' ?>>
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php
    $seoTitle = $p['seo_title'] ?: $p['name'];
    $seoDescription = seo_description($p);
    $canonical = absolute_url(product_url($p));
    ?>
    <title><?= h($seoTitle) ?></title>
    <meta name="description" content="<?= h($seoDescription) ?>">
    <link rel="canonical" href="<?= h($canonical) ?>">
    <?= search_console_tag() ?>
    <?= meta_pixel_tags([['ViewContent', ['content_ids' => [$p['id']], 'content_type' => 'product', 'content_name' => $p['name'], 'value' => (int) $sel['price'], 'currency' => 'UAH']]]) ?>
    <?= favicon_tags($theme) ?>

    <!-- Прев'ю в Telegram / Viber / Facebook -->
    <meta property="og:type" content="product">
    <meta property="og:locale" content="uk_UA">
    <meta property="og:site_name" content="<?= h($cfg['shop_name']) ?>">
    <meta property="og:title" content="<?= h($seoTitle) ?>">
    <meta property="og:description" content="<?= h($seoDescription) ?>">
    <meta property="og:url" content="<?= h($canonical) ?>">
    <?php if ($images): ?>
    <meta property="og:image" content="<?= h(absolute_url(image_url(share_image($images)))) ?>">
    <meta name="twitter:card" content="summary_large_image">
    <?php endif; ?>
    <meta property="product:price:amount" content="<?= (int) $first['price'] ?>">
    <meta property="product:price:currency" content="UAH">

    <!-- Мікророзмітка товару для Google -->
    <script type="application/ld+json">
<?= product_jsonld($p) ?>

    </script>
    <script type="application/ld+json">
<?= breadcrumb_jsonld($p) ?>

    </script>

    <?= font_tags() ?>

    <?= stylesheet_tag(inline: true) ?>
</head>
<body class="storefront antialiased pb-20 md:pb-0 selection:bg-amber-200 selection:text-stone-900">

    <?php if (!empty($p['banner'])): ?>
    <!-- 1. ВЕРХНІЙ АКЦІЙНИЙ БАНЕР (на мобільному прихований — його дублює смуга таймера) -->
    <div class="hidden md:block bg-theme-primary text-white text-xs sm:text-sm py-2.5 px-3 text-center font-medium tracking-wide sticky top-0 z-40 shadow-sm">
        <div class="max-w-5xl mx-auto flex flex-wrap items-center justify-center gap-x-2 gap-y-1">
            <?php foreach (array_map('trim', explode('|', $p['banner'])) as $i => $part): ?>
                <?php if ($i > 0): ?><span class="hidden sm:inline opacity-60">|</span><?php endif; ?>
                <span><?= fmt($part) ?></span>
            <?php endforeach; ?>
        </div>
    </div>
    <?php endif; ?>

    <!-- ШАПКА САЙТУ -->
    <header class="border-b border-theme bg-theme-card/80 backdrop-blur-md">
        <div class="max-w-5xl mx-auto px-4 py-3 flex items-center justify-between">
            <a href="<?= h(base_url()) ?>" class="flex items-center gap-2" title="Усі товари">
                <div class="w-8 h-8 rounded-lg bg-theme-primary text-white flex items-center justify-center font-heading font-bold text-lg shadow-sm">
                    <?= h($cfg['shop_logo']) ?>
                </div>
                <div>
                    <span class="font-heading font-bold text-base sm:text-lg tracking-tight block leading-none"><?= h($cfg['shop_name']) ?></span>
                    <span class="text-[11px] text-theme-muted block mt-0.5"><?= h($cfg['shop_tagline']) ?></span>
                </div>
            </a>

            <div class="flex items-center gap-3">
                <?php if (!empty($p['stock_text'])): ?>
                <div class="hidden md:flex items-center gap-1.5 text-xs font-medium text-emerald-700 bg-emerald-50 border border-emerald-200 px-2.5 py-1 rounded-full">
                    <span class="w-2 h-2 rounded-full bg-emerald-500 animate-ping"></span>
                    <span data-stock="<?= h($p['stock_text']) ?>"><?= h($p['stock_text']) ?></span>
                </div>
                <?php endif; ?>
                <!-- Лічильник спільного замовлення: видно, лише коли в замовленні кілька товарів -->
                <a href="#order-section" id="order-count" class="hidden items-center gap-1 text-xs font-bold text-white bg-theme-accent rounded-full px-2.5 py-1" title="Товарів у замовленні"></a>
            </div>
        </div>
    </header>

    <main>
        <?php
        // Смуга таймера: одна розмітка у двох місцях — над фото на мобільному і вгорі картки ціни на десктопі
        $timerbar = fn(string $class) => $heroDiscount ? '
                    <div class="cro2-timerbar ' . $class . '">
                        <div class="lbl">' . h($promoLabel) . ' −' . $heroDiscount . '%<small>діє до 23:59 сьогодні</small></div>
                        <div class="cro2-tiles">
                            <div class="cro2-tile"><span data-cd="h">00</span><small>год</small></div><span class="cro2-colon">:</span>
                            <div class="cro2-tile"><span data-cd="m">00</span><small>хв</small></div><span class="cro2-colon">:</span>
                            <div class="cro2-tile"><span data-cd="s">00</span><small>сек</small></div>
                        </div>
                    </div>' : '';
        ?>
        <!-- 2. ГОЛОВНИЙ ЕКРАН -->
        <section class="pt-0 pb-10 md:pt-10 md:pb-14 px-4">
            <div class="max-w-5xl mx-auto grid grid-cols-1 md:grid-cols-12 gap-3 md:gap-10 items-start">

                <!-- Фото товару: на мобільному — на всю ширину екрана, на десктопі — липка колонка -->
                <div class="md:col-span-6 relative -mx-4 md:mx-0 md:sticky md:top-[72px]">
                    <?= $timerbar('md:hidden') ?>

                    <div class="group relative overflow-hidden bg-theme-subtle aspect-square md:rounded-2xl md:shadow-xl border-0 md:border-2 border-theme flex items-center justify-center">
                        <?php if (!empty($p['image_badges'])):
                            // Кут для бейджів — з адмінки (BADGE_POSITIONS). Знизу — над крапками галереї й підписом на фото, щоб не перекривати їх
                            $hasCaption = !empty($p['image_caption_left']) || !empty($p['image_caption_right']);
                            $badgePos = $p['badges_position'] ?? 'top-left';
                            $badgePos = isset(BADGE_POSITIONS[$badgePos]) ? $badgePos : 'top-left';
                            [$vert, $horiz] = explode('-', $badgePos);
                            $badgeClass = ($vert === 'top' ? 'top-3' : ($hasCaption ? 'bottom-[88px]' : 'bottom-8'))
                                . ($horiz === 'left' ? ' left-3 items-start' : ' right-3 items-end'); ?>
                        <div class="absolute <?= $badgeClass ?> z-20 flex flex-col gap-1.5">
                            <?php foreach ($p['image_badges'] as $i => $badge): ?>
                                <?php if ($i === 0): ?>
                                    <span class="bg-theme-accent text-white text-xs font-bold uppercase tracking-wider px-3 py-1 rounded-full shadow-md"><?= h($badge) ?></span>
                                <?php else: ?>
                                    <span class="bg-white/95 backdrop-blur text-stone-800 text-xs font-semibold px-3 py-1 rounded-full shadow-sm border border-stone-200"><?= h($badge) ?></span>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        </div>
                        <?php endif; ?>

                        <?php if ($images): ?>
                            <!-- Слайдер: гортається свайпом (scroll-snap), стрілками або мініатюрами; клік — фото на весь екран -->
                            <div id="gallery" class="flex w-full h-full overflow-x-auto snap-x snap-mandatory no-scrollbar scroll-smooth cursor-zoom-in">
                                <?php foreach ($images as $i => $img): ?>
                                    <img <?= img_src($img, '(min-width: 768px) 470px, 100vw') ?> alt="<?= h($p['name']) ?><?= $i ? ' — фото ' . ($i + 1) : '' ?>"
                                         class="w-full h-full object-cover shrink-0 snap-center snap-always" draggable="false" <?= $i ? 'loading="lazy"' : 'fetchpriority="high"' ?>>
                                <?php endforeach; ?>
                            </div>

                            <?php if (count($images) > 1): ?>
                                <button type="button" id="gallery-prev" aria-label="Попереднє фото"
                                        class="hidden md:flex absolute left-3 top-1/2 -translate-y-1/2 z-10 w-10 h-10 rounded-full bg-white/85 hover:bg-white text-stone-800 shadow-md items-center justify-center opacity-0 group-hover:opacity-100 transition-opacity cursor-pointer">‹</button>
                                <button type="button" id="gallery-next" aria-label="Наступне фото"
                                        class="hidden md:flex absolute right-3 top-1/2 -translate-y-1/2 z-10 w-10 h-10 rounded-full bg-white/85 hover:bg-white text-stone-800 shadow-md items-center justify-center opacity-0 group-hover:opacity-100 transition-opacity cursor-pointer">›</button>

                                <div class="absolute left-0 right-0 <?= !empty($p['image_caption_left']) || !empty($p['image_caption_right']) ? 'bottom-16' : 'bottom-3' ?> z-10 flex justify-center gap-1.5 pointer-events-none">
                                    <?php foreach ($images as $i => $img): ?>
                                        <span class="gallery-dot h-1.5 rounded-full bg-white shadow transition-all <?= $i === 0 ? 'w-5 opacity-100' : 'w-1.5 opacity-60' ?>"></span>
                                    <?php endforeach; ?>
                                </div>
                            <?php endif; ?>
                        <?php else: ?>
                            <span class="text-6xl opacity-40">📦</span>
                        <?php endif; ?>

                        <?php if (!empty($p['image_caption_left']) || !empty($p['image_caption_right'])): ?>
                        <div class="absolute bottom-3 left-3 right-3 bg-black/60 backdrop-blur-md text-white text-xs px-3.5 py-2 rounded-xl flex items-center justify-between gap-2 border border-white/15 pointer-events-none">
                            <span><?= h($p['image_caption_left'] ?? '') ?></span>
                            <span class="text-amber-300 font-semibold text-right"><?= h($p['image_caption_right'] ?? '') ?></span>
                        </div>
                        <?php endif; ?>
                    </div>

                    <?php if (count($images) > 1): ?>
                    <div class="hidden md:flex gap-2 mt-3 overflow-x-auto no-scrollbar">
                        <?php foreach ($images as $i => $img): ?>
                            <button type="button" data-index="<?= $i ?>" aria-label="Фото <?= $i + 1 ?>"
                                    class="thumb shrink-0 w-16 h-16 rounded-lg overflow-hidden border-2 <?= $i === 0 ? 'border-theme-accent' : 'border-theme' ?> cursor-pointer">
                                <img src="<?= h(thumb_url($img)) ?>" alt="" class="w-full h-full object-cover" loading="lazy">
                            </button>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>
                </div>

                <!-- Офер -->
                <div class="md:col-span-6 space-y-2 md:space-y-5">
                    <h1 class="font-heading font-extrabold text-[20px] leading-[1.2] md:text-4xl md:leading-tight tracking-tight">
                        <?= h($p['title']) ?>
                        <?php if (!empty($p['title_accent'])): ?><span class="text-theme-accent"><?= h($p['title_accent']) ?></span><?php endif; ?>
                    </h1>

                    <?php if (!empty($p['rating'])): ?>
                    <div class="inline-flex items-center gap-2 bg-theme-card border border-theme px-2.5 py-[3px] md:px-3 md:py-1.5 rounded-full shadow-xs text-xs">
                        <div class="flex text-amber-400 text-sm">★★★★★</div>
                        <span class="font-semibold"><?= h($p['rating']) ?> / 5</span>
                        <?php if (!empty($p['rating_count'])): ?><span class="text-theme-muted">(<?= h($p['rating_count']) ?> відгуків)</span><?php endif; ?>
                    </div>
                    <?php endif; ?>

                    <?php if (!empty($p['subtitle'])): ?>
                    <p class="hidden md:block text-base text-theme-muted leading-relaxed"><?= fmt($p['subtitle']) ?></p>
                    <?php endif; ?>

                    <?php if (!empty($p['chips'])): ?>
                    <div class="hidden md:flex flex-wrap gap-2">
                        <?php foreach ($p['chips'] as $chip): ?>
                        <span class="inline-flex items-center gap-1.5 text-xs font-medium bg-theme-subtle px-3 py-1.5 rounded-lg border border-theme"><?= h($chip) ?></span>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>

                    <!-- Картка ціни: комплекти синхронізовані з radio name="bundle" у формі -->
                    <div class="cro2-pricecard">
                        <?= $timerbar('hidden md:flex') ?>
                        <div class="cro2-body">
                            <div class="cro2-row">
                                <span class="cro2-price" data-cro="price"><?= $money($sel['price']) ?></span>
                                <span class="cro2-old" data-cro="old"><?= $sel['old_price'] ? $money($sel['old_price']) : '' ?></span>
                                <span class="cro2-off <?= $sel['off'] ? '' : 'hidden' ?>" data-cro="off">−<?= $sel['off'] ?>%</span>
                            </div>
                            <div class="cro2-save <?= $sel['save'] ? '' : 'hidden' ?>" data-cro="save"><?= h($sel['save']) ?></div>

                            <?php if (count($bundles) > 1): ?>
                            <div class="cro2-picks" style="--cro-picks: <?= min(4, count($bundles)) ?>">
                                <?php foreach ($bundles as $i => $b):
                                    $tag = $i === $defaultBundle ? 'Хіт' : (!empty($b['free_shipping']) ? 'Доставка 0₴' : ''); ?>
                                <button type="button" class="cro2-pick <?= $i === $defaultBundle ? 'on' : '' ?>" data-pick="<?= $i ?>" aria-pressed="<?= $i === $defaultBundle ? 'true' : 'false' ?>">
                                    <?php if ($tag): ?><span class="tag"><?= $tag ?></span><?php endif; ?>
                                    <b><?= h($b['short']) ?></b>
                                    <span><?= $money($b['price']) ?></span>
                                    <?php if ($b['unit']): ?><em><?= $b['unit'] ?> грн/шт</em><?php endif; ?>
                                </button>
                                <?php endforeach; ?>
                            </div>
                            <?php endif; ?>

                            <a href="#order-section" id="cro-cta" class="cro2-cta btn-cta-pulse">
                                <span data-cro="cta">Замовити <?= h($sel['short']) ?> за <?= $money($sel['price']) ?></span>
                                <small>без передоплати</small>
                            </a>

                            <?php if (!empty($p['stock_text'])): ?>
                            <!-- Мобільний: наявність одразу під кнопкою (на десктопі — у шапці) -->
                            <div class="md:hidden flex items-center justify-center gap-1.5 mt-2.5 text-xs font-semibold text-emerald-700">
                                <span class="relative flex w-2 h-2"><span class="absolute inset-0 rounded-full bg-emerald-500 animate-ping"></span><span class="relative w-2 h-2 rounded-full bg-emerald-500"></span></span>
                                <span data-stock="<?= h($p['stock_text']) ?>"><?= h($p['stock_text']) ?></span>
                            </div>
                            <?php endif; ?>

                            <?php if ($shipText !== ''): [$shipIcon, $shipBody] = $iconSplit($shipText); ?>
                            <div class="cro2-ship"><?php if ($shipIcon): ?><span><?= h($shipIcon) ?></span><?php endif; ?><span><?= fmt($shipBody) ?></span></div>
                            <?php endif; ?>

                            <div class="cro2-trust">
                                <?php foreach (array_slice($trustBadges, 0, 3) as $t): [$icon, $text] = $iconSplit($t); ?>
                                <div><?php if ($icon): ?><i><?= h($icon) ?></i><?php endif; ?><?= h($text) ?></div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        <?php if (!empty($p['benefits'])): ?>
        <!-- 3. ПЕРЕВАГИ -->
        <section class="cv-auto py-10 px-4 bg-theme-subtle border-y border-theme">
            <div class="max-w-5xl mx-auto">
                <div class="text-center max-w-xl mx-auto mb-8">
                    <h2 class="font-heading font-bold text-2xl sm:text-3xl"><?= h($p['benefits_title'] ?: 'Чому обирають нас?') ?></h2>
                    <?php if (!empty($p['benefits_subtitle'])): ?><p class="text-sm text-theme-muted mt-2"><?= fmt($p['benefits_subtitle']) ?></p><?php endif; ?>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-<?= min(4, count($p['benefits'])) ?> gap-4">
                    <?php foreach ($p['benefits'] as $b): ?>
                    <div class="bg-theme-card p-5 rounded-2xl border border-theme shadow-xs">
                        <?php if (!empty($b['icon'])): ?>
                        <div class="w-11 h-11 rounded-xl bg-theme-subtle flex items-center justify-center text-2xl mb-3.5"><?= h($b['icon']) ?></div>
                        <?php endif; ?>
                        <h3 class="font-heading font-bold text-base mb-1.5"><?= h($b['title']) ?></h3>
                        <p class="text-xs sm:text-sm text-theme-muted leading-relaxed"><?= fmt($b['text']) ?></p>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </section>
        <?php endif; ?>

        <?php if (!empty($p['specs'])): ?>
        <!-- 4. ХАРАКТЕРИСТИКИ -->
        <section class="cv-auto py-10 px-4">
            <div class="max-w-3xl mx-auto">
                <h2 class="font-heading font-bold text-2xl sm:text-3xl text-center mb-6">Характеристики та комплектація</h2>

                <div class="bg-theme-card rounded-2xl border border-theme overflow-hidden shadow-xs">
                    <div class="divide-y divide-stone-200/70 text-sm">
                        <?php foreach ($p['specs'] as $i => $s): ?>
                        <div class="flex justify-between gap-4 py-3.5 px-5 <?= $i % 2 ? 'bg-theme-subtle/40' : '' ?>">
                            <span class="text-theme-muted"><?= h($s['name']) ?></span>
                            <span class="font-semibold text-right"><?= h($s['value']) ?></span>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <?php if (!empty($p['specs_note'])): ?>
                    <div class="bg-theme-subtle/60 p-4 px-5 border-t border-theme flex items-center gap-3">
                        <span class="text-xl">🎁</span>
                        <p class="text-xs sm:text-sm text-theme-main"><?= fmt($p['specs_note']) ?></p>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </section>
        <?php endif; ?>

        <?php if (count($images) > 1): ?>
        <!-- 4а. ГАЛЕРЕЯ «ЯК ВИГЛЯДАЄ ВДОМА» (ті самі фото, що в #gallery; клік — на весь екран) -->
        <section id="cro2-gal" class="cv-auto">
            <div class="in">
                <h2 class="font-heading"><?= h($galleryTitle) ?></h2>
                <p class="sub">Натисніть на фото, щоб збільшити</p>
                <div class="grid">
                    <?php foreach ($images as $i => $img): ?>
                    <button type="button" data-lightbox="<?= $i ?>" aria-label="Відкрити фото <?= $i + 1 ?>">
                        <img <?= img_src($img, $i ? '(min-width: 768px) 33vw, 50vw' : '(min-width: 1056px) 1024px, 100vw') ?> alt="<?= h($p['name']) ?> — фото <?= $i + 1 ?>" loading="lazy">
                    </button>
                    <?php endforeach; ?>
                </div>
            </div>
        </section>
        <?php endif; ?>

        <?php if (!empty($p['reviews'])): ?>
        <!-- 5. ВІДГУКИ -->
        <section class="cv-auto py-10 px-4 bg-theme-subtle border-y border-theme">
            <div class="max-w-5xl mx-auto">
                <div class="text-center mb-8">
                    <h2 class="font-heading font-bold text-2xl sm:text-3xl">Реальні відгуки наших покупців</h2>
                    <?php if (!empty($p['reviews_subtitle'])): ?><p class="text-sm text-theme-muted mt-1"><?= h($p['reviews_subtitle']) ?></p><?php endif; ?>
                </div>

                <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                    <?php
                    $avatarColors = ['bg-theme-primary', 'bg-theme-accent', 'bg-amber-700'];
                    foreach ($p['reviews'] as $i => $r):
                        $initials = implode('', array_map(fn($w) => mb_strtoupper(mb_substr($w, 0, 1)), array_slice(preg_split('/\s+/u', trim($r['name'])), 0, 2)));
                    ?>
                    <div class="bg-theme-card p-5 rounded-2xl border border-theme shadow-xs flex flex-col justify-between">
                        <div>
                            <div class="flex items-center justify-between mb-3">
                                <div class="flex text-amber-400 text-sm">★★★★★</div>
                                <span class="text-[11px] font-medium text-emerald-700 bg-emerald-50 px-2 py-0.5 rounded-full">✓ Підтверджена покупка</span>
                            </div>
                            <p class="text-sm text-theme-main leading-relaxed mb-4">«<?= h($r['text']) ?>»</p>
                        </div>
                        <div class="flex items-center gap-2.5 pt-3 border-t border-theme">
                            <div class="w-8 h-8 rounded-full <?= $avatarColors[$i % 3] ?> text-white font-bold text-xs flex items-center justify-center"><?= h($initials) ?></div>
                            <div>
                                <div class="text-xs font-bold"><?= h($r['name']) ?></div>
                                <?php if (!empty($r['caption'])): ?><div class="text-[11px] text-theme-muted"><?= h($r['caption']) ?></div><?php endif; ?>
                            </div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </section>
        <?php endif; ?>

        <!-- 6. ЯК МИ ПРАЦЮЄМО -->
        <section class="cv-auto py-10 px-4">
            <div class="max-w-4xl mx-auto">
                <h2 class="font-heading font-bold text-2xl sm:text-3xl text-center mb-8">Доставка та оплата без ризиків</h2>
                <div class="grid grid-cols-1 sm:grid-cols-3 gap-5">
                    <div class="text-center p-4">
                        <div class="w-12 h-12 rounded-full bg-theme-primary text-white font-heading font-bold text-lg flex items-center justify-center mx-auto mb-3 shadow-md">1</div>
                        <h3 class="font-heading font-bold text-base mb-1">Заявка за 30 секунд</h3>
                        <p class="text-xs sm:text-sm text-theme-muted">Обираєте потрібну кількість та вказуєте лише ім'я і телефон.</p>
                    </div>
                    <div class="text-center p-4">
                        <div class="w-12 h-12 rounded-full bg-theme-primary text-white font-heading font-bold text-lg flex items-center justify-center mx-auto mb-3 shadow-md">2</div>
                        <h3 class="font-heading font-bold text-base mb-1">Швидка відправка</h3>
                        <p class="text-xs sm:text-sm text-theme-muted">Менеджер уточнює відділення Нової Пошти або Укрпошти. Відправка в день замовлення.</p>
                    </div>
                    <div class="text-center p-4">
                        <div class="w-12 h-12 rounded-full bg-theme-accent text-white font-heading font-bold text-lg flex items-center justify-center mx-auto mb-3 shadow-md">3</div>
                        <h3 class="font-heading font-bold text-base mb-1">Оплата при отриманні</h3>
                        <p class="text-xs sm:text-sm text-theme-muted">Оглядаєте товар у відділенні, і лише потім оплачуєте.
                            Доставка — за тарифами перевізника<?= array_filter(array_column($bundles, 'free_shipping')) ? ', а для деяких комплектів — безкоштовно' : '' ?>.</p>
                    </div>
                </div>
            </div>
        </section>

        <!-- 7. ФОРМА ЗАМОВЛЕННЯ -->
        <section id="order-section" class="py-10 px-4 bg-theme-primary text-white scroll-mt-10">
            <div class="max-w-2xl lg:max-w-[68rem] mx-auto bg-theme-card text-theme-main rounded-3xl p-5 sm:p-8 lg:p-10 shadow-2xl border border-theme">

                <div class="text-center mb-6">
                    <?php if ($heroDiscount): ?>
                    <span class="inline-block bg-theme-accent-soft text-theme-accent text-xs font-bold uppercase px-3 py-1 rounded-full mb-2">
                        Знижка -<?= $heroDiscount ?>% діє сьогодні
                    </span>
                    <?php endif; ?>
                    <h2 class="font-heading font-extrabold text-2xl sm:text-3xl">Оформити замовлення</h2>
                    <p class="text-xs sm:text-sm text-theme-muted mt-1"><?= count($bundles) > 1 ? 'Оберіть вигідний комплект та заповніть контактні дані' : 'Заповніть контактні дані' ?></p>
                </div>

                <?php $fieldClass = 'w-full px-4 py-3.5 max-md:min-h-[50px] rounded-xl border border-theme bg-theme-main/50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-stone-400/30 focus:border-stone-500 text-base transition-all disabled:opacity-50'; ?>

                <!-- < 1024px — одна колонка (ліва, потім права); ≥ 1024px — дві, права липка -->
                <form id="checkout-form" class="space-y-5 lg:space-y-0 lg:grid lg:grid-cols-2 lg:gap-10 lg:items-start" novalidate>
                  <div class="space-y-5">

                    <div>
                        <label class="block text-xs font-bold uppercase tracking-wider text-theme-muted mb-2.5">
                            1. <?= count($bundles) > 1 ? 'Оберіть комплект (чим більше — тим вигідніше):' : 'Ваше замовлення:' ?>
                        </label>

                        <div class="space-y-2.5" id="bundle-options">
                            <?php foreach ($bundles as $i => $b):
                                $isDefault = $i === $defaultBundle; ?>
                            <label class="bundle-card relative flex items-center justify-between p-3.5 sm:p-4 rounded-xl border-2 <?= $isDefault ? 'border-theme-accent bg-theme-accent-soft shadow-xs' : 'border-theme' ?> cursor-pointer transition-all hover:border-stone-400">
                                <?php if ($isDefault && count($bundles) > 1): ?>
                                <span class="absolute -top-2.5 right-3 bg-theme-accent text-white text-[10px] font-bold uppercase px-2.5 py-0.5 rounded-full shadow-xs">⭐ Найчастіше обирають</span>
                                <?php endif; ?>
                                <div class="flex items-center gap-3">
                                    <input type="radio" name="bundle" value="<?= $i ?>" data-price="<?= $b['price'] ?>" data-label="<?= h($b['title']) ?>" data-free-shipping="<?= !empty($b['free_shipping']) ? '1' : '' ?>"
                                           data-old-price="<?= $b['old_price'] ?>" data-short="<?= h($b['short']) ?>" data-save="<?= h($b['save']) ?>" data-off="<?= $b['off'] ?>" <?= $isDefault ? 'checked' : '' ?> class="w-5 h-5 accent-theme">
                                    <div>
                                        <span class="font-heading font-bold text-sm sm:text-base block"><?= h($b['title']) ?></span>
                                        <?php if (!empty($b['note'])): ?><span class="text-xs text-emerald-700 font-semibold"><?= h($b['note']) ?></span><?php endif; ?>
                                    </div>
                                </div>
                                <div class="text-right shrink-0">
                                    <span class="font-heading font-extrabold text-base sm:text-lg block <?= $isDefault ? 'text-theme-accent' : '' ?>"><?= $b['price'] ?> грн</span>
                                    <?php if ($b['old_price']): ?><span class="text-xs text-theme-muted line-through"><?= $b['old_price'] ?> грн</span><?php endif; ?>
                                    <?php if ($b['unit'] && count($bundles) > 1): ?><span class="block text-[11px] font-extrabold text-cro-save mt-0.5"><?= $b['unit'] ?> грн/шт</span><?php endif; ?>
                                </div>
                            </label>
                            <?php endforeach; ?>
                        </div>
                    </div>

                    <!-- Інші товари, додані до цього замовлення (зі сторінок інших товарів). Заповнюється з JS. -->
                    <div id="cart-box" class="hidden">
                        <label class="block text-xs font-bold uppercase tracking-wider text-theme-muted mb-2.5">Також у вашому замовленні:</label>
                        <div id="cart-lines" class="space-y-2.5"></div>
                    </div>

                    <!-- «Ви також дивились» — приховано редизайном (!hidden перекриває показ з JS). Щоб повернути — прибрати !hidden. -->
                    <div id="viewed-box" class="hidden !hidden">
                        <label class="block text-xs font-bold uppercase tracking-wider text-theme-muted mb-2.5">Ви також дивились:</label>
                        <div id="viewed-lines" class="space-y-2"></div>
                    </div>

                    <?php if ($allAddons): ?>
                    <!-- Додаткові товари: додаються до цього ж замовлення однією посилкою.
                         Видно ті, що прив'язані до будь-якого товару в замовленні (data-for). -->
                    <div id="addons-box" class="<?= $hasOwnAddons ? '' : 'hidden' ?>">
                        <label class="block text-xs font-bold uppercase tracking-wider text-theme-muted mb-2.5">Разом часто беруть:</label>
                        <div class="space-y-2.5">
                            <?php foreach ($allAddons as $a): ?>
                            <label data-for="<?= h(implode(' ', $a['for'])) ?>" class="addon-card <?= in_array($p['slug'], $a['for'], true) ? 'flex' : 'hidden' ?> items-center gap-3 p-3 rounded-xl border-2 border-dashed border-theme cursor-pointer transition-all hover:border-stone-400">
                                <input type="checkbox" name="addons[]" value="<?= h($a['id']) ?>" data-price="<?= $a['price'] ?>" data-label="<?= h($a['name']) ?>" class="w-5 h-5 shrink-0 accent-theme">
                                <button type="button" data-addon-view="<?= h($a['id']) ?>" aria-label="Детальніше: <?= h($a['name']) ?>" class="w-14 h-14 rounded-lg overflow-hidden bg-theme-subtle shrink-0 flex items-center justify-center text-2xl cursor-zoom-in">
                                    <?php if ($a['image']): ?><img src="<?= h(thumb_url($a['image'])) ?>" alt="" loading="lazy" class="w-full h-full object-cover"><?php else: ?>📦<?php endif; ?>
                                </button>
                                <div class="flex-1 min-w-0">
                                    <span class="font-heading font-bold text-sm block"><?= h($a['name']) ?></span>
                                    <?php if ($a['note'] !== ''): ?><span class="text-xs text-emerald-700 font-semibold block"><?= h($a['note']) ?></span><?php endif; ?>
                                    <button type="button" data-addon-view="<?= h($a['id']) ?>" class="text-xs font-semibold text-theme-accent underline underline-offset-2 cursor-pointer">Детальніше</button>
                                </div>
                                <div class="text-right shrink-0">
                                    <span class="font-heading font-extrabold text-base block">+<?= $a['price'] ?> грн</span>
                                    <?php if ($a['old_price'] > $a['price']): ?><span class="text-xs text-theme-muted line-through"><?= $a['old_price'] ?> грн</span><?php endif; ?>
                                </div>
                            </label>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <?php endif; ?>

                    <!-- Лише на десктопі ≥ 1024px -->
                    <div class="cro2-dtrust hidden lg:block">
                        <b>Замовляти безпечно</b>
                        <ul>
                            <?php foreach ($safePoints as $line): ?><li><?= h($line) ?></li><?php endforeach; ?>
                        </ul>
                    </div>
                  </div>

                  <div class="space-y-5 lg:sticky lg:top-[84px] lg:bg-[#faf8f3] lg:border lg:border-black/[.06] lg:rounded-[20px] lg:p-6">
                    <div class="space-y-3.5">
                        <label class="block text-xs font-bold uppercase tracking-wider text-theme-muted">
                            2. Ваші контактні дані для відправки:
                        </label>

                        <div>
                            <label for="customer-name" class="block text-xs font-semibold mb-1">Ваше ім'я та прізвище *</label>
                            <input type="text" id="customer-name" required placeholder="Наприклад: Олена Коваленко" autocomplete="name" class="<?= $fieldClass ?>">
                        </div>

                        <div>
                            <label for="customer-phone" class="block text-xs font-semibold mb-1">Номер телефону (Viber / Telegram) *</label>
                            <input type="tel" id="customer-phone" required placeholder="+38 (0__) ___-__-__" autocomplete="tel" class="<?= $fieldClass ?>">
                        </div>

                        <div>
                            <label for="customer-email" class="block text-xs font-semibold mb-1">Email <span class="font-normal text-theme-muted">(необов'язково — надішлемо підтвердження)</span></label>
                            <input type="email" id="customer-email" placeholder="olena@gmail.com" autocomplete="email" class="<?= $fieldClass ?>">
                        </div>

                        <!-- Пастка для ботів: людина це поле не бачить -->
                        <input type="text" id="website" name="website" tabindex="-1" autocomplete="off" aria-hidden="true" style="position:absolute;left:-9999px;width:1px;height:1px;opacity:0">

                        <div>
                            <label for="delivery-service" class="block text-xs font-semibold mb-1">Спосіб доставки</label>
                            <select id="delivery-service" class="<?= $fieldClass ?>">
                                <?php foreach ($cfg['delivery_options'] as $key => $label): ?>
                                <option value="<?= h($key) ?>"><?= h($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <?php $hint = ltrim($cfg[!empty($sel['free_shipping']) ? 'delivery_free_text' : 'delivery_paid_text'], '+ '); ?>
                            <p class="text-xs text-theme-muted mt-1"><span class="delivery-cost" data-sentence="1"><?= h(mb_strtoupper(mb_substr($hint, 0, 1)) . mb_substr($hint, 1)) ?></span></p>
                        </div>

                        <!-- Нова Пошта: місто і відділення з підказками -->
                        <div id="delivery-np" class="space-y-3.5">
                            <div class="relative">
                                <label for="np-city" class="block text-xs font-semibold mb-1">Місто *</label>
                                <input type="text" id="np-city" autocomplete="off" placeholder="Почніть вводити назву міста" class="<?= $fieldClass ?>">
                                <ul class="ac-list hidden absolute z-30 left-0 right-0 mt-1 max-h-64 overflow-y-auto bg-white text-stone-800 border border-stone-200 rounded-xl shadow-xl text-sm"></ul>
                            </div>
                            <div class="relative">
                                <label for="np-warehouse" class="block text-xs font-semibold mb-1">Відділення або поштомат *</label>
                                <input type="text" id="np-warehouse" autocomplete="off" disabled placeholder="Спершу оберіть місто" class="<?= $fieldClass ?>">
                                <ul class="ac-list hidden absolute z-30 left-0 right-0 mt-1 max-h-64 overflow-y-auto bg-white text-stone-800 border border-stone-200 rounded-xl shadow-xl text-sm"></ul>
                            </div>
                        </div>

                        <!-- Укрпошта: місто та індекс -->
                        <div id="delivery-up" class="hidden grid grid-cols-1 sm:grid-cols-3 gap-3.5">
                            <div class="sm:col-span-2">
                                <label for="up-city" class="block text-xs font-semibold mb-1">Населений пункт *</label>
                                <input type="text" id="up-city" placeholder="Наприклад: м. Вінниця" class="<?= $fieldClass ?>">
                            </div>
                            <div>
                                <label for="up-index" class="block text-xs font-semibold mb-1">Індекс відділення *</label>
                                <input type="text" id="up-index" inputmode="numeric" maxlength="5" placeholder="21000" class="<?= $fieldClass ?>">
                            </div>
                        </div>
                    </div>

                    <div id="form-error" class="hidden bg-red-50 border border-red-200 text-red-700 text-xs sm:text-sm p-3 rounded-xl font-medium">
                        Будь ласка, введіть ваше ім'я та коректний номер телефону, щоб менеджер міг зв'язатися з вами.
                    </div>

                    <div class="cro2-sum">
                        <div class="l">
                            До сплати на пошті
                            <small class="delivery-cost"><?= h($cfg[!empty($sel['free_shipping']) ? 'delivery_free_text' : 'delivery_paid_text']) ?></small>
                            <!-- Назва комплекту не показується, але JS її оновлює -->
                            <span id="summary-bundle-name" class="hidden"><?= h($sel['title']) ?></span>
                        </div>
                        <span id="summary-total-price" class="font-heading"><?= $sel['price'] ?> грн</span>
                    </div>

                    <!-- Текст кнопки оновлює JS разом із сумою (крім стану відправки) -->
                    <button type="submit" id="submit-btn" class="w-full disabled:opacity-60 disabled:cursor-wait bg-theme-accent hover:bg-theme-accent-hover text-white font-heading font-bold text-base sm:text-lg py-4 px-6 rounded-xl shadow-lg transition-all active:scale-[0.98] cursor-pointer">
                        Замовити за <?= $sel['price'] ?> грн<span class="block text-xs font-semibold opacity-90">оплата на пошті після огляду</span>
                    </button>

                    <label class="flex items-start gap-2.5 bg-theme-subtle border border-theme rounded-xl p-3 cursor-pointer">
                        <input type="checkbox" id="no-call" class="w-5 h-5 mt-0.5 shrink-0 accent-theme">
                        <span class="text-xs sm:text-sm">
                            <strong>Не телефонувати для підтвердження</strong>
                            <span class="block text-theme-muted">Відправимо одразу за вказаними даними, а номер ТТН надішлемо в SMS / Viber</span>
                        </span>
                    </label>

                    <p class="text-[11px] text-center text-theme-muted">
                        Натискаючи кнопку, ви погоджуєтеся на обробку персональних даних для оформлення доставки.
                    </p>
                  </div>
                </form>
            </div>
        </section>

        <?php if ($related): ?>
        <!-- 8. З ЦИМ ТОВАРОМ ТАКОЖ КУПУЮТЬ -->
        <section class="cv-auto py-10 px-4">
            <div class="max-w-5xl mx-auto">
                <h2 class="font-heading font-bold text-2xl sm:text-3xl text-center mb-6">З цим товаром також купують</h2>
                <div class="grid grid-cols-2 <?= count($related) >= 3 ? 'md:grid-cols-3' : '' ?> <?= count($related) >= 4 ? 'lg:grid-cols-4' : '' ?> gap-3 sm:gap-4 <?= count($related) < 3 ? 'max-w-xl mx-auto' : '' ?>">
                    <?php foreach ($related as $r):
                        $rb = $r['bundles'][0];
                        $rDiscount = discount_percent((int) $rb['price'], (int) ($rb['old_price'] ?? 0)); ?>
                    <div class="group bg-theme-card border border-theme rounded-2xl overflow-hidden shadow-sm hover:shadow-md hover:border-stone-400 transition-all flex flex-col">
                        <a href="<?= h(product_url($r)) ?>" class="relative aspect-square bg-theme-subtle overflow-hidden block">
                            <?php if (!empty($r['images'])): ?>
                                <img <?= img_src($r['images'][0], '(min-width: 1024px) 240px, (min-width: 768px) 31vw, 47vw') ?> alt="<?= h($r['name']) ?>" loading="lazy" class="w-full h-full object-cover group-hover:scale-105 transition-transform duration-300">
                            <?php else: ?>
                                <div class="w-full h-full flex items-center justify-center text-4xl">📦</div>
                            <?php endif; ?>
                            <?php if ($rDiscount): ?>
                                <span class="absolute top-2 left-2 bg-theme-accent text-white text-xs font-bold px-2 py-0.5 rounded-full shadow-sm">-<?= $rDiscount ?>%</span>
                            <?php endif; ?>
                        </a>
                        <div class="p-3 sm:p-4 flex flex-col gap-1 flex-1">
                            <a href="<?= h(product_url($r)) ?>" class="font-heading font-bold text-sm sm:text-base leading-snug hover:underline"><?= h($r['name']) ?></a>
                            <?php if (!empty($r['rating'])): ?>
                                <span class="text-xs text-theme-muted"><span class="text-amber-500">★</span> <?= h($r['rating']) ?><?= !empty($r['rating_count']) ? ' (' . h($r['rating_count']) . ')' : '' ?></span>
                            <?php endif; ?>
                            <span class="mt-auto pt-1 flex items-baseline gap-1.5 flex-wrap">
                                <span class="font-heading font-extrabold text-base sm:text-lg text-theme-accent whitespace-nowrap"><?= count($r['bundles']) > 1 ? 'від ' : '' ?><?= (int) $rb['price'] ?> грн</span>
                                <?php if ($rDiscount): ?><span class="text-xs text-theme-muted line-through whitespace-nowrap"><?= (int) $rb['old_price'] ?> грн</span><?php endif; ?>
                            </span>
                            <button type="button" data-add-to-order="<?= h($r['slug']) ?>"
                                    class="add-to-order mt-2 w-full rounded-xl border-2 border-theme-accent text-theme-accent font-heading font-bold text-xs sm:text-sm py-2 hover:bg-theme-accent hover:text-white transition-colors">
                                + Додати до замовлення
                            </button>
                            <a href="<?= h(product_url($r)) ?>" class="text-xs font-semibold text-theme-primary hover:underline text-center">Детальніше →</a>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </section>
        <?php endif; ?>

        <?php if (!empty($p['faq'])): ?>
        <!-- 9. FAQ -->
        <section class="cv-auto py-10 px-4">
            <div class="max-w-3xl mx-auto">
                <h2 class="font-heading font-bold text-2xl sm:text-3xl text-center mb-6">Відповіді на часті запитання</h2>
                <div class="space-y-3">
                    <?php foreach ($p['faq'] as $i => $f): ?>
                    <details class="group bg-theme-card border border-theme rounded-2xl p-4 sm:p-5 cursor-pointer" <?= $i === 0 ? 'open' : '' ?>>
                        <summary class="flex items-center justify-between gap-3 font-heading font-bold text-sm sm:text-base list-none">
                            <span><?= h($f['q']) ?></span>
                            <span class="transition-transform group-open:rotate-180 text-theme-muted">▼</span>
                        </summary>
                        <p class="text-xs sm:text-sm text-theme-muted mt-3 leading-relaxed"><?= fmt($f['a']) ?></p>
                    </details>
                    <?php endforeach; ?>
                </div>
            </div>
        </section>
        <?php endif; ?>
    </main>

    <footer class="bg-theme-subtle border-t border-theme py-8 px-4 text-center text-xs text-theme-muted">
        <div class="max-w-5xl mx-auto space-y-2">
            <p class="font-heading font-bold text-sm text-theme-main"><?= h($cfg['shop_name']) ?> — <?= h($cfg['shop_tagline']) ?></p>
            <?php foreach ($cfg['footer_lines'] as $line): ?><p><?= h($line) ?></p><?php endforeach; ?>
            <p class="pt-2">© <?= date('Y') ?> Всі права захищено.</p>
        </div>
    </footer>

    <!-- Липкі CTA: показуються, коли кнопка картки ціни поза екраном і форма не на екрані (JS додає .show) -->
    <div id="cro2-sticky" aria-hidden="true">
        <a href="#order-section" tabindex="-1" class="btn-cta-pulse">
            <span data-cro="sticky">Замовити <?= h($sel['short']) ?> · <?= $money($sel['price']) ?></span>
            <?php if ($heroDiscount): ?><span class="t">⏳ <span data-cd="all">00:00:00</span></span><?php endif; ?>
        </a>
    </div>
    <div id="cro2-dbar" aria-hidden="true">
        <div class="in">
            <?php if ($images): ?><img src="<?= h(thumb_url($images[0])) ?>" alt=""><?php endif; ?>
            <div class="nm"><?= h($p['name']) ?><small>✓ Оплата на пошті · відправка сьогодні</small></div>
            <?php if ($heroDiscount): ?><div class="tm">⏳ <span class="<?= $sel['off'] ? '' : 'hidden' ?>" data-cro="off">−<?= $sel['off'] ?>%</span> ще <span data-cd="all">00:00:00</span></div><?php endif; ?>
            <div class="pr"><span data-cro="price"><?= $money($sel['price']) ?></span><s data-cro="old"><?= $sel['old_price'] ? $money($sel['old_price']) : '' ?></s></div>
            <a href="#order-section" class="btn" data-cro="dbtn" tabindex="-1">Замовити <?= h($sel['short']) ?> →</a>
        </div>
    </div>

    <?php if ($images): ?>
    <!-- Перегляд фото на весь екран -->
    <div id="cro2-lb" role="dialog" aria-modal="true" aria-label="Перегляд фото">
        <button type="button" class="x" aria-label="Закрити">×</button>
        <button type="button" class="nav p" aria-label="Назад">‹</button>
        <img alt="">
        <button type="button" class="nav n" aria-label="Далі">›</button>
        <div class="c"></div>
    </div>
    <?php endif; ?>

    <?php if ($allAddons): ?>
    <!-- «Детальніше» про додатковий товар із блоку «Разом часто беруть». Вміст — з <template> нижче. -->
    <div id="addon-modal" role="dialog" aria-modal="true" aria-labelledby="addon-modal-title" class="fixed inset-0 z-50 hidden items-end sm:items-center justify-center sm:p-4 bg-black/60 backdrop-blur-xs">
        <div class="bg-white w-full sm:max-w-lg max-h-[92vh] sm:max-h-[88vh] rounded-t-2xl sm:rounded-2xl shadow-2xl flex flex-col overflow-hidden">
            <div class="flex items-start gap-3 p-4 border-b border-stone-100">
                <h3 id="addon-modal-title" class="flex-1 font-heading font-extrabold text-lg leading-snug"></h3>
                <button type="button" data-addon-close aria-label="Закрити" class="w-9 h-9 -mr-1 -mt-1 rounded-full hover:bg-stone-100 text-2xl leading-none text-stone-500 cursor-pointer">×</button>
            </div>
            <div id="addon-modal-body" class="overflow-y-auto p-4 space-y-4"></div>
            <div class="p-4 border-t border-stone-100 flex items-center gap-3">
                <div class="shrink-0">
                    <span id="addon-modal-price" class="font-heading font-extrabold text-xl block"></span>
                    <span id="addon-modal-old" class="text-xs text-theme-muted line-through"></span>
                </div>
                <button type="button" id="addon-modal-toggle" class="flex-1 font-heading font-bold py-3 px-4 rounded-xl transition-colors cursor-pointer"></button>
            </div>
        </div>
    </div>
    <?php foreach ($allAddons as $a): ?>
    <template id="addon-tpl-<?= h($a['id']) ?>" data-name="<?= h($a['name']) ?>" data-price="<?= $a['price'] ?>" data-old="<?= $a['old_price'] > $a['price'] ? $a['old_price'] : '' ?>">
        <?php if ($a['images']): ?>
        <div>
            <div class="aspect-square rounded-xl overflow-hidden bg-theme-subtle">
                <img data-addon-main src="<?= h(thumb_url($a['images'][0], 800)) ?>" alt="<?= h($a['name']) ?>" class="w-full h-full object-contain">
            </div>
            <?php if (count($a['images']) > 1): ?>
            <div class="flex gap-2 mt-2 overflow-x-auto">
                <?php foreach ($a['images'] as $i => $img): ?>
                <button type="button" data-addon-thumb="<?= h(thumb_url($img, 800)) ?>" aria-label="Фото <?= $i + 1 ?>" class="w-14 h-14 shrink-0 rounded-lg overflow-hidden border-2 <?= $i ? 'border-transparent' : 'border-theme-accent' ?> cursor-pointer">
                    <img src="<?= h(thumb_url($img)) ?>" alt="" loading="lazy" class="w-full h-full object-cover">
                </button>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </div>
        <?php endif; ?>
        <div>
            <span class="text-sm font-semibold"><?= h($a['bundle']) ?></span>
            <?php if ($a['note'] !== ''): ?><span class="text-sm text-emerald-700 font-semibold"> · <?= h($a['note']) ?></span><?php endif; ?>
        </div>
        <?php if ($a['subtitle'] !== ''): ?><p class="text-sm text-theme-muted leading-relaxed"><?= fmt($a['subtitle']) ?></p><?php endif; ?>
        <?php if ($a['chips']): ?>
        <div class="flex flex-wrap gap-1.5">
            <?php foreach ($a['chips'] as $c): ?><span class="text-xs font-semibold bg-theme-subtle rounded-full px-2.5 py-1"><?= h($c) ?></span><?php endforeach; ?>
        </div>
        <?php endif; ?>
        <?php if ($a['benefits']): ?>
        <ul class="space-y-2.5">
            <?php foreach ($a['benefits'] as $b): ?>
            <li class="flex gap-2.5 text-sm">
                <?php if (!empty($b['icon'])): ?><span class="text-lg leading-none shrink-0"><?= h($b['icon']) ?></span><?php endif; ?>
                <span><?php if (!empty($b['title'])): ?><b class="block"><?= h($b['title']) ?></b><?php endif; ?><span class="text-theme-muted"><?= fmt($b['text'] ?? '') ?></span></span>
            </li>
            <?php endforeach; ?>
        </ul>
        <?php endif; ?>
        <?php if ($a['specs']): ?>
        <dl class="text-sm divide-y divide-stone-100 border-y border-stone-100">
            <?php foreach ($a['specs'] as $s): ?>
            <div class="flex justify-between gap-4 py-2"><dt class="text-theme-muted"><?= h($s['name'] ?? '') ?></dt><dd class="font-semibold text-right"><?= h($s['value'] ?? '') ?></dd></div>
            <?php endforeach; ?>
        </dl>
        <?php endif; ?>
    </template>
    <?php endforeach; ?>
    <?php endif; ?>

    <!-- Вікно підтвердження замовлення -->
    <div id="success-modal" class="fixed inset-0 z-50 hidden items-center justify-center p-4 bg-black/60 backdrop-blur-xs">
        <div class="bg-white rounded-3xl max-w-md w-full p-6 sm:p-8 text-center shadow-2xl">
            <div class="w-16 h-16 bg-emerald-100 text-emerald-600 rounded-full flex items-center justify-center text-3xl mx-auto mb-4">✓</div>
            <h3 class="font-heading font-extrabold text-2xl text-stone-900 mb-2">Дякуємо за замовлення!</h3>
            <p class="text-sm text-stone-600 mb-4">
                Вашу заявку <strong id="modal-order-id" class="text-stone-900"></strong> успішно прийнято. <span id="modal-next-step">Менеджер зв'яжеться з вами протягом 10 хвилин для підтвердження деталей доставки.</span>
            </p>
            <div class="bg-stone-50 border border-stone-200 rounded-xl p-3.5 text-left text-xs space-y-1.5 mb-6">
                <div class="flex justify-between gap-3"><span class="text-stone-500">Отримувач:</span> <strong id="modal-name" class="text-stone-800 text-right"></strong></div>
                <div class="flex justify-between gap-3"><span class="text-stone-500">Телефон:</span> <strong id="modal-phone" class="text-stone-800 text-right"></strong></div>
                <div class="flex justify-between gap-3"><span class="text-stone-500">Комплект:</span> <strong id="modal-bundle" class="text-stone-800 text-right"></strong></div>
                <div class="flex justify-between gap-3"><span class="text-stone-500">До оплати:</span> <strong id="modal-total" class="text-red-700 font-bold text-right"></strong></div>
                <div id="modal-delivery" class="text-right text-stone-500"></div>
            </div>
            <button id="close-modal-btn" class="w-full bg-stone-900 hover:bg-stone-800 text-white font-heading font-bold py-3.5 rounded-xl transition-colors cursor-pointer">
                Повернутися на сайт
            </button>
        </div>
    </div>

    <script>
        const PRODUCT_SLUG = <?= json_encode($p['slug']) ?>;
        const ORDER_URL = <?= json_encode(base_url() . 'order.php') ?>;

        // 1. Таймер акції — до 23:59:59 сьогодні за часом пристрою. Один таймер оновлює всі [data-cd]:
        //    плитки h / m / s у смугах таймера і «hh:mm:ss» (all) у липких панелях. Запускається одразу, без очікування DOMContentLoaded.
        (() => {
            const cells = [...document.querySelectorAll('[data-cd]')];
            if (!cells.length) return;
            const pad = n => String(n).padStart(2, '0');
            const tick = () => {
                const now = new Date(), end = new Date(now);
                end.setHours(24, 0, 0, 0);
                const s = Math.max(0, Math.floor((end - now) / 1000));
                const t = { h: pad(Math.floor(s / 3600)), m: pad(Math.floor(s % 3600 / 60)), s: pad(s % 60) };
                t.all = `${t.h}:${t.m}:${t.s}`;
                cells.forEach(el => { el.textContent = t[el.dataset.cd]; });
            };
            tick();
            setInterval(tick, 1000);
        })();

        document.addEventListener('DOMContentLoaded', () => {

            // 2. Галерея фото: свайп, стрілки, мініатюри, точки
            const gallery = document.getElementById('gallery');
            if (gallery && gallery.children.length > 1) {
                const slides = gallery.children;
                const thumbs = document.querySelectorAll('.thumb');
                const dots = document.querySelectorAll('.gallery-dot');
                let current = 0;

                const goTo = (i) => {
                    i = (i + slides.length) % slides.length;
                    gallery.scrollTo({ left: i * gallery.clientWidth });
                };

                const setActive = (i) => {
                    if (i === current) return;
                    current = i;
                    thumbs.forEach((t, k) => {
                        t.classList.toggle('border-theme-accent', k === i);
                        t.classList.toggle('border-theme', k !== i);
                    });
                    dots.forEach((d, k) => {
                        d.classList.toggle('w-5', k === i);
                        d.classList.toggle('opacity-100', k === i);
                        d.classList.toggle('w-1.5', k !== i);
                        d.classList.toggle('opacity-60', k !== i);
                    });
                    // прокручуємо лише ряд мініатюр (не всю сторінку), щоб активна була видна
                    const t = thumbs[i];
                    if (t) t.parentElement.scrollTo({ left: t.offsetLeft - t.parentElement.offsetLeft - 40, behavior: 'smooth' });
                };

                gallery.addEventListener('scroll', () => {
                    setActive(Math.round(gallery.scrollLeft / gallery.clientWidth));
                }, { passive: true });

                thumbs.forEach(t => t.addEventListener('click', () => goTo(+t.dataset.index)));
                document.getElementById('gallery-prev').addEventListener('click', () => goTo(current - 1));
                document.getElementById('gallery-next').addEventListener('click', () => goTo(current + 1));
            }

            // 2а. Лайтбокс: фото — ті самі <img>, що в #gallery
            const lb = document.getElementById('cro2-lb');
            if (gallery && lb) {
                const srcs = [...gallery.querySelectorAll('img')].map(i => ({ src: i.getAttribute('src'), alt: i.alt }));
                const lbImg = lb.querySelector('img');
                let cur = 0;
                lb.querySelector('.p').hidden = lb.querySelector('.n').hidden = srcs.length < 2;
                const show = (i) => {
                    cur = (i + srcs.length) % srcs.length;
                    lbImg.src = srcs[cur].src;
                    lbImg.alt = srcs[cur].alt;
                    lb.querySelector('.c').textContent = `${cur + 1} / ${srcs.length}`;
                    if (!lb.classList.contains('on')) {
                        lb.classList.add('on');
                        document.documentElement.style.overflow = 'hidden'; // сторінка під лайтбоксом не прокручується
                        lb.querySelector('.x').focus();
                    }
                };
                const close = () => {
                    lb.classList.remove('on');
                    document.documentElement.style.overflow = '';
                };
                document.querySelectorAll('[data-lightbox]').forEach(b => b.addEventListener('click', () => show(+b.dataset.lightbox)));
                lb.querySelector('.x').addEventListener('click', close);
                lb.querySelector('.p').addEventListener('click', (e) => { e.stopPropagation(); show(cur - 1); });
                lb.querySelector('.n').addEventListener('click', (e) => { e.stopPropagation(); show(cur + 1); });
                lb.addEventListener('click', (e) => { if (e.target === lb) close(); });
                let sx = 0;
                lb.addEventListener('touchstart', (e) => { sx = e.touches[0].clientX; }, { passive: true });
                lb.addEventListener('touchend', (e) => {
                    const d = e.changedTouches[0].clientX - sx;
                    if (srcs.length > 1 && Math.abs(d) > 40) show(cur + (d < 0 ? 1 : -1));
                });
                document.addEventListener('keydown', (e) => {
                    if (!lb.classList.contains('on')) return;
                    if (e.key === 'Escape') close();
                    if (e.key === 'ArrowRight') show(cur + 1);
                    if (e.key === 'ArrowLeft') show(cur - 1);
                });

                // Клік по головній галереї — поточний слайд на весь екран. Свайп (зсув > 10px) кліком не вважається.
                let downX = null;
                gallery.addEventListener('pointerdown', (e) => { downX = e.clientX; });
                gallery.addEventListener('click', (e) => {
                    if (downX !== null && Math.abs(e.clientX - downX) > 10) return;
                    show(Math.round(gallery.scrollLeft / gallery.clientWidth));
                });
            }

            // 3. Вибір комплекту
            const bundleCards = document.querySelectorAll('.bundle-card');
            const summaryBundleName = document.getElementById('summary-bundle-name');
            const summaryTotalPrice = document.getElementById('summary-total-price');
            const DELIVERY_TEXT = <?= json_encode(['paid' => $cfg['delivery_paid_text'], 'free' => $cfg['delivery_free_text']], JSON_UNESCAPED_UNICODE) ?>;
            const deliveryText = (free) => free ? DELIVERY_TEXT.free : DELIVERY_TEXT.paid;

            // --- Спільне замовлення між сторінками товарів (зберігається в браузері) ---
            // cart = [{slug, bundle}]: товари, які людина додала. Товар поточної сторінки обирається радіокнопками,
            // а в cart потрапляє, щойно до замовлення додали щось іще (щоб на іншій сторінці він уже був у формі).
            const CATALOG = <?= json_encode($catalog, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
            const store = {
                get(key, fallback) { try { return JSON.parse(localStorage.getItem(key)) ?? fallback; } catch { return fallback; } },
                set(key, value) { try { localStorage.setItem(key, JSON.stringify(value)); } catch {} },
            };
            const CART_KEY = 'order_cart', VIEWED_KEY = 'viewed_products';
            let cart = (Array.isArray(store.get(CART_KEY, [])) ? store.get(CART_KEY, []) : [])
                .filter(l => l && CATALOG[l.slug] && CATALOG[l.slug].bundles[l.bundle]); // товар прибрали з сайту — викидаємо
            const saveCart = () => store.set(CART_KEY, cart);
            const otherLines = () => cart.filter(l => l.slug !== PRODUCT_SLUG);
            const selectedRadio = () => document.querySelector('input[name="bundle"]:checked');
            const upsertLine = (slug, bundle) => {
                const line = cart.find(l => l.slug === slug);
                line ? (line.bundle = bundle) : cart.push({ slug, bundle });
            };

            // Якщо цей товар уже є в замовленні — відновлюємо обраний комплект
            const ownLine = cart.find(l => l.slug === PRODUCT_SLUG);
            if (ownLine) {
                const radio = document.querySelector(`input[name="bundle"][value="${ownLine.bundle}"]`);
                if (radio) radio.checked = true;
            }
            // Переглянуті товари (для «Ви також дивились»)
            const viewed = (store.get(VIEWED_KEY, []) || []).filter(s => s !== PRODUCT_SLUG && CATALOG[s]);
            store.set(VIEWED_KEY, [PRODUCT_SLUG, ...viewed].slice(0, 6));

            // «Залишилось N шт.» — після замовлення цифра зменшується в цього покупця (у його браузері) на кількість
            // куплених штук. Іншим відвідувачам — як в адмінці. Не менше 1; текст без цифри не змінюється.
            const BOUGHT_KEY = 'stock_bought';
            const bought = store.get(BOUGHT_KEY, {}) || {};
            const applyStock = () => {
                const n = +bought[PRODUCT_SLUG] || 0;
                if (!n) return;
                document.querySelectorAll('[data-stock]').forEach(el => {
                    el.textContent = el.dataset.stock.replace(/\d+/, m => Math.max(1, +m - n));
                });
            };
            const rememberBought = (lines) => {
                lines.forEach(({ slug, bundle }) => {
                    const title = CATALOG[slug]?.bundles[bundle]?.title || '';
                    bought[slug] = (+bought[slug] || 0) + (parseInt(title, 10) || 1); // «2 шт. — …» → 2
                });
                store.set(BOUGHT_KEY, bought);
                applyStock();
            };
            applyStock();

            function addToOrder(slug) {
                if (selectedRadio()) upsertLine(PRODUCT_SLUG, Number(selectedRadio().value)); // поточний товар — теж у замовленні
                if (!cart.some(l => l.slug === slug)) cart.push({ slug, bundle: CATALOG[slug].default });
                saveCart();
                renderOrder();
            }
            function removeFromOrder(slug) {
                cart = cart.filter(l => l.slug !== slug);
                if (!otherLines().length) cart = []; // лишився тільки поточний товар — замовлення знову звичайне
                saveCart();
                renderOrder();
            }

            const el = (tag, className, text) => {
                const node = document.createElement(tag);
                if (className) node.className = className;
                if (text !== undefined) node.textContent = text;
                return node;
            };
            const thumb = (item, size) => {
                const box = el('div', `${size} rounded-lg overflow-hidden bg-theme-subtle shrink-0 flex items-center justify-center text-2xl`);
                if (item.image) {
                    const img = el('img', 'w-full h-full object-cover');
                    img.src = item.image; img.alt = ''; img.loading = 'lazy';
                    box.appendChild(img);
                } else box.textContent = '📦';
                return box;
            };

            function renderOrder() {
                const others = otherLines();

                // «Також у вашому замовленні»
                const linesBox = document.getElementById('cart-lines');
                linesBox.replaceChildren(...others.map(line => {
                    const item = CATALOG[line.slug];
                    const row = el('div', 'flex items-center gap-3 p-3 rounded-xl border-2 border-theme-accent bg-theme-accent-soft');
                    row.appendChild(thumb(item, 'w-14 h-14'));
                    const mid = el('div', 'flex-1 min-w-0 space-y-1');
                    const link = el('a', 'font-heading font-bold text-sm block hover:underline', item.name);
                    link.href = item.url;
                    mid.appendChild(link);
                    if (item.bundles.length > 1) {
                        const select = el('select', 'w-full text-xs border border-theme rounded-lg px-2 py-1 bg-white');
                        item.bundles.forEach((b, i) => {
                            const opt = el('option', '', b.title); // ціна — праворуч у рядку
                            opt.value = i; opt.selected = i === line.bundle;
                            select.appendChild(opt);
                        });
                        select.addEventListener('change', () => { line.bundle = Number(select.value); saveCart(); renderOrder(); });
                        mid.appendChild(select);
                    } else mid.appendChild(el('span', 'text-xs text-theme-muted block', item.bundles[0].title));
                    row.appendChild(mid);
                    const right = el('div', 'text-right shrink-0');
                    right.appendChild(el('span', 'font-heading font-extrabold text-base block', `${item.bundles[line.bundle].price} грн`));
                    const remove = el('button', 'text-xs text-theme-muted hover:text-theme-accent underline', 'Прибрати');
                    remove.type = 'button';
                    remove.addEventListener('click', () => removeFromOrder(line.slug));
                    right.appendChild(remove);
                    row.appendChild(right);
                    return row;
                }));
                document.getElementById('cart-box').classList.toggle('hidden', !others.length);

                // «Ви також дивились» — переглянуті, але ще не додані (до 2)
                const suggestions = viewed.filter(s => !cart.some(l => l.slug === s)).slice(0, 2);
                document.getElementById('viewed-lines').replaceChildren(...suggestions.map(slug => {
                    const item = CATALOG[slug];
                    const row = el('div', 'flex items-center gap-3 p-2.5 rounded-xl border border-dashed border-theme');
                    row.appendChild(thumb(item, 'w-10 h-10'));
                    const mid = el('div', 'flex-1 min-w-0');
                    const link = el('a', 'font-semibold text-sm block truncate hover:underline', item.name);
                    link.href = item.url;
                    mid.appendChild(link);
                    const b = item.bundles[item.default];
                    mid.appendChild(el('span', 'text-xs text-theme-muted', `${b.title} — ${b.price} грн`));
                    row.appendChild(mid);
                    const add = el('button', 'shrink-0 rounded-lg border-2 border-theme-accent text-theme-accent font-bold text-xs px-3 py-1.5 hover:bg-theme-accent hover:text-white transition-colors', '+ Додати');
                    add.type = 'button';
                    add.addEventListener('click', () => addToOrder(slug));
                    row.appendChild(add);
                    return row;
                }));
                document.getElementById('viewed-box').classList.toggle('hidden', !suggestions.length);

                // Додаткові товари — від усіх товарів замовлення
                const slugs = [PRODUCT_SLUG, ...others.map(l => l.slug)];
                let anyAddon = false;
                document.querySelectorAll('.addon-card').forEach(card => {
                    const visible = card.dataset.for.split(' ').some(s => slugs.includes(s));
                    anyAddon ||= visible;
                    card.classList.toggle('hidden', !visible);
                    card.classList.toggle('flex', visible);
                    const box = card.querySelector('input');
                    if (!visible && box.checked) { box.checked = false; box.dispatchEvent(new Event('change')); }
                });
                document.getElementById('addons-box')?.classList.toggle('hidden', !anyAddon);

                // Кнопки «+ Додати до замовлення» у «Також купують»
                document.querySelectorAll('[data-add-to-order]').forEach(btn => {
                    const added = cart.some(l => l.slug === btn.dataset.addToOrder);
                    btn.textContent = added ? '✓ У замовленні' : '+ Додати до замовлення';
                    btn.classList.toggle('bg-theme-accent', added);
                    btn.classList.toggle('text-white', added);
                    btn.classList.toggle('text-theme-accent', !added);
                });

                // Лічильник у шапці
                const count = document.getElementById('order-count');
                count.textContent = `🛍 ${others.length + 1} у замовленні`;
                count.classList.toggle('hidden', !others.length);
                count.classList.toggle('inline-flex', !!others.length);

                updateBundleSelection();
            }

            document.querySelectorAll('[data-add-to-order]').forEach(btn => btn.addEventListener('click', () => {
                const slug = btn.dataset.addToOrder;
                cart.some(l => l.slug === slug) ? removeFromOrder(slug) : addToOrder(slug); // повторне натискання — прибрати
            }));

            // --- Картка ціни, липкі панелі і кнопка відправки: дані беруться з data-* обраної радіокнопки ---
            const submitBtn = document.getElementById('submit-btn');
            const money = n => String(n).replace(/\B(?=(\d{3})+(?!\d))/g, ' ') + ' грн'; // 1080 → «1 080 грн»
            const setText = (key, text) => document.querySelectorAll(`[data-cro="${key}"]`).forEach(el => { el.textContent = text; });
            let lastTotal = 0;

            function renderPriceCard(radio) {
                const d = radio.dataset, price = Number(d.price), old = Number(d.oldPrice);
                setText('price', money(price));
                setText('old', old ? money(old) : '');
                setText('save', d.save);
                setText('off', `−${d.off}%`);
                document.querySelectorAll('[data-cro="off"]').forEach(el => el.classList.toggle('hidden', !Number(d.off)));
                document.querySelector('[data-cro="save"]')?.classList.toggle('hidden', !d.save);
                setText('cta', `Замовити ${d.short} за ${money(price)}`);
                setText('sticky', `Замовити ${d.short} · ${money(price)}`);
                setText('dbtn', `Замовити ${d.short} →`);
                document.querySelectorAll('[data-pick]').forEach(b => {
                    const on = b.dataset.pick === radio.value;
                    b.classList.toggle('on', on);
                    b.setAttribute('aria-pressed', on);
                });
            }
            // Сума на кнопці; під час відправки (disabled) текст «Надсилаємо…» не чіпаємо
            function renderSubmit() {
                if (submitBtn.disabled) return;
                const sub = el('span', 'block text-xs font-semibold opacity-90', 'оплата на пошті після огляду');
                submitBtn.replaceChildren(`Замовити за ${lastTotal} грн`, sub);
            }
            // Кнопки комплектів у картці — це просто інший спосіб обрати radio у формі
            document.querySelectorAll('[data-pick]').forEach(b => b.addEventListener('click', () => {
                const radio = document.querySelector(`input[name="bundle"][value="${b.dataset.pick}"]`);
                if (radio && !radio.checked) {
                    radio.checked = true;
                    radio.dispatchEvent(new Event('change', { bubbles: true }));
                }
            }));

            function updateBundleSelection() {
                bundleCards.forEach(card => {
                    const radio = card.querySelector('input[type="radio"]');
                    const selected = radio.checked;
                    card.classList.toggle('border-theme-accent', selected);
                    card.classList.toggle('bg-theme-accent-soft', selected);
                    card.classList.toggle('shadow-xs', selected);
                    card.classList.toggle('border-theme', !selected);
                    if (selected) {
                        // підсумок = комплект + інші товари замовлення + відмічені додаткові товари
                        const others = otherLines().map(l => ({ item: CATALOG[l.slug], b: CATALOG[l.slug].bundles[l.bundle] }));
                        const addons = [...document.querySelectorAll('.addon-card:not(.hidden) input[name="addons[]"]:checked')];
                        const own = others.length ? `${CATALOG[PRODUCT_SLUG]?.name ?? ''}: ${radio.dataset.label}` : radio.dataset.label;
                        summaryBundleName.textContent = [own, ...others.map(o => `${o.item.name}: ${o.b.title}`), ...addons.map(a => a.dataset.label)].join(' + ');
                        const total = Number(radio.dataset.price) + others.reduce((s, o) => s + o.b.price, 0) + addons.reduce((s, a) => s + Number(a.dataset.price), 0);
                        summaryTotalPrice.textContent = `${total} грн`;
                        lastTotal = total;
                        renderSubmit();
                        renderPriceCard(radio);
                        // посилка одна: безкоштовна доставка хоч одного комплекту діє на все замовлення
                        const free = radio.dataset.freeShipping === '1' || others.some(o => o.b.free);
                        document.querySelectorAll('.delivery-cost').forEach(el => {
                            let text = deliveryText(free);
                            if (el.dataset.sentence) { // окремим реченням: без «+» і з великої літери
                                text = text.replace(/^[+\s]+/, '');
                                text = text.charAt(0).toUpperCase() + text.slice(1);
                            }
                            el.textContent = text;
                        });
                    }
                });
            }
            document.querySelectorAll('input[name="bundle"]').forEach(r => r.addEventListener('change', () => {
                if (otherLines().length) { upsertLine(PRODUCT_SLUG, Number(r.value)); saveCart(); } // запам'ятати комплект у спільному замовленні
                updateBundleSelection();
            }));
            document.querySelectorAll('.addon-card').forEach(card => {
                const box = card.querySelector('input');
                box.addEventListener('change', () => {
                    card.classList.toggle('border-solid', box.checked);
                    card.classList.toggle('border-dashed', !box.checked);
                    card.classList.toggle('border-theme-accent', box.checked);
                    card.classList.toggle('bg-theme-accent-soft', box.checked);
                    card.classList.toggle('border-theme', !box.checked);
                    updateBundleSelection();
                });
            });

            // 3а. «Детальніше» про додатковий товар: вікно з фото, описом і кнопкою, що ставить/знімає галочку
            const addonModal = document.getElementById('addon-modal');
            if (addonModal) {
                const body = document.getElementById('addon-modal-body');
                const toggle = document.getElementById('addon-modal-toggle');
                let box = null, opener = null;
                const paintToggle = () => {
                    toggle.textContent = box.checked ? '✓ Додано — прибрати' : 'Додати до замовлення';
                    toggle.className = 'flex-1 font-heading font-bold py-3 px-4 rounded-xl transition-colors cursor-pointer '
                        + (box.checked ? 'bg-stone-100 hover:bg-stone-200 text-stone-800' : 'bg-stone-900 hover:bg-stone-800 text-white');
                };
                const closeAddon = () => {
                    addonModal.classList.replace('flex', 'hidden');
                    document.documentElement.style.overflow = '';
                    opener?.focus();
                };
                document.querySelectorAll('[data-addon-view]').forEach(btn => btn.addEventListener('click', (e) => {
                    e.preventDefault(); // кнопка всередині <label> — не перемикати галочку
                    e.stopPropagation();
                    const tpl = document.getElementById('addon-tpl-' + btn.dataset.addonView);
                    if (!tpl) return;
                    opener = btn;
                    box = btn.closest('.addon-card').querySelector('input');
                    document.getElementById('addon-modal-title').textContent = tpl.dataset.name;
                    document.getElementById('addon-modal-price').textContent = '+' + tpl.dataset.price + ' грн';
                    document.getElementById('addon-modal-old').textContent = tpl.dataset.old ? tpl.dataset.old + ' грн' : '';
                    body.replaceChildren(tpl.content.cloneNode(true));
                    body.scrollTop = 0;
                    paintToggle();
                    addonModal.classList.replace('hidden', 'flex');
                    document.documentElement.style.overflow = 'hidden';
                    addonModal.querySelector('[data-addon-close]').focus();
                }));
                body.addEventListener('click', (e) => {
                    const th = e.target.closest('[data-addon-thumb]');
                    if (!th) return;
                    body.querySelector('[data-addon-main]').src = th.dataset.addonThumb;
                    body.querySelectorAll('[data-addon-thumb]').forEach(t => {
                        t.classList.toggle('border-theme-accent', t === th);
                        t.classList.toggle('border-transparent', t !== th);
                    });
                });
                toggle.addEventListener('click', () => {
                    box.checked = !box.checked;
                    box.dispatchEvent(new Event('change'));
                    paintToggle();
                    if (box.checked) closeAddon(); // додали — повертаємо до форми
                });
                addonModal.querySelector('[data-addon-close]').addEventListener('click', closeAddon);
                addonModal.addEventListener('click', (e) => { if (e.target === addonModal) closeAddon(); });
                document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && addonModal.classList.contains('flex')) closeAddon(); });
            }
            renderOrder(); // відновити спільне замовлення з минулих сторінок

            // 4. Маска телефону
            const phoneInput = document.getElementById('customer-phone');
            phoneInput.addEventListener('input', (e) => {
                let value = e.target.value.replace(/\D/g, '');
                if (value.startsWith('38')) value = value.slice(2);
                if (value.length > 10) value = value.slice(0, 10);

                // Роздільник додається лише перед наступною цифрою: інакше Backspace стирає «-» або «) »,
                // а маска одразу дописує його знову, і видалити цифру неможливо.
                let formatted = '+38 ';
                if (value.length > 0) formatted += '(' + value.substring(0, 3);
                if (value.length > 3) formatted += ') ' + value.substring(3, 6);
                if (value.length > 6) formatted += '-' + value.substring(6, 8);
                if (value.length > 8) formatted += '-' + value.substring(8, 10);

                e.target.value = value.length > 0 ? formatted : '';
            });

            // 5. Доставка: перемикання НП / Укрпошта і підказки міст та відділень НП
            const NP_URL = <?= json_encode(base_url() . 'np.php') ?>;
            const deliverySelect = document.getElementById('delivery-service');
            const npBox = document.getElementById('delivery-np');
            const upBox = document.getElementById('delivery-up');
            const npCity = document.getElementById('np-city');
            const npWarehouse = document.getElementById('np-warehouse');
            const npState = { cityRef: '', warehouseRef: '', apiDown: false };

            function updateDeliveryFields() {
                const isNp = deliverySelect.value === 'np';
                npBox.classList.toggle('hidden', !isNp);
                upBox.classList.toggle('hidden', isNp);
            }
            deliverySelect.addEventListener('change', updateDeliveryFields);

            // Простий автокомпліт: поле + випадаючий список під ним
            function autocomplete(input, load, onPick, minChars) {
                const list = input.parentElement.querySelector('.ac-list');
                let timer, items = [], active = -1, requestId = 0;

                const close = () => { list.classList.add('hidden'); active = -1; };
                const render = (message) => {
                    list.innerHTML = '';
                    if (message) {
                        list.innerHTML = `<li class="px-4 py-3 text-stone-500">${message}</li>`;
                    }
                    items.forEach((it, i) => {
                        const li = document.createElement('li');
                        li.textContent = it.label;
                        li.className = 'px-4 py-2.5 cursor-pointer border-b border-stone-100 last:border-0 hover:bg-stone-100' + (i === active ? ' bg-stone-100' : '');
                        li.addEventListener('mousedown', (e) => { e.preventDefault(); pick(i); });
                        list.appendChild(li);
                    });
                    list.classList.toggle('hidden', !message && !items.length);
                };
                const pick = (i) => {
                    input.value = items[i].label;
                    close();
                    onPick(items[i]);
                };
                const search = () => {
                    const q = input.value.trim();
                    if (q.length < minChars) { items = []; close(); return; }
                    const id = ++requestId;
                    load(q).then(res => {
                        if (id !== requestId) return; // відповідь на застарілий запит
                        items = res.items || [];
                        active = -1;
                        render(res.ok ? (items.length ? '' : 'Нічого не знайдено') : '');
                    });
                };

                input.addEventListener('input', () => {
                    onPick(null);
                    clearTimeout(timer);
                    timer = setTimeout(search, 250);
                });
                input.addEventListener('focus', () => { if (input.value.length >= minChars || minChars === 0) search(); });
                input.addEventListener('blur', () => setTimeout(close, 150));
                input.addEventListener('keydown', (e) => {
                    if (list.classList.contains('hidden') || !items.length) return;
                    if (e.key === 'ArrowDown') { active = Math.min(active + 1, items.length - 1); render(); e.preventDefault(); }
                    if (e.key === 'ArrowUp') { active = Math.max(active - 1, 0); render(); e.preventDefault(); }
                    if (e.key === 'Enter') { pick(active >= 0 ? active : 0); e.preventDefault(); }
                    if (e.key === 'Escape') close();
                });
            }

            // Запит до np.php. Якщо API НП не відповідає — дозволяємо ввести адресу вручну.
            const npFetch = (params) => fetch(NP_URL + '?' + new URLSearchParams(params))
                .then(r => r.json())
                .catch(() => ({ ok: false, items: [] }))
                .then(res => {
                    npState.apiDown = !res.ok;
                    if (npState.apiDown) {
                        npWarehouse.disabled = false;
                        npWarehouse.placeholder = 'Номер відділення та адреса';
                    }
                    return res;
                });

            autocomplete(npCity, q => npFetch({ action: 'cities', q }), (item) => {
                npState.cityRef = item ? item.ref : '';
                npState.warehouseRef = '';
                npWarehouse.value = '';
                npWarehouse.disabled = !item && !npState.apiDown;
                npWarehouse.placeholder = item ? 'Номер або вулиця, напр. 25' : 'Спершу оберіть місто';
                if (item) npWarehouse.focus();
            }, 2);

            autocomplete(npWarehouse, q => npState.cityRef
                ? npFetch({ action: 'warehouses', city: npState.cityRef, q })
                : Promise.resolve({ ok: true, items: [] }), (item) => {
                npState.warehouseRef = item ? item.ref : '';
            }, 0);

            // 6. Відправка замовлення
            const checkoutForm = document.getElementById('checkout-form');
            const formError = document.getElementById('form-error');
            const successModal = document.getElementById('success-modal');
            const defaultFormError = formError.textContent.trim();

            // Meta Pixel (якщо ID вказано в Адмінка → Налаштування; інакше fbq немає і нічого не відбувається)
            const pixel = (...args) => window.fbq && window.fbq(...args);
            const pixelItem = ({ slug, bundle }) => ({
                id: CATALOG[slug]?.id || slug,
                quantity: parseInt(CATALOG[slug]?.bundles[bundle]?.title, 10) || 1, // «2 шт. — …» → 2
            });
            // Почали оформлення — перший дотик до форми замовлення (раз за відвідування сторінки)
            checkoutForm.addEventListener('focusin', () => {
                const r = document.querySelector('input[name="bundle"]:checked');
                pixel('track', 'InitiateCheckout', { content_ids: [CATALOG[PRODUCT_SLUG]?.id], content_type: 'product', value: +(r?.dataset.price || 0), currency: 'UAH' });
            }, { once: true });

            function showFormError(message) {
                formError.textContent = message || defaultFormError;
                formError.classList.remove('hidden');
            }

            checkoutForm.addEventListener('submit', async (e) => {
                e.preventDefault();
                if (submitBtn.disabled) return;

                const nameVal = document.getElementById('customer-name').value.trim();
                const phoneVal = phoneInput.value.trim();
                const emailVal = document.getElementById('customer-email').value.trim();

                if (nameVal.length < 2 || phoneVal.replace(/\D/g, '').length < 10) {
                    showFormError();
                    return;
                }
                if (emailVal && !/^\S+@\S+\.\S+$/.test(emailVal)) {
                    showFormError('Перевірте email або залиште поле порожнім.');
                    return;
                }

                const delivery = deliverySelect.value;
                let city, point;
                if (delivery === 'np') {
                    city = npCity.value.trim();
                    point = npWarehouse.value.trim();
                    // якщо API НП недоступне — приймаємо введене вручну
                    if (!npState.apiDown && !npState.cityRef) { showFormError('Оберіть місто зі списку підказок.'); npCity.focus(); return; }
                    if (!npState.apiDown && !npState.warehouseRef) { showFormError('Оберіть відділення або поштомат зі списку.'); npWarehouse.focus(); return; }
                    if (!city || !point) { showFormError('Вкажіть місто та відділення Нової Пошти.'); return; }
                } else {
                    city = document.getElementById('up-city').value.trim();
                    point = document.getElementById('up-index').value.trim();
                    if (city.length < 2) { showFormError('Вкажіть населений пункт.'); return; }
                    if (!/^\d{5}$/.test(point)) { showFormError('Індекс Укрпошти — це 5 цифр.'); return; }
                }
                formError.classList.add('hidden');

                const selectedRadio = document.querySelector('input[name="bundle"]:checked');
                submitBtn.disabled = true;
                submitBtn.textContent = 'Надсилаємо…';

                try {
                    const res = await fetch(ORDER_URL, {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({
                            product: PRODUCT_SLUG,
                            bundle: selectedRadio.value,
                            name: nameVal,
                            phone: phoneVal,
                            email: emailVal,
                            delivery,
                            city,
                            point,
                            np_city_ref: delivery === 'np' ? npState.cityRef : '',
                            np_warehouse_ref: delivery === 'np' ? npState.warehouseRef : '',
                            no_call: document.getElementById('no-call').checked,
                            addons: [...document.querySelectorAll('.addon-card:not(.hidden) input[name="addons[]"]:checked')].map(a => a.value),
                            extra: otherLines().map(l => ({ product: l.slug, bundle: l.bundle })), // товари з інших сторінок
                            website: document.getElementById('website').value,
                            elapsed: Math.round(performance.now() / 1000), // секунд від відкриття сторінки — пастка для ботів
                        }),
                    });
                    const data = await res.json().catch(() => ({}));
                    if (!res.ok || !data.ok) {
                        showFormError(data.error || 'Не вдалося надіслати замовлення. Спробуйте ще раз.');
                        return;
                    }

                    document.getElementById('modal-order-id').textContent = data.order_id;
                    document.getElementById('modal-next-step').textContent = document.getElementById('no-call').checked
                        ? 'Дзвонити не будемо — відправимо замовлення найближчим часом, а номер ТТН надішлемо в SMS / Viber.'
                        : "Менеджер зв'яжеться з вами протягом 10 хвилин для підтвердження деталей доставки.";
                    document.getElementById('modal-name').textContent = nameVal;
                    document.getElementById('modal-phone').textContent = phoneVal;
                    document.getElementById('modal-bundle').textContent = data.bundle;
                    document.getElementById('modal-total').textContent = data.price + ' грн';
                    document.getElementById('modal-delivery').textContent = deliveryText(data.free_shipping);
                    successModal.classList.replace('hidden', 'flex');

                    // До очищення форми й кошика: цей товар з обраним комплектом + товари з інших сторінок
                    const orderLines = [{ slug: PRODUCT_SLUG, bundle: +selectedRadio.value }, ...otherLines()];
                    rememberBought(orderLines);

                    // Покупка для Meta: сума з відповіді сервера (з додатковими товарами); eventID — номер замовлення
                    const contents = [...orderLines.map(pixelItem),
                        ...[...document.querySelectorAll('.addon-card:not(.hidden) input[name="addons[]"]:checked')].map(a => ({ id: a.value, quantity: 1 }))];
                    pixel('track', 'Purchase', {
                        value: +data.price, currency: 'UAH', content_type: 'product',
                        content_ids: contents.map(c => c.id), contents, num_items: contents.reduce((n, c) => n + c.quantity, 0),
                    }, { eventID: 'order-' + String(data.order_id).replace(/\D/g, '') });

                    checkoutForm.reset();
                    document.querySelectorAll('input[name="addons[]"]').forEach(a => a.dispatchEvent(new Event('change')));
                    cart = []; // замовлення оформлено — спільний кошик очищаємо
                    saveCart();
                    renderOrder();
                    updateDeliveryFields();
                    Object.assign(npState, { cityRef: '', warehouseRef: '' });
                    npWarehouse.disabled = true;
                    npWarehouse.placeholder = 'Спершу оберіть місто';
                } catch (err) {
                    showFormError("Немає зв'язку із сервером. Перевірте інтернет і спробуйте ще раз.");
                } finally {
                    submitBtn.disabled = false;
                    renderSubmit(); // «Замовити за … грн» з актуальною сумою
                }
            });

            document.getElementById('close-modal-btn').addEventListener('click', () => {
                successModal.classList.replace('flex', 'hidden');
            });

            // 7. Липкі CTA (плаваюча кнопка на мобільному, панель зверху на десктопі):
            //    видно, коли кнопка картки ціни поза екраном І форма замовлення не на екрані
            const stickies = [document.getElementById('cro2-sticky'), document.getElementById('cro2-dbar')];
            let ctaVisible = true, formVisible = false;
            const updateSticky = () => stickies.forEach(s => {
                const show = !ctaVisible && !formVisible;
                s.classList.toggle('show', show);
                s.setAttribute('aria-hidden', !show);
                s.querySelectorAll('a').forEach(a => { a.tabIndex = show ? 0 : -1; });
            });
            new IntersectionObserver((e) => { ctaVisible = e[0].isIntersecting; updateSticky(); }).observe(document.getElementById('cro-cta'));
            new IntersectionObserver((e) => { formVisible = e[0].isIntersecting; updateSticky(); }, { threshold: 0.05 }).observe(document.getElementById('order-section'));
        });
    </script>
</body>
</html>
