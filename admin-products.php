<?php
// Адмінка → Товари: список, додавання, редагування, дублювання, видалення, фото.

require __DIR__ . '/admin_boot.php';

const MAX_IMAGE_BYTES = 8 * 1024 * 1024;
const IMAGE_TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'];

// Поля, що повторюються (комплекти, переваги…): назва => [поле => [підпис, тип, ширина]]
$REPEATERS = [
    'bundles' => [
        'title'     => ['Назва комплекту', 'text', 'md:col-span-3'],
        'note'      => ['Підпис (бонус, економія)', 'text', 'md:col-span-3'],
        'price'     => ['Ціна продажу, грн', 'number', 'md:col-span-2'],
        'old_price' => ['Стара ціна', 'number', 'md:col-span-2'],
        'cost'      => ['🔒 Собівартість, грн', 'number', 'md:col-span-2'], // лише для адмінки й аналітики, на сайті не показується
        'free_shipping' => ['🎁 Безкоштовна доставка (оплачуємо ми)', 'checkbox', 'md:col-span-12'],
    ],
    'benefits' => [
        'icon'  => ['Іконка (емодзі)', 'text', 'md:col-span-2'],
        'title' => ['Заголовок', 'text', 'md:col-span-10'],
        'text'  => ['Текст', 'textarea', 'md:col-span-12'],
    ],
    'specs' => [
        'name'  => ['Параметр', 'text', 'md:col-span-5'],
        'value' => ['Значення', 'text', 'md:col-span-7'],
    ],
    'reviews' => [
        'name'    => ["Ім'я", 'text', 'md:col-span-5'],
        'caption' => ['Місто • комплект', 'text', 'md:col-span-7'],
        'text'    => ['Текст відгуку', 'textarea', 'md:col-span-12'],
    ],
    'faq' => [
        'q' => ['Питання', 'text', 'md:col-span-12'],
        'a' => ['Відповідь', 'textarea', 'md:col-span-12'],
    ],
];
$TEXT_FIELDS = ['name', 'slug', 'theme', 'seo_title', 'seo_description', 'banner', 'stock_text',
    'image_caption_left', 'image_caption_right', 'rating', 'rating_count', 'title', 'title_accent', 'subtitle',
    'benefits_title', 'benefits_subtitle', 'specs_note', 'reviews_subtitle', 'promo_label', 'unit_hint', 'gallery_title', 'ship_text', 'badges_position'];
$LINE_FIELDS = ['image_badges', 'chips', 'trust_badges', 'safe_points'];

function empty_product(): array
{
    global $TEXT_FIELDS, $LINE_FIELDS, $REPEATERS;
    $p = ['id' => '', 'active' => true, 'images' => [], 'bundle_default' => 0, 'schema_reviews' => false, 'addons' => [], 'related' => []];
    foreach ($TEXT_FIELDS as $f) {
        $p[$f] = '';
    }
    foreach ($LINE_FIELDS as $f) {
        $p[$f] = [];
    }
    foreach (array_keys($REPEATERS) as $r) {
        $p[$r] = [];
    }
    $p['theme'] = 'default';
    $p['bundles'] = [['title' => '1 шт.', 'note' => '', 'price' => '', 'old_price' => '', 'cost' => '']];
    return $p;
}

function slugify(string $s): string
{
    $map = ['а'=>'a','б'=>'b','в'=>'v','г'=>'h','ґ'=>'g','д'=>'d','е'=>'e','є'=>'ie','ж'=>'zh','з'=>'z','и'=>'y','і'=>'i',
        'ї'=>'i','й'=>'i','к'=>'k','л'=>'l','м'=>'m','н'=>'n','о'=>'o','п'=>'p','р'=>'r','с'=>'s','т'=>'t','у'=>'u',
        'ф'=>'f','х'=>'kh','ц'=>'ts','ч'=>'ch','ш'=>'sh','щ'=>'shch','ь'=>'','ю'=>'iu','я'=>'ia','ы'=>'y','э'=>'e','ё'=>'e','ъ'=>''];
    $s = strtr(mb_strtolower($s), $map);
    return trim(preg_replace('/[^a-z0-9]+/', '-', $s), '-');
}

function unique_slug(string $slug, array $products, string $exceptId): string
{
    $taken = array_column(array_filter($products, fn($p) => $p['id'] !== $exceptId), 'slug');
    $candidate = $slug;
    for ($i = 2; in_array($candidate, $taken, true); $i++) {
        $candidate = "{$slug}-{$i}";
    }
    return $candidate;
}

function copy_image(string $file, string $slug): ?string
{
    $ext = pathinfo($file, PATHINFO_EXTENSION);
    $new = "{$slug}-" . bin2hex(random_bytes(4)) . ".{$ext}";
    return @copy(UPLOADS_DIR . "/{$file}", UPLOADS_DIR . "/{$new}") ? $new : null;
}

