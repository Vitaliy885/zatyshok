<?php
// Адмінка → Налаштування: зміна пароля і пошти, прив'язаної до адмінки (для відновлення пароля),
// код підтвердження Google Search Console (виводиться мета-тегом на всіх сторінках сайту — search_console_tag()),
// ID Meta Pixel для реклами Facebook / Instagram (meta_pixel_tags() у meta_ads.php).

require __DIR__ . '/admin_boot.php';

$errors = ['password' => '', 'email' => '', 'gsc' => '', 'pixel' => ''];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'gsc') {
        // Google Search Console: приймаємо і весь <meta …> тег з Google, і лише код з content="…"
        $raw = trim((string) ($_POST['gsc'] ?? ''));
        $code = preg_match('/content\s*=\s*["\']([^"\']*)["\']/i', $raw, $m) ? trim($m[1]) : $raw;
        if ($code !== '' && !preg_match('/^[A-Za-z0-9_-]{10,100}$/', $code)) {
            $errors['gsc'] = 'Не схоже на код Google. Вставте тег <meta name="google-site-verification" content="…"> повністю.';
        } else {
            with_settings(function (array $s) use ($code) {
                $s['google_site_verification'] = $code;
                return $s;
            });
            flash($code === '' ? 'Код Google Search Console видалено з сайту.' : 'Код Google Search Console додано на сайт. Тепер натисніть «Підтвердити» в Search Console.');
            header('Location: admin-settings.php');
            exit;
        }
    } elseif ($action === 'pixel') {
        // Meta Pixel: приймаємо і сам ID (лише цифри), і весь код пікселя з Events Manager — ID беремо з fbq('init', '…')
        $raw = trim((string) ($_POST['pixel'] ?? ''));
        $id = preg_match('/fbq\(\s*[\'"]init[\'"]\s*,\s*[\'"](\d+)[\'"]/', $raw, $m) ? $m[1] : preg_replace('/\s+/', '', $raw);
        if ($id !== '' && !preg_match('/^\d{10,20}$/', $id)) {
            $errors['pixel'] = 'ID пікселя — це 15–16 цифр. Скопіюйте його в Events Manager → ваш піксель (або вставте весь код пікселя).';
        } else {
            with_settings(function (array $s) use ($id) {
                $s['meta_pixel_id'] = $id;
                return $s;
            });
            flash($id === '' ? 'Піксель Meta прибрано з сайту.' : "Піксель Meta {$id} додано на сайт.");
            header('Location: admin-settings.php');
            exit;
        }
    } elseif (!check_admin_password((string) ($_POST['current'] ?? ''))) {
        sleep(1);
        $errors[$action === 'email' ? 'email' : 'password'] = 'Невірний поточний пароль';
    } elseif ($action === 'password') {
        $new = (string) ($_POST['new'] ?? '');
        if ($e = new_password_error($new, (string) ($_POST['new2'] ?? ''))) {
            $errors['password'] = $e;
        } else {
            set_admin_password($new);
            flash('Пароль змінено. Інші пристрої розлогінено.');
            header('Location: admin-settings.php');
            exit;
        }
    } elseif ($action === 'email') {
        $email = trim((string) ($_POST['email'] ?? ''));
        $old = admin_email();
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors['email'] = 'Вкажіть коректну пошту';
        } else {
            with_settings(function (array $s) use ($email) {
                $s['admin_email'] = $email;
                return $s;
            });
            // тестовий лист на нову пошту — заодно перевірка, що вона правильна і пошта сайту працює
            $ok = send_mail($email, 'Пошту прив\'язано до адмінки — ' . $cfg['shop_name'],
                "Цю пошту прив'язано до адмінки {$cfg['shop_name']}.\n"
                . "На неї прийде код, якщо ви забудете пароль.\n");
            if (strcasecmp($old, $email) !== 0) {
                send_mail($old, 'Пошту адмінки змінено — ' . $cfg['shop_name'],
                    "До адмінки {$cfg['shop_name']} прив'язано іншу пошту: {$email} (" . date('d.m.Y H:i') . ").\n"
                    . "Якщо це були не ви — терміново змініть пароль.\n");
            }
            flash($ok
                ? "Пошту змінено на {$email}. Надіслали на неї тестовий лист."
                : "⚠️ Пошту змінено на {$email}, але тестовий лист не надіслано — перевірте налаштування пошти в config.php.");
            header('Location: admin-settings.php');
            exit;
        }
    }
}

$settings = read_settings();
$mailReady = !empty($cfg['smtp_pass']);

$field = fn(string $type, string $name, string $label, string $value = '', string $auto = '') =>
    '<label class="block"><span class="block text-xs font-semibold text-stone-600 mb-1">' . h($label) . '</span>'
    . "<input type=\"{$type}\" name=\"{$name}\" value=\"" . h($value) . "\" required autocomplete=\"{$auto}\" class=\"w-full border rounded-lg px-3 py-2\"></label>";
$errorLine = fn(string $e) => $e ? '<p class="text-red-600">' . h($e) . '</p>' : '';

