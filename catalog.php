<?php
// Головна сторінка — каталог активних товарів. Підключається з index.php, коли адреса без товару (/).
// Окремо не відкривається: потрібні $cfg і $active з index.php.

if (!isset($active, $cfg)) {
    http_response_code(404);
    exit;
}

$items = array_values(array_filter($active, fn($p) => !empty($p['bundles'])));
$title = $cfg['shop_name'] . ' — ' . $cfg['shop_tagline'];
$description = 'Каталог товарів ' . $cfg['shop_name'] . '. Оплата на пошті, огляд перед оплатою, відправка в день замовлення.';
$canonical = absolute_url(base_url());
$shareImage = null;
foreach ($items as $it) {
    if (!empty($it['images'])) {
        $shareImage = share_image($it['images']);
        break;
    }
}
$money = fn(int $n): string => number_format($n, 0, ',', ' ') . ' грн';
// Ті самі обіцянки, що й на сторінках товарів (блок «Замовляти безпечно»)
$promises = [
    ['💵', 'Без передоплати', 'Оплата на пошті при отриманні'],
    ['📦', 'Огляд перед оплатою', 'Перевірте товар у відділенні'],
    ['🚚', 'Відправка сьогодні', 'В день замовлення Новою поштою'],
];
?><!DOCTYPE html>
<html lang="uk" class="scroll-smooth">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= h($title) ?></title>
    <meta name="description" content="<?= h($description) ?>">
    <link rel="canonical" href="<?= h($canonical) ?>">
    <?= search_console_tag() ?>
    <?= meta_pixel_tags() ?>
    <?= favicon_tags() ?>

    <meta property="og:type" content="website">
    <meta property="og:locale" content="uk_UA">
    <meta property="og:site_name" content="<?= h($cfg['shop_name']) ?>">
    <meta property="og:title" content="<?= h($title) ?>">
    <meta property="og:description" content="<?= h($description) ?>">
    <meta property="og:url" content="<?= h($canonical) ?>">
    <?php if ($shareImage): ?>
    <meta property="og:image" content="<?= h(absolute_url(image_url($shareImage))) ?>">
    <meta name="twitter:card" content="summary_large_image">
    <?php endif; ?>

    <!-- Назва сайту й логотип для результатів Google (лише на головній — так радить Google) -->
    <script type="application/ld+json">