function delete_image(string $file): void
{
    $path = UPLOADS_DIR . '/' . basename($file);
    if (is_file($path)) {
        unlink($path);
    }
    delete_thumbs($file);
}

/** Зберігає завантажені фото, повертає [імена файлів, помилки]. */
function handle_uploads(string $slug): array
{
    $saved = [];
    $errors = [];
    $files = $_FILES['new_images'] ?? null;
    if (!$files || !is_array($files['name'])) {
        return [$saved, $errors];
    }
    if (!is_dir(UPLOADS_DIR)) {
        mkdir(UPLOADS_DIR, 0775, true);
    }
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    foreach ($files['name'] as $i => $origName) {
        $err = $files['error'][$i];
        if ($err === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE || $files['size'][$i] > MAX_IMAGE_BYTES) {
            $errors[] = "«{$origName}»: файл завеликий";
            continue;
        }
        if ($err !== UPLOAD_ERR_OK) {
            $errors[] = "«{$origName}»: помилка завантаження ({$err})";
            continue;
        }
        $mime = $finfo->file($files['tmp_name'][$i]);
        if (!isset(IMAGE_TYPES[$mime])) {
            $errors[] = "«{$origName}»: дозволені лише JPG, PNG, WEBP, GIF";
            continue;
        }
        $name = "{$slug}-" . bin2hex(random_bytes(4)) . '.' . IMAGE_TYPES[$mime];
        if (move_uploaded_file($files['tmp_name'][$i], UPLOADS_DIR . "/{$name}")) {
            $saved[] = $name;
            make_thumbs($name); // WebP-копії для сайту одразу, щоб перший покупець не чекав
        } else {
            $errors[] = "«{$origName}»: не вдалося зберегти (перевірте права на папку uploads)";
        }
    }
    return [$saved, $errors];
}

/** Збирає товар з полів форми. */
function product_from_post(): array
{
    global $TEXT_FIELDS, $LINE_FIELDS, $REPEATERS;
    $p = [
        'id'             => (string) ($_POST['product_id'] ?? ''),
        'active'         => !empty($_POST['active']),
        'schema_reviews' => !empty($_POST['schema_reviews']),
        // id товарів, що пропонуються у формі замовлення як додаткові
        'addons'         => array_values(array_unique(array_filter((array) ($_POST['addons'] ?? []), 'is_string'))),
        // id товарів для секції «З цим товаром також купують»
        'related'        => array_values(array_unique(array_filter((array) ($_POST['related'] ?? []), 'is_string'))),
    ];
    foreach ($TEXT_FIELDS as $f) {
        $p[$f] = trim((string) ($_POST[$f] ?? ''));
    }
    foreach ($LINE_FIELDS as $f) {
        $p[$f] = array_values(array_filter(array_map('trim', explode("\n", (string) ($_POST[$f] ?? ''))), 'strlen'));
    }
    $defaultKey = (string) ($_POST['bundle_default'] ?? '');
    foreach ($REPEATERS as $name => $fields) {
        $rows = [];
        foreach ((array) ($_POST[$name] ?? []) as $key => $row) {
            $clean = [];
            foreach ($fields as $f => [, $type]) {
                $v = trim((string) ($row[$f] ?? ''));
                $clean[$f] = match ($type) {
                    'number'   => $v === '' ? '' : max(0, (int) $v),
                    'checkbox' => $v !== '',
                    default    => $v,
                };
            }
            if (implode('', $clean) === '') {
                continue; // порожній рядок — пропускаємо
            }
            if ($name === 'bundles' && (string) $key === $defaultKey) {
                $p['bundle_default'] = count($rows);
            }
            $rows[] = $clean;
        }
        $p[$name] = $rows;
    }
    $p['bundle_default'] ??= 0;

    $images = array_values(array_diff((array) ($_POST['images'] ?? []), (array) ($_POST['delete_images'] ?? [])));
    $main = (string) ($_POST['main_image'] ?? '');
    if (in_array($main, $images, true)) {
        $images = array_merge([$main], array_diff($images, [$main]));
    }
    $p['images'] = array_values($images);
    return $p;
}

// ---------------------------------------------------------------- Дії (POST)

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$_POST && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
    flash('Файли завеликі — сервер їх не прийняв. Завантажуйте фото менше ' . ini_get('post_max_size') . ' за раз.');
    header('Location: admin-products.php');
    exit;
}
require_csrf();
$action = $_POST['action'] ?? '';
$formErrors = [];

