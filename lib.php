<?php
// Спільні функції: зберігання замовлень у файлі та відправка пошти.

const ORDERS_FILE   = __DIR__ . '/data/orders.json';
const PRODUCTS_FILE = __DIR__ . '/data/products.json';
const UPLOADS_DIR   = __DIR__ . '/uploads';
const SETTINGS_FILE = __DIR__ . '/data/settings.json'; // пароль адмінки (хеш), пошта для відновлення

date_default_timezone_set('Europe/Kyiv');

function config(): array
{
    static $config = null;
    return $config ??= require __DIR__ . '/config.php';
}

function with_orders(callable $fn): mixed
{
    return with_json(ORDERS_FILE, $fn);
}

function read_orders(): array
{
    return read_json(ORDERS_FILE);
}

function with_products(callable $fn): mixed
{
    return with_json(PRODUCTS_FILE, $fn);
}

function read_products(): array
{
    return read_json(PRODUCTS_FILE);
}

function with_settings(callable $fn): mixed
{
    return with_json(SETTINGS_FILE, $fn);
}

function read_settings(): array
{
    return read_json(SETTINGS_FILE);
}

function find_product(string $slug): ?array
{
    foreach (read_products() as $p) {
        if ($p['slug'] === $slug) {
            return $p;
        }
    }
    return null;
}

/**
 * Додаткові товари, які пропонуються у формі замовлення товару $p (галочки в Адмінка → Товари → «Додаткові товари»).
 * Додатковий товар — звичайний товар (може бути прихованим, тобто без власної сторінки); береться його перший комплект.
 * Повертає [id => ['id', 'name', 'bundle', 'note', 'price', 'old_price', 'cost', 'image', 'images', 'subtitle', 'chips', 'benefits', 'specs']].
 */
function product_addons(array $p): array
{
    $byId = array_column(read_products(), null, 'id');
    $offers = [];
    foreach ($p['addons'] ?? [] as $id) {
        $a = $byId[$id] ?? null;
        $b = $a['bundles'][0] ?? null;
        if (!$a || $id === $p['id'] || !$b || (int) $b['price'] <= 0) {
            continue; // товар видалили або в нього немає ціни
        }
        $offers[$id] = [
            'id'        => $id,
            'slug'      => $a['slug'],
            'name'      => $a['name'],
            'bundle'    => $b['title'],
            'note'      => $b['note'] ?? '',
            'price'     => (int) $b['price'],
            'old_price' => (int) ($b['old_price'] ?? 0),
            'cost'      => isset($b['cost']) && $b['cost'] !== '' ? (int) $b['cost'] : null,
            'image'     => $a['images'][0] ?? null,
            // Для вікна «Детальніше» у формі замовлення
            'images'    => array_values($a['images'] ?? []),
            'subtitle'  => (string) ($a['subtitle'] ?? ''),
            'chips'     => array_values(array_filter((array) ($a['chips'] ?? []), fn($c) => trim((string) $c) !== '')),
            'benefits'  => array_values($a['benefits'] ?? []),
            'specs'     => array_values($a['specs'] ?? []),
        ];
    }
    return $offers;
}

/**
 * Товари для секції «З цим товаром також купують» (галочки в Адмінка → Товари).
 * Лише активні товари з ціною — у прихованих немає своєї сторінки, тож посилання вело б у нікуди.
 */
function product_related(array $p): array
{
    $byId = array_column(read_products(), null, 'id');
    $related = [];
    foreach ($p['related'] ?? [] as $id) {
        $r = $byId[$id] ?? null;
        if ($r && $id !== $p['id'] && !empty($r['active']) && !empty($r['bundles'][0]['price'])) {
            $related[] = $r;
        }
    }
    return $related;
}

/**
 * Позиції замовлення. Нові замовлення мають список items (основний товар + додаткові);
 * для старих — одна позиція з полів самого замовлення.
 * Кожна позиція: ['product', 'product_name', 'bundle', 'price', 'cost', 'addon' => bool].
 */