admin_header('Налаштування', 'admin-settings.php');
?>
    <?php if (!$mailReady): ?>
        <div class="bg-amber-50 border border-amber-200 text-amber-800 rounded-xl px-4 py-3">
            ⚠️ Пошта сайту не налаштована (порожній <code>smtp_pass</code> у config.php) — код для відновлення пароля не прийде.
        </div>
    <?php endif; ?>

    <div class="grid gap-4 md:grid-cols-2 items-start">
        <form method="post" class="bg-white rounded-xl shadow-sm p-5 space-y-3">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="password">
            <h2 class="font-bold text-base">Пароль до адмінки</h2>
            <p class="text-stone-500">
                <?= empty($settings['password_hash'])
                    ? 'Зараз діє стандартний пароль з config.php — змініть його.'
                    : 'Після зміни всі інші пристрої буде розлогінено, а на пошту прийде сповіщення.' ?>
            </p>
            <?= $errorLine($errors['password']) ?>
            <?= $field('password', 'current', 'Поточний пароль', '', 'current-password') ?>
            <?= $field('password', 'new', 'Новий пароль (від ' . MIN_PASSWORD_LEN . ' символів)', '', 'new-password') ?>
            <?= $field('password', 'new2', 'Повторіть новий пароль', '', 'new-password') ?>
            <button class="bg-stone-900 text-white rounded-lg px-4 py-2 font-semibold">Змінити пароль</button>
        </form>

        <form method="post" class="bg-white rounded-xl shadow-sm p-5 space-y-3">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="email">
            <h2 class="font-bold text-base">Пошта адмінки</h2>
            <p class="text-stone-500">
                На неї приходить код, якщо забули пароль («Забули пароль?» на сторінці входу), і сповіщення про зміну пароля.
                Листи про нові замовлення, як і раніше, йдуть на <code><?= h($cfg['owner_email']) ?></code> з config.php.
            </p>
            <?= $errorLine($errors['email']) ?>
            <?= $field('email', 'email', 'Пошта', $_POST['email'] ?? admin_email(), 'email') ?>
            <?= $field('password', 'current', 'Поточний пароль (для підтвердження)', '', 'current-password') ?>
            <button class="bg-stone-900 text-white rounded-lg px-4 py-2 font-semibold">Зберегти пошту</button>
        </form>

        <form method="post" class="bg-white rounded-xl shadow-sm p-5 space-y-3 md:col-span-2">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="gsc">
            <h2 class="font-bold text-base">Google Search Console</h2>
            <ol class="text-stone-500 list-decimal pl-5 space-y-1">
                <li>У <a href="https://search.google.com/search-console" target="_blank" rel="noopener" class="underline">Search Console</a> додайте ресурс «Префікс URL» з адресою <code><?= h(absolute_url(base_url())) ?></code>.</li>
                <li>Оберіть спосіб підтвердження «Тег HTML», скопіюйте тег і вставте сюди → «Зберегти».</li>
                <li>Поверніться в Search Console і натисніть «Підтвердити». Код не видаляйте — без нього підтвердження злетить.</li>
                <li>Далі в розділі «Файли Sitemap» додайте: <code><?= h(absolute_url(base_url() . 'sitemap.xml')) ?></code></li>
            </ol>
            <?= $errorLine($errors['gsc']) ?>
            <label class="block"><span class="block text-xs font-semibold text-stone-600 mb-1">Тег або код підтвердження (порожньо — прибрати з сайту)</span>
                <input type="text" name="gsc" value="<?= h($_POST['gsc'] ?? ($settings['google_site_verification'] ?? '')) ?>" placeholder='<meta name="google-site-verification" content="…" />' class="w-full border rounded-lg px-3 py-2 font-mono text-sm"></label>
            <?php if (!empty($settings['google_site_verification'])): ?>
                <p class="text-emerald-700">✓ Код є на всіх сторінках сайту.</p>
            <?php endif; ?>
            <button class="bg-stone-900 text-white rounded-lg px-4 py-2 font-semibold">Зберегти</button>
        </form>

        <form method="post" class="bg-white rounded-xl shadow-sm p-5 space-y-3 md:col-span-2">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="pixel">
            <h2 class="font-bold text-base">Meta Pixel (реклама Facebook / Instagram)</h2>
            <p class="text-stone-500">
                Вставте ID пікселя з <a href="https://business.facebook.com/events_manager2" target="_blank" rel="noopener" class="underline">Events Manager</a>
                (15–16 цифр) або весь код пікселя — ID візьметься з нього. Піксель з'явиться на всіх сторінках магазину й сам надсилатиме події:
                перегляд сторінки, перегляд товару, початок оформлення і покупку (із сумою замовлення).
            </p>
            <?= $errorLine($errors['pixel']) ?>
            <label class="block"><span class="block text-xs font-semibold text-stone-600 mb-1">ID пікселя (порожньо — прибрати з сайту)</span>
                <input type="text" name="pixel" value="<?= h($_POST['pixel'] ?? ($settings['meta_pixel_id'] ?? '')) ?>" placeholder="123456789012345" class="w-full border rounded-lg px-3 py-2 font-mono text-sm"></label>
            <?php if (!empty($settings['meta_pixel_id'])): ?>
                <p class="text-emerald-700">✓ Піксель є на всіх сторінках магазину. Перевірити: розширення Meta Pixel Helper у Chrome або Events Manager → «Тестування подій».</p>
            <?php endif; ?>
            <button class="bg-stone-900 text-white rounded-lg px-4 py-2 font-semibold">Зберегти</button>
        </form>
    </div>
<?php
admin_footer();
