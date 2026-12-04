<?php
// SEO: мікророзмітка товару (schema.org JSON-LD), sitemap.xml, robots.txt, підтвердження Google Search Console.

/** Мета-тег підтвердження Google Search Console (код — Адмінка → Налаштування). Порожньо, якщо коду немає. */
function search_console_tag(): string
{
    $code = (string) (read_settings()['google_site_verification'] ?? '');
    return $code !== '' ? '<meta name="google-site-verification" content="' . h($code) . '">' . "\n" : '';
}

/** Опис товару для meta description / соцмереж: SEO-опис або перші ~160 символів підзаголовка. */
function seo_description(array $p): string
{
    $text = trim($p['seo_description'] ?: strip_tags(str_replace('**', '', $p['subtitle'] ?? '')));
    $text = preg_replace('/\s+/u', ' ', $text);
    return mb_strlen($text) > 160 ? rtrim(mb_substr($text, 0, 157)) . '…' : $text;
}

/** Хлібні крихти для Google: «zatyshok.if.ua › Каталог › Товар» замість голої адреси в результатах пошуку. */
function breadcrumb_jsonld(array $p): string
{
    return json_encode([
        '@context'        => 'https://schema.org',
        '@type'           => 'BreadcrumbList',
        'itemListElement' => [
            ['@type' => 'ListItem', 'position' => 1, 'name' => 'Каталог', 'item' => absolute_url(base_url())],
            ['@type' => 'ListItem', 'position' => 2, 'name' => $p['name']],
        ],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_HEX_TAG);
}

/** Фото для прев'ю в месенджерах: перше не-SVG (SVG вони не показують). */
function share_image(array $images): ?string
{
    foreach ($images as $img) {
        if (!str_ends_with(strtolower($img), '.svg')) {
            return $img;
        }
    }
    return $images[0] ?? null;
}

/** JSON-LD розмітка Product для Google (ціна, наявність, фото, повернення, за бажанням — відгуки). */
function product_jsonld(array $p): string
{
    $cfg = config();
    $url = absolute_url(product_url($p));
    $prices = array_map(fn($b) => (int) $b['price'], $p['bundles']);
    $availability = 'https://schema.org/InStock';

    $data = [
        '@context'    => 'https://schema.org',
        '@type'       => 'Product',
        'name'        => trim($p['title'] . ' ' . ($p['title_accent'] ?? '')) ?: $p['name'],
        'description' => seo_description($p),
        // Внутрішній id: короткий, латиницею й не змінюється з адресою (slug буває задовгим для Google)
        'sku'         => $p['id'] ?: $p['slug'],
        'url'         => $url,
        'brand'       => ['@type' => 'Brand', 'name' => $cfg['shop_name']],
    ];
    if (!empty($p['images'])) {
        $data['image'] = array_map(fn($img) => absolute_url(image_url($img)), $p['images']);
    }

    $seller = ['@type' => 'Organization', 'name' => $cfg['shop_name']];

    // Доставка для сніпета Google. Ціна — за найдешевший комплект (той, що в lowPrice/price):
    // 0, якщо в нього «Безкоштовна доставка», інакше shipping_rate з config.php («від … грн»).
    $cheapest = array_reduce($p['bundles'], fn($c, $b) => $c === null || (int) $b['price'] < (int) $c['price'] ? $b : $c);
    $days = $cfg['shipping_days'] ?? [0, 1, 1, 3]; // [відправка від, до, у дорозі від, до] — у днях; відправка 0–1: до 16:00 — того ж дня, інакше наступного (як у FAQ)
    $shipping = [
        '@type'               => 'OfferShippingDetails',
        'shippingRate'        => ['@type' => 'MonetaryAmount', 'value' => !empty($cheapest['free_shipping']) ? 0 : (int) ($cfg['shipping_rate'] ?? 80), 'currency' => 'UAH'],
        'shippingDestination' => ['@type' => 'DefinedRegion', 'addressCountry' => 'UA'],
        'deliveryTime'        => [
            '@type'        => 'ShippingDeliveryTime',
            'handlingTime' => ['@type' => 'QuantitativeValue', 'minValue' => $days[0], 'maxValue' => $days[1], 'unitCode' => 'DAY'],
            'transitTime'  => ['@type' => 'QuantitativeValue', 'minValue' => $days[2], 'maxValue' => $days[3], 'unitCode' => 'DAY'],
        ],
    ];
    $returnPolicy = [
        '@type'                => 'MerchantReturnPolicy',
        'applicableCountry'    => 'UA',
        'returnPolicyCategory' => 'https://schema.org/MerchantReturnFiniteReturnWindow',
        'merchantReturnDays'   => (int) ($cfg['return_days'] ?? 14),
        'returnMethod'         => 'https://schema.org/ReturnByMail',
        // Хто платить за зворотну доставку: 'customer' (покупець, за замовчуванням) або 'free' (магазин)
        'returnFees'           => ($cfg['return_fees'] ?? 'customer') === 'free'
            ? 'https://schema.org/FreeReturn'
            : 'https://schema.org/ReturnFeesCustomerResponsibility',
    ];
    $data['offers'] = count($prices) > 1
        ? [
            '@type'         => 'AggregateOffer',
            'priceCurrency' => 'UAH',
            'lowPrice'      => min($prices),
            'highPrice'     => max($prices),
            'offerCount'    => count($prices),
            'availability'  => $availability,
            'url'           => $url,
            'seller'        => $seller,
            'hasMerchantReturnPolicy' => $returnPolicy,
            'shippingDetails' => $shipping,
        ]
        : [
            '@type'         => 'Offer',
            'priceCurrency' => 'UAH',
            'price'         => $prices[0],
            'availability'  => $availability,
            'url'           => $url,
            'seller'        => $seller,
            'hasMerchantReturnPolicy' => $returnPolicy,
            'shippingDetails' => $shipping,
        ];

    // Рейтинг і відгуки — лише якщо в адмінці увімкнено (Google карає за вигадані відгуки в розмітці)
    if (!empty($p['schema_reviews']) && !empty($p['rating']) && !empty($p['rating_count'])) {
        $data['aggregateRating'] = [
            '@type'       => 'AggregateRating',
            'ratingValue' => (float) str_replace(',', '.', $p['rating']),
            'reviewCount' => (int) preg_replace('/\D/', '', $p['rating_count']),
            'bestRating'  => 5,
        ];
        $data['review'] = array_map(fn($r) => [
            '@type'        => 'Review',
            'author'       => ['@type' => 'Person', 'name' => $r['name']],
            'reviewBody'   => $r['text'],
            'reviewRating' => ['@type' => 'Rating', 'ratingValue' => 5, 'bestRating' => 5],
        ], $p['reviews'] ?? []);
    }

    return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_HEX_TAG);
}