function order_items(array $o): array
{
    return $o['items'] ?? [[
        'product'      => $o['product'] ?? '',
        'product_name' => $o['product_name'] ?? '',
        'bundle'       => $o['bundle'],
        'price'        => (int) $o['price'],
        'cost'         => $o['cost'] ?? null,
        'addon'        => false,
    ]];
}

/** Позиції замовлення, крім основної, одним рядком: «Свічки — 6 свічок (429 грн), + Батарейки — 4 шт. (49 грн)» або ''. */
function order_other_items_text(array $o): string
{
    return implode(', ', array_map(fn($i) => ($i['addon'] ? '+ ' : '') . "{$i['product_name']} — {$i['bundle']} ({$i['price']} грн)",
        array_slice(order_items($o), 1)));
}

/** Базовий шлях сайту ("/" або "/pidpapka/"), щоб посилання працювали з будь-якої адреси. */
function base_url(): string
{
    return rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/') . '/';
}

function product_url(array $p): string
{
    return base_url() . rawurlencode($p['slug']);
}

/** Повна адреса з доменом (для canonical, sitemap, соцмереж). */
function absolute_url(string $path): string
{
    $site = rtrim((string) (config()['site_url'] ?? ''), '/');
    if ($site === '') {
        $https = ($_SERVER['HTTPS'] ?? '') === 'on' || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
        $site = ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost');
    } else {
        // site_url уже містить підпапку, якщо сайт не в корені
        $path = substr($path, strlen(base_url()) - 1);
    }
    return $site . $path;
}

/** Тег підключення зібраного CSS. ?v=час зміни — щоб браузер не тримав стару версію після збірки. */
/**
 * Шрифти Inter і Montserrat — з нашого ж сайту (assets/fonts), не з Google Fonts: на мобільному з'єднання з двома
 * сторонніми серверами (fonts.googleapis.com → fonts.gstatic.com) затримувало першу відмальовку на ~2,5 с у PageSpeed.
 * @font-face вбудовуються в HTML (без окремого запиту); font-display: swap — текст одразу системним шрифтом, потім заміна.
 * Файли — змінні шрифти, по одному на набір символів (усі товщини в одному); браузер вантажить лише ті набори,
 * символи яких є на сторінці (unicode-range). Оновити/додати товщини: див. README → «Шрифти».
 */
function font_tags(): string
{
    $css = @file_get_contents(__DIR__ . '/assets/fonts/fonts.css');
    if ($css === false) {
        return '';
    }
    $css = str_replace('src:url(', 'src:url(' . base_url() . 'assets/fonts/', trim($css));
    return '<style>' . $css . '</style>' . "\n";
}

/**
 * Стилі сайту. $inline — вписати app.css прямо в HTML (вітрина: PageSpeed «render-blocking requests» — без окремого
 * запиту за CSS сторінка малюється на ~150 мс раніше; HTML хостинг стискає gzip, тож +~9 КБ). Адмінка — звичайним <link>.
 * У app.css немає url(…) з відносними шляхами, тож вбудовувати безпечно.
 */
function stylesheet_tag(bool $inline = false): string
{
    $file = __DIR__ . '/assets/app.css';
    if ($inline && is_file($file)) {
        return '<style>' . str_replace('</style', '<\/style', file_get_contents($file)) . '</style>';
    }
    $v = is_file($file) ? filemtime($file) : 0;
    return '<link rel="stylesheet" href="' . h(base_url() . "assets/app.css?v={$v}") . '">';
}

/**
 * Кольори тем для місць, де CSS-змінні не працюють: favicon, рядок браузера на телефоні, HTML-листи.
 * Мають збігатися з :root / [data-theme="..."] у assets/src.css.
 */
/** Де на фото товару показувати бейджі («🔥 Хіт сезону» тощо): ключ зберігається в товарі (badges_position). */
const BADGE_POSITIONS = [
    'top-left'     => 'Зверху зліва',
    'top-right'    => 'Зверху справа',
    'bottom-left'  => 'Знизу зліва',
    'bottom-right' => 'Знизу справа',
];