<?= json_encode([
    '@context' => 'https://schema.org',
    '@graph'   => [
        ['@type' => 'WebSite', '@id' => $canonical . '#website', 'name' => $cfg['shop_name'], 'url' => $canonical],
        ['@type' => 'Organization', '@id' => $canonical . '#org', 'name' => $cfg['shop_name'], 'url' => $canonical,
         'logo' => absolute_url(base_url() . 'assets/favicon-default-192.png')],
    ],
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) ?>

    </script>

    <?= font_tags() ?>

    <?= stylesheet_tag(inline: true) ?>
</head>
<body class="storefront antialiased selection:bg-amber-200 selection:text-stone-900 min-h-screen flex flex-col">

    <header class="sticky top-0 z-30 border-b border-theme bg-white/90 backdrop-blur-md">
        <div class="max-w-6xl mx-auto px-4 py-3 flex items-center justify-between gap-4">
            <a href="<?= h(base_url()) ?>" class="flex items-center gap-2">
                <div class="w-9 h-9 rounded-xl bg-theme-primary text-white flex items-center justify-center font-heading font-bold text-lg shadow-sm">
                    <?= h($cfg['shop_logo']) ?>
                </div>
                <div>
                    <span class="font-heading font-bold text-base sm:text-lg tracking-tight block leading-none"><?= h($cfg['shop_name']) ?></span>
                    <span class="text-[11px] text-theme-muted block mt-0.5"><?= h($cfg['shop_tagline']) ?></span>
                </div>
            </a>
            <div class="hidden sm:flex items-center gap-1.5 text-xs font-semibold text-emerald-800 bg-emerald-50 border border-emerald-200 px-3 py-1.5 rounded-full">
                💵 Оплата при отриманні
            </div>
        </div>
    </header>

    <main class="flex-1">
        <!-- Перший екран -->
        <section class="px-4 pt-5 sm:pt-8">
            <div class="max-w-6xl mx-auto relative overflow-hidden rounded-3xl bg-theme-primary text-white px-6 py-9 sm:px-12 sm:py-14">
                <div class="absolute -top-24 -right-16 w-72 h-72 rounded-full bg-white/10 blur-2xl" aria-hidden="true"></div>
                <div class="absolute -bottom-28 right-24 w-64 h-64 rounded-full bg-amber-300/20 blur-3xl" aria-hidden="true"></div>
                <div class="relative max-w-2xl">
                    <span class="inline-block text-[11px] sm:text-xs font-bold uppercase tracking-widest bg-white/15 rounded-full px-3 py-1 mb-4">
                        <?= count($items) ?> <?= count($items) % 10 === 1 && count($items) % 100 !== 11 ? 'товар' : (in_array(count($items) % 10, [2, 3, 4], true) && !in_array(count($items) % 100, [12, 13, 14], true) ? 'товари' : 'товарів') ?> у наявності
                    </span>
                    <h1 class="font-heading font-extrabold text-3xl sm:text-5xl leading-[1.1] tracking-tight">Корисні товари для вашого дому</h1>
                    <p class="text-white/80 text-sm sm:text-lg mt-3 sm:mt-4 leading-relaxed">Обирайте без ризику: замовлення без передоплати, а перед оплатою товар можна оглянути у відділенні.</p>
                    <a href="#catalog" class="inline-flex items-center gap-2 mt-6 bg-white text-stone-900 font-heading font-bold text-sm sm:text-base px-5 py-3 rounded-xl shadow-lg hover:bg-amber-50 transition-colors">
                        Дивитися товари <span aria-hidden="true">↓</span>
                    </a>
                </div>
            </div>
        </section>

        <!-- Обіцянки -->
        <section class="px-4 mt-4 sm:mt-6">
            <div class="max-w-6xl mx-auto grid grid-cols-3 gap-2 sm:gap-4">
                <?php foreach ($promises as [$icon, $head, $text]): ?>
                <div class="bg-theme-card border border-theme rounded-2xl p-3 sm:p-5 flex flex-col sm:flex-row items-center sm:items-start gap-1.5 sm:gap-3 text-center sm:text-left">
                    <span class="text-2xl sm:text-3xl leading-none"><?= $icon ?></span>
                    <span>
                        <b class="font-heading text-xs sm:text-base block leading-tight"><?= h($head) ?></b>
                        <span class="hidden sm:block text-sm text-theme-muted mt-0.5"><?= h($text) ?></span>
                    </span>
                </div>
                <?php endforeach; ?>
            </div>
        </section>

        <!-- Каталог -->
        <section id="catalog" class="px-4 py-10 sm:py-14 scroll-mt-20">
            <div class="max-w-6xl mx-auto">
                <div class="flex items-end justify-between gap-4 mb-5 sm:mb-7">
                    <h2 class="font-heading font-extrabold text-2xl sm:text-3xl tracking-tight">Наші товари</h2>
                </div>

                <?php if (!$items): ?>
                <p class="text-center text-theme-muted py-16 bg-theme-card border border-theme rounded-2xl">Поки що немає товарів у продажу. Зазирніть трохи згодом!</p>
                <?php else: ?>
                <div class="grid grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 gap-3 sm:gap-5">
                    <?php foreach ($items as $n => $it):
                        // Найдешевший комплект — для «від … грн»; знижка — саме цього комплекту
                        $cheap = array_reduce($it['bundles'], fn($c, $b) => $c === null || (int) $b['price'] < (int) $c['price'] ? $b : $c);
                        $price = (int) $cheap['price'];
                        $old = (int) ($cheap['old_price'] ?? 0);
                        $off = discount_percent($price, $old);
                        $freeShip = (bool) array_filter($it['bundles'], fn($b) => !empty($b['free_shipping']));
                        $teaser = trim(strip_tags(str_replace('**', '', (string) ($it['subtitle'] ?? '')))); ?>
                    <a href="<?= h(product_url($it)) ?>" class="group bg-theme-card border border-theme rounded-2xl overflow-hidden flex flex-col shadow-sm hover:shadow-xl hover:-translate-y-1 transition-all duration-300">
                        <span class="relative aspect-square bg-theme-subtle overflow-hidden block">
                            <?php if (!empty($it['images'])): ?>
                                <img <?= img_src($it['images'][0], '(min-width: 1280px) 270px, (min-width: 1024px) 31vw, 47vw') ?> alt="<?= h($it['name']) ?>" <?= $n === 0 ? 'fetchpriority="high"' : ($n < 4 ? '' : 'loading="lazy"') ?> class="w-full h-full object-cover group-hover:scale-105 transition-transform duration-500">
                            <?php else: ?>
                                <span class="w-full h-full flex items-center justify-center text-5xl">📦</span>
                            <?php endif; ?>
                            <span class="absolute top-2 left-2 right-2 flex flex-wrap gap-1.5">
                                <?php if ($off): ?><span class="bg-theme-accent text-white text-xs font-extrabold px-2 py-0.5 rounded-full shadow-sm">−<?= $off ?>%</span><?php endif; ?>
                                <?php if ($freeShip): ?><span class="hidden sm:inline bg-white/95 text-emerald-800 text-[11px] font-bold px-2 py-0.5 rounded-full shadow-sm">🎁 Безкоштовна доставка</span><?php endif; ?>
                            </span>
                        </span>
                        <span class="p-3 sm:p-5 flex flex-col gap-1.5 flex-1">
                            <span class="font-heading font-bold text-sm sm:text-lg leading-snug line-clamp-2"><?= h($it['name']) ?></span>
                            <?php if (!empty($it['rating'])): ?>
                                <span class="text-xs text-theme-muted"><span class="text-amber-500 tracking-tight">★★★★★</span> <b class="text-theme-main"><?= h($it['rating']) ?></b><?= !empty($it['rating_count']) ? ' · ' . h($it['rating_count']) . ' відгуків' : '' ?></span>
                            <?php endif; ?>
                            <?php if ($teaser !== ''): ?>
                                <span class="hidden sm:block text-sm text-theme-muted leading-relaxed line-clamp-2"><?= h($teaser) ?></span>
                            <?php endif; ?>
                            <?php if ($freeShip): ?>
                                <!-- На мобільному картка вузька — бейдж не на фото, а рядком тут -->
                                <span class="sm:hidden text-[11px] leading-tight font-bold text-emerald-700">🎁 Безкоштовна доставка</span>
                            <?php endif; ?>
                            <span class="mt-auto pt-2 flex items-baseline gap-2 flex-wrap">
                                <span class="font-heading font-extrabold text-lg sm:text-2xl text-theme-accent whitespace-nowrap"><?= count($it['bundles']) > 1 ? '<small class="text-xs sm:text-sm font-bold">від</small> ' : '' ?><?= $money($price) ?></span>
                                <?php if ($off): ?><span class="text-xs sm:text-sm text-theme-muted line-through whitespace-nowrap"><?= $money($old) ?></span><?php endif; ?>
                            </span>
                            <span class="mt-2 w-full rounded-xl bg-theme-primary group-hover:bg-theme-primary-hover text-white transition-colors font-heading font-bold text-xs sm:text-sm py-2.5 sm:py-3 text-center">
                                Детальніше <span class="inline-block transition-transform group-hover:translate-x-1" aria-hidden="true">→</span>
                            </span>
                        </span>
                    </a>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
            </div>
        </section>
    </main>

    <footer class="bg-theme-subtle border-t border-theme py-8 px-4 text-center text-xs text-theme-muted">
        <div class="max-w-6xl mx-auto space-y-2">
            <p class="font-heading font-bold text-sm text-theme-main"><?= h($cfg['shop_name']) ?> — <?= h($cfg['shop_tagline']) ?></p>
            <?php foreach ($cfg['footer_lines'] as $line): ?><p><?= h($line) ?></p><?php endforeach; ?>
            <p class="pt-2">© <?= date('Y') ?> Всі права захищено.</p>
        </div>
    </footer>
</body>
</html>