function render_robots(): never
{
    header('Content-Type: text/plain; charset=utf-8');
    echo "User-agent: *\n";
    echo 'Disallow: ' . base_url() . "admin\n";
    echo 'Disallow: ' . base_url() . "order.php\n";
    echo "\nSitemap: " . absolute_url(base_url() . 'sitemap.xml') . "\n";
    exit;
}

function render_sitemap(): never
{
    header('Content-Type: application/xml; charset=utf-8');
    echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
    echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:image="http://www.google.com/schemas/sitemap-image/1.1">' . "\n";
    $lastmod = is_file(PRODUCTS_FILE) ? date('Y-m-d', filemtime(PRODUCTS_FILE)) : date('Y-m-d');
    echo "  <url>\n    <loc>" . h(absolute_url(base_url())) . "</loc>\n    <lastmod>{$lastmod}</lastmod>\n  </url>\n"; // головна — каталог
    foreach (read_products() as $p) {
        if (empty($p['active'])) {
            continue;
        }
        echo "  <url>\n    <loc>" . h(absolute_url(product_url($p))) . "</loc>\n    <lastmod>{$lastmod}</lastmod>\n";
        foreach ($p['images'] ?? [] as $img) {
            echo '    <image:image><image:loc>' . h(absolute_url(image_url($img))) . "</image:loc></image:image>\n";
        }
        echo "  </url>\n";
    }
    echo "</urlset>\n";
    exit;
}