if ($action === 'toggle' || $action === 'delete' || $action === 'duplicate') {
    $id = (string) ($_POST['product_id'] ?? '');
    with_products(function (array $products) use ($id, $action) {
        foreach ($products as $i => $p) {
            if ($p['id'] !== $id) {
                continue;
            }
            if ($action === 'toggle') {
                $products[$i]['active'] = empty($p['active']);
                flash($products[$i]['active'] ? "«{$p['name']}» тепер показується на сайті" : "«{$p['name']}» приховано з сайту");
            } elseif ($action === 'delete') {
                foreach ($p['images'] ?? [] as $img) {
                    delete_image($img);
                }
                unset($products[$i]);
                flash("«{$p['name']}» видалено");
            } else {
                $copy = $p;
                $copy['id'] = 'p' . bin2hex(random_bytes(5));
                $copy['name'] .= ' (копія)';
                $copy['slug'] = unique_slug($p['slug'] . '-kopiia', $products, '');
                $copy['active'] = false;
                $copy['images'] = array_values(array_filter(array_map(fn($img) => copy_image($img, $copy['slug']), $p['images'] ?? [])));
                array_splice($products, $i + 1, 0, [$copy]);
                flash("Створено копію «{$p['name']}». Вона прихована, поки ви її не відредагуєте й не увімкнете.");
            }
            break;
        }
        return array_values($products);
    });
    header('Location: admin-products.php');
    exit;
}

if ($action === 'save') {
    $product = product_from_post();
    $all = read_products();

    // Фото можуть бути лише ті, що вже належать цьому товару (нові додаються через завантаження)
    $stored = current(array_filter($all, fn($sp) => $sp['id'] === $product['id'])) ?: null;
    if ($product['id'] !== '' && !$stored) {
        flash('Товар не знайдено — можливо, його видалили в іншій вкладці.');
        header('Location: admin-products.php');
        exit;
    }
    $product['images'] = array_values(array_intersect($product['images'], $stored['images'] ?? []));

    if ($product['name'] === '') {
        $formErrors[] = 'Вкажіть назву товару';
    }
    $product['slug'] = slugify($product['slug'] !== '' ? $product['slug'] : $product['name']);
    if ($product['slug'] === '') {
        $product['slug'] = 'tovar';
    }
    $product['slug'] = unique_slug($product['slug'], $all, $product['id']);
    if (!isset(config()['themes'][$product['theme']])) {
        $product['theme'] = 'default';
    }
    if (!isset(BADGE_POSITIONS[$product['badges_position']])) {
        $product['badges_position'] = 'top-left';
    }
    foreach ($product['bundles'] as $i => $b) {
        if ($b['title'] === '' || (int) $b['price'] <= 0) {
            $formErrors[] = 'Комплект №' . ($i + 1) . ': потрібні назва і ціна';
        }
    }
    if (!$product['bundles']) {
        $formErrors[] = 'Додайте хоча б один комплект з ціною';
    }

    if (!$formErrors) {
        [$uploaded, $uploadErrors] = handle_uploads($product['slug']);
        $product['images'] = array_merge($product['images'], $uploaded);
        foreach ($product['bundles'] as &$b) {
            $b['price'] = (int) $b['price'];
            $b['old_price'] = (int) $b['old_price'];
            $b['cost'] = $b['cost'] === '' ? null : (int) $b['cost']; // null — собівартість не вказана
        }
        unset($b);

        $isNew = $product['id'] === '';
        if ($isNew) {
            $product['id'] = 'p' . bin2hex(random_bytes(5));
        }
        with_products(function (array $products) use ($product, $isNew) {
            if ($isNew) {
                $products[] = $product;
                return $products;
            }
            foreach ($products as $i => $p) {
                if ($p['id'] === $product['id']) {
                    // фото, прибрані у формі, видаляємо з диска
                    foreach (array_diff($p['images'] ?? [], $product['images']) as $img) {
                        delete_image($img);
                    }
                    $products[$i] = $product;
                }
            }
            return $products;
        });

        flash('Збережено «' . $product['name'] . '»' . ($uploadErrors ? '. Не завантажено: ' . implode('; ', $uploadErrors) : ''));
        header('Location: admin-products.php?edit=' . urlencode($product['id']));
        exit;
    }
}

// ---------------------------------------------------------------- Форма товару