const THEME_PALETTE = [
    'default' => ['bg' => '#FAF7F2', 'card' => '#FFFFFF', 'subtle' => '#F2ECE1', 'primary' => '#1B4332', 'accent' => '#C1121F',
                  'accent_soft' => '#FFF1F2', 'text' => '#1F2421', 'muted' => '#5C6660', 'border' => '#E5DEC9'],
    'tech'    => ['bg' => '#F8FAFC', 'card' => '#FFFFFF', 'subtle' => '#EFF6FF', 'primary' => '#0F172A', 'accent' => '#2563EB',
                  'accent_soft' => '#EFF6FF', 'text' => '#0F172A', 'muted' => '#475569', 'border' => '#E2E8F0'],
    'eco'     => ['bg' => '#F6F7F4', 'card' => '#FFFFFF', 'subtle' => '#EAECE6', 'primary' => '#3A5A40', 'accent' => '#BC6C25',
                  'accent_soft' => '#FBF3EA', 'text' => '#283618', 'muted' => '#606C38', 'border' => '#DAD7CD'],
];

/** Палітра теми (невідома тема → default). */
function theme_palette(?string $theme): array
{
    return THEME_PALETTE[$theme] ?? THEME_PALETTE['default'];
}

/**
 * Теги іконки сайту: ✨ на квадраті кольору теми, як логотип у шапці.
 * SVG — своя для кожної теми (assets/favicon-<тема>.svg); favicon.ico і apple-touch-icon.png — у кольорі default.
 */
function favicon_tags(string $theme = 'default'): string
{
    $theme = isset(THEME_PALETTE[$theme]) ? $theme : 'default';
    $b = h(base_url());
    // PNG 192×192 — для іконки в результатах Google (вимога: квадрат зі стороною, кратною 48 px)
    return "<link rel=\"icon\" href=\"{$b}favicon.ico\" sizes=\"16x16 32x32 48x48\">\n"
        . "    <link rel=\"icon\" href=\"{$b}assets/favicon-{$theme}-192.png\" type=\"image/png\" sizes=\"192x192\">\n"
        . "    <link rel=\"icon\" href=\"{$b}assets/favicon-{$theme}.svg\" type=\"image/svg+xml\">\n"
        . "    <link rel=\"apple-touch-icon\" href=\"{$b}apple-touch-icon.png\">\n"
        . '    <meta name="theme-color" content="' . THEME_PALETTE[$theme]['primary'] . '">';
}

function image_url(string $file): string
{
    return base_url() . 'uploads/' . rawurlencode($file);
}

// ---------- Зменшені копії фото (WebP) для швидкості на мобільному ----------
// uploads/thumbs/<ім'я без розширення>-<ширина>.webp. Створюються при завантаженні в адмінці, а для старих фото — при
// першому показі сторінки. Ім'я фото унікальне й не змінюється, тож копію не треба оновлювати — лише видаляти разом з фото.
// Немає GD/WebP на хостингу, SVG, битий файл — копії немає, сторінка віддає оригінал.
const THUMBS_DIR   = UPLOADS_DIR . '/thumbs';
const THUMB_WIDTHS = [400, 800, 1200];

function thumb_name(string $file, int $w): string
{
    return pathinfo(basename($file), PATHINFO_FILENAME) . "-{$w}.webp";
}

/**
 * Створює (якщо ще немає) WebP-копії фото для всіх THUMB_WIDTHS, вужчих за оригінал.
 * Повертає [ширина => ім'я файлу в uploads/thumbs] — лише ті, що реально є.
 */