if (isset($_GET['edit']) || isset($_GET['new']) || $formErrors) {
    if (!isset($product)) {
        $product = empty_product();
        if (isset($_GET['edit'])) {
            foreach (read_products() as $p) {
                if ($p['id'] === $_GET['edit']) {
                    $product = array_merge(empty_product(), $p);
                }
            }
        }
    }
    $p = $product;
    $isNew = $p['id'] === '';

    $input = fn(string $name, string $label, string $hint = '', string $placeholder = '') =>
        '<label class="block"><span class="block text-xs font-semibold text-stone-600 mb-1">' . h($label) . '</span>'
        . '<input type="text" name="' . $name . '" value="' . h($p[$name] ?? '') . '" placeholder="' . h($placeholder) . '" class="w-full border rounded-lg px-3 py-2">'
        . ($hint ? '<span class="block text-xs text-stone-400 mt-1">' . $hint . '</span>' : '') . '</label>';
    $textarea = fn(string $name, string $label, string $hint = '', int $rows = 3) =>
        '<label class="block"><span class="block text-xs font-semibold text-stone-600 mb-1">' . h($label) . '</span>'
        . '<textarea name="' . $name . '" rows="' . $rows . '" class="w-full border rounded-lg px-3 py-2">' . h(is_array($p[$name]) ? implode("\n", $p[$name]) : $p[$name]) . '</textarea>'
        . ($hint ? '<span class="block text-xs text-stone-400 mt-1">' . $hint . '</span>' : '') . '</label>';

    $repeaterRow = function (string $name, string|int $key, array $row) use ($REPEATERS, $p): string {
        $html = '<div class="rep-row border rounded-xl p-3 bg-stone-50 grid grid-cols-1 md:grid-cols-12 gap-2 items-end">';
        foreach ($REPEATERS[$name] as $f => [$label, $type, $w]) {
            $fname = "{$name}[{$key}][{$f}]";
            if ($type === 'checkbox') {
                $checked = !empty($row[$f]) ? 'checked' : '';
                $html .= "<label class=\"{$w} flex items-center gap-1.5 text-xs\"><input type=\"checkbox\" name=\"{$fname}\" value=\"1\" {$checked}> " . h($label) . '</label>';
                continue;
            }
            $val = h($row[$f] ?? '');
            $field = $type === 'textarea'
                ? "<textarea name=\"{$fname}\" rows=\"2\" class=\"w-full border rounded-lg px-2 py-1.5\">{$val}</textarea>"
                : "<input type=\"" . ($type === 'number' ? 'number" min="0' : 'text') . "\" name=\"{$fname}\" value=\"{$val}\" class=\"w-full border rounded-lg px-2 py-1.5\">";
            $html .= "<label class=\"{$w}\"><span class=\"block text-xs text-stone-500 mb-0.5\">" . h($label) . "</span>{$field}</label>";
        }
        $html .= '<div class="md:col-span-12 flex items-center justify-between gap-2 text-xs">';
        if ($name === 'bundles') {
            $checked = is_int($key) && $key === (int) $p['bundle_default'] ? 'checked' : '';
            $html .= "<label class=\"flex items-center gap-1.5\"><input type=\"radio\" name=\"bundle_default\" value=\"{$key}\" {$checked}> Рекомендований (обраний за замовчуванням)</label>";
        } else {
            $html .= '<span></span>';
        }
        $html .= '<span class="flex gap-1"><button type="button" class="rep-up px-2 py-1 rounded border bg-white" title="Вище">↑</button>'
            . '<button type="button" class="rep-down px-2 py-1 rounded border bg-white" title="Нижче">↓</button>'
            . '<button type="button" class="rep-del px-2 py-1 rounded border bg-white text-red-600">Видалити</button></span></div></div>';
        return $html;
    };
    $repeater = function (string $name, string $addLabel) use ($p, $repeaterRow): string {
        $html = '<div class="space-y-2" data-repeater="' . $name . '"><div class="rep-rows space-y-2">';
        foreach ($p[$name] as $i => $row) {
            $html .= $repeaterRow($name, $i, $row);
        }
        $html .= '</div><template>' . $repeaterRow($name, '__KEY__', []) . '</template>'
            . '<button type="button" class="rep-add px-3 py-1.5 rounded-lg border border-dashed border-stone-400 text-stone-600 hover:bg-white">+ ' . h($addLabel) . '</button></div>';
        return $html;
    };

    admin_header($isNew ? 'Новий товар' : $p['name'], 'admin-products.php');
    ?>
    <div class="flex flex-wrap items-center justify-between gap-3">
        <a href="admin-products.php" class="text-stone-500 underline">← До списку товарів</a>
        <?php if (!$isNew): ?><a href="<?= h(product_url($p)) ?>" target="_blank" class="underline">Відкрити сторінку товару ↗</a><?php endif; ?>
    </div>

    <?php if ($formErrors): ?>
        <div class="bg-red-50 border border-red-200 text-red-700 rounded-xl px-4 py-3">
            <?= implode('<br>', array_map('h', $formErrors)) ?>
            <div class="text-xs mt-1">Якщо ви обирали нові фото — оберіть їх ще раз.</div>
        </div>
    <?php endif; ?>

    <form method="post" enctype="multipart/form-data" class="space-y-4">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="save">
        <input type="hidden" name="product_id" value="<?= h($p['id']) ?>">

        <section class="bg-white rounded-xl shadow-sm p-4 space-y-3">
            <h2 class="font-bold text-base">Основне</h2>
            <div class="grid md:grid-cols-2 gap-3">
                <?= $input('name', 'Назва товару *', 'Коротко, для адмінки та листів', "Гірлянда «Зимова казка»") ?>
                <?= $input('slug', 'Адреса сторінки', 'Латиниця, цифри, дефіс. Якщо порожньо — створиться з назви', 'zymova-kazka') ?>
            </div>
            <div class="grid md:grid-cols-2 gap-3 items-end">
                <label class="block"><span class="block text-xs font-semibold text-stone-600 mb-1">Кольорова тема</span>
                    <select name="theme" class="w-full border rounded-lg px-3 py-2">
                        <?php foreach ($cfg['themes'] as $key => $label): ?>
                            <option value="<?= h($key) ?>" <?= $p['theme'] === $key ? 'selected' : '' ?>><?= h($label) ?></option>
                        <?php endforeach; ?>
                    </select></label>
                <label class="flex items-center gap-2 py-2"><input type="checkbox" name="active" value="1" <?= $p['active'] ? 'checked' : '' ?> class="w-4 h-4"> Показувати на сайті</label>
            </div>
        </section>

        <section class="bg-white rounded-xl shadow-sm p-4 space-y-3">
            <h2 class="font-bold text-base">Комплекти і ціни</h2>
            <p class="text-xs text-stone-500">Перший комплект — це ціна на головному екрані. Знижка у % рахується автоматично зі старої ціни.
                🔒 Собівартість — скільки комплект коштує вам (закупка, пакування, подарунки); покупці її не бачать, вона потрібна для прибутку в Аналітиці.</p>
            <?= $repeater('bundles', 'Додати комплект') ?>
        </section>

        <section class="bg-white rounded-xl shadow-sm p-4 space-y-3">
            <h2 class="font-bold text-base">Додаткові товари у формі замовлення</h2>
            <p class="text-xs text-stone-500">
                Відмічені товари з'являться у формі під комплектами («Разом часто беруть») — покупець додає їх галочкою до цього ж замовлення.
                Береться перший комплект товару: його назва, фото, ціна і собівартість.
                Товар, який не має власної сторінки (батарейки, коробка), створіть як звичайний і зніміть «Показувати на сайті» — у формі він однаково з'явиться.
            </p>
            <?php $others = array_filter(read_products(), fn($o) => $o['id'] !== $p['id']); // і для секції «Також купують» нижче ?>
            <?php if (!$others): ?>
                <p class="text-stone-500">Інших товарів поки немає. <a href="?new=1" class="underline">Створіть товар</a>, щоб пропонувати його тут.</p>
            <?php else: ?>
                <div class="grid gap-2 sm:grid-cols-2">
                    <?php foreach ($others as $o): $ob = $o['bundles'][0] ?? null; ?>
                        <label class="flex items-center gap-2.5 border rounded-xl p-2.5 cursor-pointer hover:bg-stone-50">
                            <input type="checkbox" name="addons[]" value="<?= h($o['id']) ?>" <?= in_array($o['id'], $p['addons'] ?? [], true) ? 'checked' : '' ?> class="w-4 h-4">
                            <span class="w-10 h-10 rounded-lg overflow-hidden bg-stone-100 shrink-0 flex items-center justify-center">
                                <?php if (!empty($o['images'])): ?><img src="<?= h(image_url($o['images'][0])) ?>" alt="" class="w-full h-full object-cover"><?php else: ?>📦<?php endif; ?>
                            </span>
                            <span class="min-w-0">
                                <span class="block font-semibold truncate"><?= h($o['name']) ?></span>
                                <span class="block text-xs text-stone-500">
                                    <?= $ob ? '+' . (int) $ob['price'] . ' грн · ' . h($ob['title']) : '<span class="text-red-600">немає комплекту з ціною</span>' ?>
                                    <?= empty($o['active']) ? ' · прихований' : '' ?>
                                </span>
                            </span>
                        </label>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>

        <section class="bg-white rounded-xl shadow-sm p-4 space-y-3">
            <h2 class="font-bold text-base">З цим товаром також купують</h2>
            <p class="text-xs text-stone-500">
                Секція з картками інших товарів після форми замовлення — з посиланнями на їхні сторінки.
                Показуються лише товари, що є на сайті (приховані не мають своєї сторінки). Порядок — як у списку товарів. Нічого не відмічено — секції немає.
            </p>
            <?php if (!$others): ?>
                <p class="text-stone-500">Інших товарів поки немає.</p>
            <?php else: ?>
                <div class="grid gap-2 sm:grid-cols-2">
                    <?php foreach ($others as $o): $ob = $o['bundles'][0] ?? null; $usable = !empty($o['active']) && $ob; ?>
                        <label class="flex items-center gap-2.5 border rounded-xl p-2.5 <?= $usable ? 'cursor-pointer hover:bg-stone-50' : 'opacity-50' ?>"
                               <?= $usable ? '' : 'title="Товар прихований або без ціни — на сайті не показується"' ?>>
                            <input type="checkbox" name="related[]" value="<?= h($o['id']) ?>" <?= in_array($o['id'], $p['related'] ?? [], true) ? 'checked' : '' ?> class="w-4 h-4">
                            <span class="w-10 h-10 rounded-lg overflow-hidden bg-stone-100 shrink-0 flex items-center justify-center">
                                <?php if (!empty($o['images'])): ?><img src="<?= h(image_url($o['images'][0])) ?>" alt="" class="w-full h-full object-cover"><?php else: ?>📦<?php endif; ?>
                            </span>
                            <span class="min-w-0">
                                <span class="block font-semibold truncate"><?= h($o['name']) ?></span>
                                <span class="block text-xs text-stone-500">
                                    <?= $ob ? 'від ' . (int) $ob['price'] . ' грн' : 'без ціни' ?><?= empty($o['active']) ? ' · прихований — не показується' : '' ?>
                                </span>
                            </span>
                        </label>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>

        <section class="bg-white rounded-xl shadow-sm p-4 space-y-3">
            <h2 class="font-bold text-base">Фото</h2>
            <?php if ($p['images']): ?>
            <div class="grid grid-cols-2 sm:grid-cols-4 md:grid-cols-6 gap-3">
                <?php foreach ($p['images'] as $i => $img): ?>
                <div class="border rounded-xl overflow-hidden bg-stone-50 text-xs">
                    <input type="hidden" name="images[]" value="<?= h($img) ?>">
                    <img src="<?= h(image_url($img)) ?>" alt="" class="w-full aspect-square object-cover">
                    <div class="p-2 space-y-1">
                        <label class="flex items-center gap-1.5"><input type="radio" name="main_image" value="<?= h($img) ?>" <?= $i === 0 ? 'checked' : '' ?>> Головне</label>
                        <label class="flex items-center gap-1.5 text-red-600"><input type="checkbox" name="delete_images[]" value="<?= h($img) ?>"> Видалити</label>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
            <label class="block">
                <span class="block text-xs font-semibold text-stone-600 mb-1">Додати фото (можна кілька одразу)</span>
                <input type="file" name="new_images[]" multiple accept="image/jpeg,image/png,image/webp,image/gif" class="block w-full text-sm">
                <span class="block text-xs text-stone-400 mt-1">JPG, PNG, WEBP. Найкраще квадратні, від 1000×1000 px. Сервер приймає до <?= h(ini_get('upload_max_filesize')) ?> на файл.</span>
            </label>
            <div class="grid md:grid-cols-2 gap-3">
                <div class="space-y-3">
                    <?= $textarea('image_badges', 'Бейджі на фото', 'Кожен з нового рядка. Перший — яскравий', 2) ?>
                    <label class="block"><span class="block text-xs font-semibold text-stone-600 mb-1">Де показувати бейджі</span>
                        <select name="badges_position" class="w-full border rounded-lg px-3 py-2">
                            <?php foreach (BADGE_POSITIONS as $key => $label): ?>
                                <option value="<?= h($key) ?>" <?= ($p['badges_position'] ?? 'top-left') === $key ? 'selected' : '' ?>><?= h($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <span class="block text-xs text-stone-400 mt-1">Оберіть кут, де бейджі не закривають текст на фото</span></label>
                </div>
                <div class="space-y-3">
                    <?= $input('image_caption_left', 'Підпис на фото зліва', '', '✨ Тепле біле світло') ?>
                    <?= $input('image_caption_right', 'Підпис на фото справа', '', '10 будиночків • 2 метри') ?>
                </div>
            </div>
        </section>

        <section class="bg-white rounded-xl shadow-sm p-4 space-y-3">
            <h2 class="font-bold text-base">Головний екран</h2>
            <?= $input('banner', 'Верхній банер', 'Частини розділяйте символом |. **Текст у зірочках** буде жирним. Порожньо — банер не показується') ?>
            <div class="grid md:grid-cols-2 gap-3">
                <?= $input('title', 'Заголовок') ?>
                <?= $input('title_accent', 'Кольорова частина заголовка', 'Показується після заголовка іншим кольором') ?>
            </div>
            <?= $textarea('subtitle', 'Опис під заголовком') ?>
            <?= $textarea('chips', 'Короткі переваги (плашки)', 'Кожна з нового рядка, можна з емодзі', 3) ?>
            <div class="grid md:grid-cols-3 gap-3">
                <?= $input('stock_text', 'Наявність у шапці', 'Порожньо — не показується', 'В наявності (залишилось 14 шт.)') ?>
                <?= $input('rating', 'Рейтинг', 'Порожньо — не показується', '4.9') ?>
                <?= $input('rating_count', 'Кількість відгуків', '', '148') ?>
            </div>
        </section>

        <section class="bg-white rounded-xl shadow-sm p-4 space-y-3">
            <h2 class="font-bold text-base">Картка ціни та форма</h2>
            <div class="grid md:grid-cols-3 gap-3">
                <?= $input('promo_label', 'Назва акції в таймері', 'Перед відсотком знижки. Порожньо — «Акційна ціна»', 'Новорічна ціна') ?>
                <?= $input('unit_hint', 'Підказка ціни для 1 шт.', 'Після «Ви економите … грн ·». Порожньо — не показується', '~35 грн за будиночок') ?>
                <?= $input('gallery_title', 'Заголовок галереї', 'Секція з фото після характеристик. Порожньо — «Як це виглядає вдома»', 'Як гірлянда виглядає вдома') ?>
            </div>
            <div class="grid md:grid-cols-2 gap-3">
                <?= $textarea('trust_badges', 'Іконки довіри під кнопкою (3 шт.)', 'Кожна з нового рядка, емодзі на початку. Порожньо — оплата на пошті / відправка сьогодні / огляд перед оплатою', 3) ?>
                <?= $textarea('safe_points', 'Блок «Замовляти безпечно» у формі (десктоп)', 'Кожен пункт з нового рядка. Порожньо — стандартні пункти без батарейок', 4) ?>
            </div>
            <?= $input('ship_text', 'Рядок доставки під кнопкою «Замовити»', 'Показується як є, дати пишіть самі. Емодзі на початку — іконка. **Текст у зірочках** буде жирним. Порожньо — рядок не показується', '🚚 Замовте сьогодні — отримаєте 2–3 грудня') ?>
        </section>

        <section class="bg-white rounded-xl shadow-sm p-4 space-y-3">
            <h2 class="font-bold text-base">Переваги</h2>
            <div class="grid md:grid-cols-2 gap-3">
                <?= $input('benefits_title', 'Заголовок блоку') ?>
                <?= $input('benefits_subtitle', 'Підзаголовок') ?>
            </div>
            <?= $repeater('benefits', 'Додати перевагу') ?>
        </section>

        <section class="bg-white rounded-xl shadow-sm p-4 space-y-3">
            <h2 class="font-bold text-base">Характеристики</h2>
            <?= $repeater('specs', 'Додати характеристику') ?>
            <?= $input('specs_note', 'Примітка під таблицею (бонус, комплектація)', '**Текст у зірочках** буде жирним') ?>
        </section>

        <section class="bg-white rounded-xl shadow-sm p-4 space-y-3">
            <h2 class="font-bold text-base">Відгуки</h2>
            <?= $input('reviews_subtitle', 'Підзаголовок блоку', '', 'Більше 500 українських сімей вже прикрасили свої оселі') ?>
            <?= $repeater('reviews', 'Додати відгук') ?>
        </section>

        <section class="bg-white rounded-xl shadow-sm p-4 space-y-3">
            <h2 class="font-bold text-base">Часті запитання</h2>
            <?= $repeater('faq', 'Додати питання') ?>
        </section>

        <section class="bg-white rounded-xl shadow-sm p-4 space-y-3">
            <h2 class="font-bold text-base">SEO (для Google і превʼю в месенджерах)</h2>
            <p class="text-xs text-stone-500">Мікророзмітка для Google (ціна, наявність, фото), canonical, прев'ю для месенджерів і sitemap.xml генеруються автоматично.</p>
            <?= $input('seo_title', 'Заголовок вкладки', 'До ~60 символів. Порожньо — використовується назва товару') ?>
            <?= $textarea('seo_description', 'Опис', 'До ~160 символів. Порожньо — береться початок опису під заголовком', 2) ?>
            <label class="flex items-start gap-2">
                <input type="checkbox" name="schema_reviews" value="1" <?= !empty($p['schema_reviews']) ? 'checked' : '' ?> class="w-4 h-4 mt-0.5">
                <span>Додати рейтинг і відгуки в розмітку Google (зірочки в пошуку)
                    <span class="block text-xs text-amber-700">Вмикайте лише якщо відгуки й рейтинг справжні — за вигадані Google може зняти сайт з розширених результатів.</span></span>
            </label>
        </section>

        <div class="sticky bottom-0 bg-stone-100/90 backdrop-blur py-3 flex gap-3">
            <button class="bg-stone-900 text-white rounded-lg px-6 py-2.5 font-semibold">Зберегти</button>
            <a href="admin-products.php" class="px-4 py-2.5 text-stone-600">Скасувати</a>
        </div>
    </form>

    <script>
        document.querySelectorAll('[data-repeater]').forEach(rep => {
            const rows = rep.querySelector('.rep-rows');
            const tpl = rep.querySelector('template').innerHTML;
            rep.querySelector('.rep-add').addEventListener('click', () => {
                rows.insertAdjacentHTML('beforeend', tpl.replaceAll('__KEY__', 'n' + Date.now()));
            });
            rows.addEventListener('click', e => {
                const row = e.target.closest('.rep-row');
                if (!row) return;
                if (e.target.closest('.rep-del')) row.remove();
                if (e.target.closest('.rep-up') && row.previousElementSibling) row.after(row.previousElementSibling);
                if (e.target.closest('.rep-down') && row.nextElementSibling) row.before(row.nextElementSibling);
            });
        });
    </script>
    <?php
    admin_footer();
    exit;
}

// ---------------------------------------------------------------- Список товарів

$products = read_products();
// скільки разів товар замовляли — і як основний, і як додатковий
$orderCounts = [];
foreach (read_orders() as $o) {
    foreach (order_items($o) as $item) {
        $orderCounts[$item['product']] = ($orderCounts[$item['product']] ?? 0) + 1;
    }
}
// для кожного товару — назви товарів, у формі яких він пропонується як додатковий
$addonOf = [];
foreach ($products as $prod) {
    foreach ($prod['addons'] ?? [] as $id) {
        $addonOf[$id][] = $prod['name'];
    }
}

admin_header('Товари', 'admin-products.php');
?>
    <div class="flex flex-wrap items-center justify-between gap-3">
        <p class="text-stone-500">Головна сторінка сайту показує перший активний товар зі списку.</p>
        <a href="?new=1" class="bg-stone-900 text-white rounded-lg px-4 py-2 font-semibold">+ Новий товар</a>
    </div>

    <?php if (!$products): ?>
        <p class="bg-white rounded-xl p-8 text-center text-stone-500">Товарів поки немає. Натисніть «Новий товар».</p>
    <?php endif; ?>

    <div class="space-y-2">
    <?php foreach ($products as $p): $first = $p['bundles'][0] ?? null; ?>
        <div class="bg-white rounded-xl shadow-sm p-3 flex flex-wrap items-center gap-4 <?= empty($p['active']) ? 'opacity-60' : '' ?>">
            <div class="w-16 h-16 rounded-lg overflow-hidden bg-stone-100 shrink-0 flex items-center justify-center">
                <?php if (!empty($p['images'])): ?><img src="<?= h(image_url($p['images'][0])) ?>" alt="" class="w-full h-full object-cover"><?php else: ?>📦<?php endif; ?>
            </div>
            <div class="flex-1 min-w-[200px]">
                <div class="font-semibold"><?= h($p['name']) ?></div>
                <a href="<?= h(product_url($p)) ?>" target="_blank" class="text-xs text-blue-700 underline"><?= h(product_url($p)) ?></a>
                <div class="text-xs text-stone-500 mt-0.5">
                    <?= $first ? 'від ' . (int) $first['price'] . ' грн' : 'без ціни' ?> ·
                    <?php if (array_filter($p['bundles'] ?? [], fn($b) => !isset($b['cost']) || $b['cost'] === '')): ?>
                        <a href="?edit=<?= h(urlencode($p['id'])) ?>" class="text-amber-700 underline">не вказано собівартість</a> ·
                    <?php endif; ?>
                    <?= count($p['bundles'] ?? []) ?> компл. ·
                    <?= $orderCounts[$p['slug']] ?? 0 ?> замовлень
                </div>
                <?php if (!empty($addonOf[$p['id']])): ?>
                    <div class="text-xs text-violet-700 mt-0.5">➕ Додатковий у формі: <?= h(implode(', ', $addonOf[$p['id']])) ?></div>
                <?php endif; ?>
            </div>
            <span class="text-xs px-2 py-0.5 rounded-full <?= !empty($p['active']) ? 'bg-emerald-100 text-emerald-800' : 'bg-stone-200 text-stone-600' ?>">
                <?= !empty($p['active']) ? 'На сайті' : 'Приховано' ?>
            </span>
            <div class="flex flex-wrap gap-1.5">
                <a href="?edit=<?= h(urlencode($p['id'])) ?>" class="px-3 py-1.5 rounded-lg bg-stone-900 text-white">Редагувати</a>
                <?php foreach (['duplicate' => 'Дублювати', 'toggle' => !empty($p['active']) ? 'Приховати' : 'Показати', 'delete' => 'Видалити'] as $act => $label): ?>
                <form method="post" <?= $act === 'delete' ? 'onsubmit="return confirm(\'Видалити товар «' . h(addslashes($p['name'])) . '» разом з фото? Замовлення залишаться.\')"' : '' ?>>
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="<?= $act ?>">
                    <input type="hidden" name="product_id" value="<?= h($p['id']) ?>">
                    <button class="px-3 py-1.5 rounded-lg border <?= $act === 'delete' ? 'text-red-600' : '' ?>"><?= $label ?></button>
                </form>
                <?php endforeach; ?>
            </div>
        </div>
    <?php endforeach; ?>
    </div>
<?php
admin_footer();