function make_thumbs(string $file): array
{
    static $cache = [];
    $file = basename($file);
    if (isset($cache[$file])) {
        return $cache[$file];
    }
    $src = UPLOADS_DIR . "/{$file}";
    $info = is_file($src) ? @getimagesize($src) : false;
    if (!$info || !function_exists('imagewebp') || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP, IMAGETYPE_GIF], true)) {
        return $cache[$file] = [];
    }
    [$ow, $oh] = $info;
    // Ширини, менші за оригінал; якщо оригінал вужчий за найменшу — одна копія в його розмірі (лише стиснення у WebP)
    $widths = array_values(array_filter(THUMB_WIDTHS, fn($w) => $w < $ow)) ?: [$ow];

    $out = [];
    $img = null;
    foreach ($widths as $w) {
        $name = thumb_name($file, $w);
        if (is_file(THUMBS_DIR . "/{$name}")) {
            $out[$w] = $name;
            continue;
        }
        $img ??= load_image($src, $info[2]);
        if (!$img) {
            break;
        }
        if (!is_dir(THUMBS_DIR)) {
            @mkdir(THUMBS_DIR, 0775, true);
        }
        $sw = imagesx($img);
        $sh = imagesy($img);
        $h = max(1, (int) round($sh * $w / $sw));
        $dst = imagecreatetruecolor($w, $h);
        imagealphablending($dst, false);
        imagesavealpha($dst, true);
        imagecopyresampled($dst, $img, 0, 0, 0, 0, $w, $h, $sw, $sh);
        // Спершу в тимчасовий файл: паралельний запит не побачить недописану копію
        $tmp = THUMBS_DIR . "/{$name}." . bin2hex(random_bytes(3)) . '.tmp';
        if (@imagewebp($dst, $tmp, 80) && @rename($tmp, THUMBS_DIR . "/{$name}")) {
            $out[$w] = $name;
        } else {
            @unlink($tmp);
        }
        imagedestroy($dst);
    }
    if ($img) {
        imagedestroy($img);
    }
    return $cache[$file] = $out;
}

/** Відкриває фото через GD з урахуванням EXIF-повороту (фото з телефона). null — не вдалося. */
function load_image(string $path, int $type): ?GdImage
{
    @ini_set('memory_limit', '256M'); // велике фото з телефона (4000×3000) займає в пам'яті ~50 МБ
    $img = match ($type) {
        IMAGETYPE_JPEG => @imagecreatefromjpeg($path),
        IMAGETYPE_PNG  => @imagecreatefrompng($path),
        IMAGETYPE_WEBP => @imagecreatefromwebp($path),
        IMAGETYPE_GIF  => @imagecreatefromgif($path),
        default        => false,
    };
    if (!$img) {
        return null;
    }
    if ($type === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
        $angle = match ((int) (@exif_read_data($path)['Orientation'] ?? 1)) { 3 => 180, 6 => -90, 8 => 90, default => 0 };
        if ($angle && ($rotated = imagerotate($img, $angle, 0))) {
            imagedestroy($img);
            $img = $rotated;
        }
    }
    return $img;
}

/** Видаляє WebP-копії фото (разом із самим фото в адмінці). */
function delete_thumbs(string $file): void
{
    foreach (glob(THUMBS_DIR . '/' . glob_escape(pathinfo(basename($file), PATHINFO_FILENAME)) . '-*.webp') ?: [] as $t) {
        @unlink($t);
    }
}

function glob_escape(string $s): string
{
    return preg_replace('/[*?\[\]]/', '[$0]', $s);
}

/** Адреса найменшої копії, не вужчої за $min px (або найбільшої, що є); немає копій — оригінал. */
function thumb_url(string $file, int $min = 400): string
{
    $thumbs = make_thumbs($file);
    if (!$thumbs) {
        return image_url($file);
    }
    foreach ($thumbs as $w => $name) {
        if ($w >= $min) {
            return base_url() . 'uploads/thumbs/' . rawurlencode($name);
        }
    }
    return base_url() . 'uploads/thumbs/' . rawurlencode(end($thumbs));
}

/**
 * Атрибути src/srcset/sizes для <img>. src — оригінал (запасний варіант і для лайтбокса, що бере src),
 * srcset — WebP-копії, браузер сам обере потрібну під ширину з sizes і щільність екрана.
 */
function img_src(string $file, string $sizes): string
{
    $attr = 'src="' . h(image_url($file)) . '"';
    $thumbs = make_thumbs($file);
    if (!$thumbs) {
        return $attr;
    }
    $set = [];
    foreach ($thumbs as $w => $name) {
        $set[] = base_url() . 'uploads/thumbs/' . rawurlencode($name) . " {$w}w";
    }
    return $attr . ' srcset="' . h(implode(', ', $set)) . '" sizes="' . h($sizes) . '"';
}

/** Знижка у відсотках між старою і новою ціною (0, якщо старої немає). */
function discount_percent(int $price, int $old): int
{
    return $old > $price && $old > 0 ? (int) round(($old - $price) / $old * 100) : 0;
}

/**
 * Відкриває JSON-файл з ексклюзивним блокуванням, передає список у $fn,
 * і якщо $fn повернула масив — записує його назад. Захищає від одночасних записів.
 */
function with_json(string $file, callable $fn): mixed
{
    if (!is_dir(dirname($file))) {
        mkdir(dirname($file), 0775, true);
    }
    $fp = fopen($file, 'c+');
    if ($fp === false) {
        throw new RuntimeException("Не вдалося відкрити {$file}");
    }
    try {
        flock($fp, LOCK_EX);
        $raw = stream_get_contents($fp);
        $orders = $raw ? (json_decode($raw, true) ?: []) : [];

        $result = $fn($orders);

        if (is_array($result)) {
            ftruncate($fp, 0);
            rewind($fp);
            fwrite($fp, json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            fflush($fp);
        }
        return $result;
    } finally {
        flock($fp, LOCK_UN);
        fclose($fp);
    }
}

function read_json(string $file): array
{
    if (!is_file($file)) {
        return [];
    }
    return json_decode(file_get_contents($file), true) ?: [];
}

// ---------------------------------------------------------------- Нова Пошта

/** Запит до API Нової Пошти. Повертає data або null, якщо API недоступне чи повернуло помилку. */
function np_call(string $model, string $method, array $props): ?array
{
    $context = stream_context_create(['http' => [
        'method'        => 'POST',
        'header'        => "Content-Type: application/json\r\n",
        'timeout'       => 10,
        'ignore_errors' => true,
        'content'       => json_encode([
            'apiKey'           => config()['np_api_key'] ?? '',
            'modelName'        => $model,
            'calledMethod'     => $method,
            'methodProperties' => $props,
        ], JSON_UNESCAPED_UNICODE),
    ]]);
    $raw = @file_get_contents('https://api.novaposhta.ua/v2.0/json/', false, $context);
    $res = $raw ? json_decode($raw, true) : null;
    if (empty($res['success'])) {
        error_log("NP {$model}.{$method} failed: " . ($raw ? implode('; ', (array) ($res['errors'] ?? [])) : 'no response'));
        return null;
    }
    return $res['data'];
}

/** Номер ТТН Нової Пошти: 14 цифр, починається з 1, 2 або 5. */
function is_np_ttn(string $ttn): bool
{
    return (bool) preg_match('/^[125]\d{13}$/', $ttn);
}

/**
 * Статуси посилок за списком ТТН.
 * $docs = [ ['ttn' => '204...', 'phone' => '+38 (067) ...'], ... ]
 * Повертає [ttn => ['code' => int, 'text' => string, 'checked_at' => 'Y-m-d H:i:s']]; при збої API — [].
 */
function np_track(array $docs): array
{
    $result = [];
    foreach (array_chunk($docs, 100) as $chunk) { // API приймає до 100 ТТН за раз
        $data = np_call('TrackingDocument', 'getStatusDocuments', ['Documents' => array_map(fn($d) => [
            'DocumentNumber' => $d['ttn'],
            'Phone'          => preg_replace('/\D/', '', $d['phone']), // телефон отримувача дає повнішу інформацію
        ], $chunk)]);
        foreach ($data ?? [] as $row) {
            $text = $row['Status'];
            if (!empty($row['ScheduledDeliveryDate']) && in_array((int) $row['StatusCode'], [4, 5, 6, 41, 101], true)) {
                $text .= ' · очікується ' . date('d.m', strtotime($row['ScheduledDeliveryDate']));
            }
            $result[$row['Number']] = ['code' => (int) $row['StatusCode'], 'text' => $text, 'checked_at' => date('Y-m-d H:i:s')];
        }
    }
    return $result;
}

/** Група статусу НП для кольору й автоматичних дій: done | refused | at_branch | moving | other */
function np_status_group(int $code): string
{
    return match (true) {
        in_array($code, [9, 10, 11, 106], true)           => 'done',      // отримано
        in_array($code, [102, 103, 105, 108, 111], true)  => 'refused',   // відмова / не вручено / зберігання припинено
        in_array($code, [7, 8], true)                     => 'at_branch', // прибула у відділення
        in_array($code, [4, 5, 6, 41, 101, 104, 112], true) => 'moving',  // в дорозі
        default                                           => 'other',     // створено, не знайдено тощо
    };
}

// ---------------------------------------------------------------- SMS (TurboSMS)

/** Український номер у форматі 380XXXXXXXXX або null, якщо розпізнати не вдалося. */
function ua_phone(string $phone): ?string
{
    $d = preg_replace('/\D/', '', $phone);
    if (strlen($d) === 10 && $d[0] === '0') {
        $d = '38' . $d;
    }
    return preg_match('/^380\d{9}$/', $d) ? $d : null;
}

/**
 * Надсилає SMS через TurboSMS. Повертає null при успіху або причину збою (і пише її в error_log) —
 * виняток не кидає, щоб збій SMS не зривав оформлення замовлення.
 */
function send_sms(string $phone, string $text): ?string
{
    $cfg = config();
    if (empty($cfg['turbosms_token'])) {
        error_log('SMS skipped: turbosms_token is empty in config.php');
        return 'не вказано turbosms_token у config.php';
    }
    $to = ua_phone($phone);
    if ($to === null) {
        error_log("SMS skipped: cannot parse phone {$phone}");
        return 'номер не схожий на український';
    }

    $context = stream_context_create(['http' => [
        'method'        => 'POST',
        'header'        => "Content-Type: application/json\r\nAuthorization: Bearer {$cfg['turbosms_token']}\r\n",
        'timeout'       => 30, // повторів не робимо, тож довгий таймаут не дасть дублів
        'ignore_errors' => true,
        'content'       => json_encode([
            'recipients' => [$to],
            'sms'        => ['sender' => $cfg['turbosms_sender'], 'text' => $text],
        ], JSON_UNESCAPED_UNICODE),
    ]]);
    $raw = @file_get_contents('https://api.turbosms.ua/message/send.json', false, $context);
    $res = $raw ? json_decode($raw, true) : null;
    $row = $res['response_result'][0] ?? null;

    // Успіх — коли для отримувача є message_id із кодом 0 (OK)
    if (is_array($row) && ($row['response_code'] ?? -1) === 0 && !empty($row['message_id'])) {
        return null;
    }
    $error = $raw
        ? 'TurboSMS: ' . ($row['response_status'] ?? $res['response_status'] ?? mb_substr($raw, 0, 200))
        : 'TurboSMS не відповідає';
    error_log("SMS to {$to} failed: {$error}");
    return $error;
}

/**
 * SMS покупцю про прийняте замовлення (тексти з config.php) з записом результату в замовлення:
 * sms = sent | failed, sms_error, sms_at. Повертає null при успіху або причину збою.
 */
function send_order_sms(array $order): ?string
{
    $cfg = config();
    $error = send_sms($order['phone'], strtr(
        $cfg[!empty($order['no_call']) ? 'sms_order_text_no_call' : 'sms_order_text'],
        ['{num}' => '#' . $order['id'], '{price}' => $order['price']]
    ));
    try {
        with_orders(function (array $orders) use ($order, $error) {
            foreach ($orders as &$o) {
                if ($o['id'] === $order['id']) {
                    $o['sms'] = $error === null ? 'sent' : 'failed';
                    $o['sms_error'] = $error;
                    $o['sms_at'] = date('Y-m-d H:i:s');
                }
            }
            return $orders;
        });
    } catch (Throwable $e) {
        error_log("Order #{$order['id']}: SMS result not saved: " . $e->getMessage());
    }
    return $error;
}

/**
 * Надсилає текстовий лист через SMTP (Gmail). Помилки пише в error_log і повертає false,
 * щоб збій пошти не зривав оформлення замовлення.
 */
function send_mail(string $to, string $subject, string $body, ?string $replyTo = null, ?string $html = null): bool
{
    $cfg = config();
    $from = $cfg['from_email'];

    if (empty($cfg['smtp_pass'])) {
        error_log('Mail skipped: smtp_pass is empty in config.php');
        return false;
    }

    $b64 = fn(string $s) => rtrim(chunk_split(base64_encode($s), 76, "\r\n"));
    $headers = [
        'Date: ' . date('r'),
        'From: =?UTF-8?B?' . base64_encode($cfg['shop_name']) . "?= <{$from}>",
        "To: <{$to}>",
        'Reply-To: <' . ($replyTo ?: $from) . '>',
        'Subject: =?UTF-8?B?' . base64_encode($subject) . '?=',
        'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . substr(strrchr($from, '@'), 1) . '>',
        'MIME-Version: 1.0',
    ];
    if ($html === null) {
        $parts = ['Content-Type: text/plain; charset=UTF-8', 'Content-Transfer-Encoding: base64', '', $b64($body)];
    } else {
        // HTML + текстова версія для поштових клієнтів, що не показують HTML
        $boundary = 'b' . bin2hex(random_bytes(12));
        $parts = [
            "Content-Type: multipart/alternative; boundary=\"{$boundary}\"", '',
            "--{$boundary}", 'Content-Type: text/plain; charset=UTF-8', 'Content-Transfer-Encoding: base64', '', $b64($body),
            "--{$boundary}", 'Content-Type: text/html; charset=UTF-8', 'Content-Transfer-Encoding: base64', '', $b64($html),
            "--{$boundary}--",
        ];
    }
    $message = implode("\r\n", array_merge($headers, $parts));

    try {
        smtp_send($cfg, $from, $to, $message);
        return true;
    } catch (Throwable $e) {
        error_log("Mail to {$to} failed: " . $e->getMessage());
        return false;
    }
}

function smtp_send(array $cfg, string $from, string $to, string $message): void
{
    $port = (int) $cfg['smtp_port'];
    // 465 — одразу TLS; 587 — звичайне з'єднання + STARTTLS
    $scheme = $port === 465 ? 'ssl' : 'tcp';
    $fp = stream_socket_client("{$scheme}://{$cfg['smtp_host']}:{$port}", $errno, $errstr, 15);
    if (!$fp) {
        throw new RuntimeException("Connect failed: {$errstr} ({$errno})");
    }
    stream_set_timeout($fp, 15);

    $read = function () use ($fp): string {
        $resp = '';
        while (($line = fgets($fp, 515)) !== false) {
            $resp .= $line;
            if (strlen($line) < 4 || $line[3] === ' ') {
                break; // останній рядок багаторядкової відповіді
            }
        }
        return $resp;
    };
    $cmd = function (?string $command, int $expect) use ($fp, $read): void {
        if ($command !== null) {
            fwrite($fp, $command . "\r\n");
        }
        $resp = $read();
        if ((int) substr($resp, 0, 3) !== $expect) {
            $shown = in_array($expect, [334, 235], true) ? '[auth]' : $command; // не світимо логін/пароль у логах
            throw new RuntimeException("SMTP '{$shown}' -> " . trim($resp));
        }
    };

    try {
        $host = gethostname() ?: 'localhost';
        $cmd(null, 220);
        $cmd("EHLO {$host}", 250);
        if ($scheme === 'tcp') {
            $cmd('STARTTLS', 220);
            if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                throw new RuntimeException('STARTTLS failed');
            }
            $cmd("EHLO {$host}", 250);
        }
        $cmd('AUTH LOGIN', 334);
        $cmd(base64_encode($cfg['smtp_user']), 334);
        $cmd(base64_encode(str_replace(' ', '', $cfg['smtp_pass'])), 235);
        $cmd("MAIL FROM:<{$from}>", 250);
        $cmd("RCPT TO:<{$to}>", 250);
        $cmd('DATA', 354);
        $cmd($message . "\r\n.", 250);
        $cmd('QUIT', 221);
    } finally {
        fclose($fp);
    }
}

function h(mixed $s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
}

/** Безпечний текст з підтримкою **жирного** та переносів рядків. */
function fmt(mixed $s): string
{
    $html = preg_replace('/\*\*(.+?)\*\*/u', '<strong>$1</strong>', h($s));
    return nl2br($html, false);
}
