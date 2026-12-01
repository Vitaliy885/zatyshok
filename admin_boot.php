<?php
// Спільне для сторінок адмінки: вхід за паролем, відновлення пароля через пошту, CSRF-захист, шапка з вкладками.

require __DIR__ . '/lib.php';

const RESET_CODE_TTL     = 15 * 60; // код відновлення діє 15 хв
const RESET_RESEND_EVERY = 2 * 60;  // новий код — не частіше ніж раз на 2 хв
const RESET_MAX_TRIES    = 5;       // після 5 невірних спроб код згорає
const MIN_PASSWORD_LEN   = 8;

session_start();
$cfg = config();

/** Пошта, прив'язана до адмінки (для відновлення пароля і сповіщень). За замовчуванням — owner_email. */
function admin_email(): string
{
    return read_settings()['admin_email'] ?? config()['owner_email'];
}

/** Пароль з Налаштувань (хеш), а поки його не змінювали — admin_password з config.php. */
function check_admin_password(string $password): bool
{
    $s = read_settings();
    return isset($s['password_hash'])
        ? password_verify($password, $s['password_hash'])
        : hash_equals((string) config()['admin_password'], $password);
}

/** Помилка в новому паролі або null, якщо все гаразд. */
function new_password_error(string $password, string $repeat): ?string
{
    return match (true) {
        mb_strlen($password) < MIN_PASSWORD_LEN => 'Пароль має бути щонайменше з ' . MIN_PASSWORD_LEN . ' символів',
        $password !== $repeat                   => 'Паролі не збігаються',
        $password === 'change-me'               => 'Оберіть інший пароль',
        default                                 => null,
    };
}

/** Зберігає новий пароль, скидає код відновлення і розлогінює інші пристрої. Сповіщає на пошту. */
function set_admin_password(string $password): void
{
    with_settings(function (array $s) use ($password) {
        $s['password_hash'] = password_hash($password, PASSWORD_DEFAULT);
        $s['auth_version'] = ($s['auth_version'] ?? 0) + 1;
        unset($s['reset_hash'], $s['reset_expires'], $s['reset_tries'], $s['reset_sent_at']);
        return $s;
    });
    $_SESSION['auth_version'] = read_settings()['auth_version']; // поточна сесія лишається активною
    send_mail(admin_email(), 'Пароль адмінки змінено — ' . config()['shop_name'],
        'Пароль до адмінки ' . config()['shop_name'] . ' змінено ' . date('d.m.Y H:i')
        . ' (IP ' . ($_SERVER['REMOTE_ADDR'] ?? '?') . ").\nУсі інші пристрої розлогінено.\n\n"
        . "Якщо це були не ви — скористайтеся «Забули пароль?» на сторінці входу.\n");
}

function login_session(): void
{
    session_regenerate_id(true);
    $_SESSION['admin'] = true;
    $_SESSION['csrf'] = bin2hex(random_bytes(16));
    $_SESSION['auth_version'] = read_settings()['auth_version'] ?? 0;
}

function auth_page(string $title, string $body): never
{
    $cfg = config();
    ?><!DOCTYPE html>
<html lang="uk"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex, nofollow"><title><?= h($title) ?> — Адмінка</title><?= favicon_tags() ?><?= stylesheet_tag() ?></head>
<body class="bg-stone-100 min-h-screen flex items-center justify-center p-4 text-sm">
<div class="bg-white rounded-2xl shadow p-6 w-full max-w-xs space-y-3">
    <h1 class="font-bold text-lg">Адмінка <?= h($cfg['shop_name']) ?></h1>
    <?= $body ?>
</div></body></html><?php
    exit;
}

if (isset($_GET['logout'])) {
    session_destroy();
    header('Location: admin.php');
    exit;
}

// Пароль змінили на іншому пристрої — ця сесія більше не дійсна
if (!empty($_SESSION['admin']) && ($_SESSION['auth_version'] ?? 0) !== (read_settings()['auth_version'] ?? 0)) {
    $_SESSION = [];
}

if (empty($_SESSION['admin'])) {
    $error = $notice = '';
    $action = (string) ($_POST['auth'] ?? '');

    if ($action === 'login') {
        if (check_admin_password((string) ($_POST['password'] ?? ''))) {
            login_session();
            header('Location: ' . basename($_SERVER['SCRIPT_NAME']));
            exit;
        }
        sleep(1); // гальмуємо підбір пароля
        $error = 'Невірний пароль';
    }

    // Крок 1 відновлення: код на прив'язану пошту. Відповідь однакова, чи збіглася пошта, — щоб не підказувати її.
    if ($action === 'forgot') {
        if (empty($cfg['smtp_pass'])) {
            $error = 'Пошта сайту не налаштована (smtp_pass у config.php), тому код надіслати неможливо.';
        } else {
            $email = trim((string) ($_POST['email'] ?? ''));
            $s = read_settings();
            if (strcasecmp($email, admin_email()) === 0 && time() - ($s['reset_sent_at'] ?? 0) >= RESET_RESEND_EVERY) {
                $code = (string) random_int(100000, 999999);
                with_settings(function (array $s) use ($code) {
                    $s['reset_hash'] = password_hash($code, PASSWORD_DEFAULT);
                    $s['reset_expires'] = time() + RESET_CODE_TTL;
                    $s['reset_tries'] = 0;
                    $s['reset_sent_at'] = time();
                    return $s;
                });
                send_mail(admin_email(), "Код для відновлення пароля: {$code}",
                    "Код для відновлення пароля адмінки {$cfg['shop_name']}: {$code}\n\n"
                    . 'Діє ' . (RESET_CODE_TTL / 60) . " хв. Якщо ви не запитували код — просто проігноруйте цей лист.\n");
            }
            $_SESSION['reset_notice'] = 'Якщо пошта збігається з прив\'язаною, ми надіслали на неї 6-значний код.';
            header('Location: admin.php?reset=1');
            exit;
        }
    }

    // Крок 2 відновлення: код + новий пароль
    if ($action === 'reset') {
        $code = preg_replace('/\D/', '', (string) ($_POST['code'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');
        $s = read_settings();
        if (empty($s['reset_hash']) || time() > ($s['reset_expires'] ?? 0) || ($s['reset_tries'] ?? 0) >= RESET_MAX_TRIES) {
            $error = 'Код недійсний або застарів. Запросіть новий.';
        } elseif (!password_verify($code, $s['reset_hash'])) {
            with_settings(function (array $s) {
                $s['reset_tries'] = ($s['reset_tries'] ?? 0) + 1;
                return $s;
            });
            sleep(1);
            $error = 'Невірний код';
        } elseif ($e = new_password_error($password, (string) ($_POST['password2'] ?? ''))) {
            $error = $e;
        } else {
            login_session();
            set_admin_password($password);
            flash('Пароль змінено, ви увійшли в адмінку');
            header('Location: admin.php');
            exit;
        }
    }

    $err = $error ? '<p class="text-red-600">' . h($error) . '</p>' : '';
    $input = fn(string $type, string $name, string $ph, string $extra = '') =>
        "<input type=\"{$type}\" name=\"{$name}\" placeholder=\"" . h($ph) . "\" required {$extra} class=\"w-full border rounded-lg px-3 py-2\">";
    $button = fn(string $label) => '<button class="w-full bg-stone-900 text-white rounded-lg py-2 font-semibold">' . h($label) . '</button>';

    if (isset($_GET['forgot'])) {
        auth_page('Відновлення пароля', $err
            . '<p class="text-stone-600">Вкажіть пошту, прив\'язану до адмінки, — надішлемо на неї код.</p>'
            . '<form method="post" action="admin.php?forgot=1" class="space-y-3"><input type="hidden" name="auth" value="forgot">'
            . $input('email', 'email', 'Пошта', 'autofocus') . $button('Надіслати код') . '</form>'
            . '<a href="admin.php" class="block text-center text-stone-500 underline">Назад до входу</a>');
    }
    if (isset($_GET['reset'])) {
        $notice = $_SESSION['reset_notice'] ?? '';
        unset($_SESSION['reset_notice']);
        auth_page('Новий пароль', ($notice ? '<p class="text-emerald-700">' . h($notice) . '</p>' : '') . $err
            . '<form method="post" action="admin.php?reset=1" class="space-y-3"><input type="hidden" name="auth" value="reset">'
            . $input('text', 'code', 'Код з листа', 'inputmode="numeric" autocomplete="one-time-code" autofocus')
            . $input('password', 'password', 'Новий пароль (від ' . MIN_PASSWORD_LEN . ' символів)', 'autocomplete="new-password"')
            . $input('password', 'password2', 'Повторіть пароль', 'autocomplete="new-password"')
            . $button('Змінити пароль') . '</form>'
            . '<a href="admin.php?forgot=1" class="block text-center text-stone-500 underline">Надіслати код ще раз</a>');
    }
    auth_page('Вхід', $err
        . '<form method="post" class="space-y-3"><input type="hidden" name="auth" value="login">'
        . $input('password', 'password', 'Пароль', 'autofocus autocomplete="current-password"') . $button('Увійти') . '</form>'
        . '<a href="admin.php?forgot=1" class="block text-center text-stone-500 underline">Забули пароль?</a>');
}

$csrf = $_SESSION['csrf'];

function require_csrf(): void
{
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && !hash_equals($_SESSION['csrf'] ?? '', (string) ($_POST['csrf'] ?? ''))) {
        http_response_code(400);
        exit('Сесія застаріла. Оновіть сторінку і спробуйте ще раз.');
    }
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . h($_SESSION['csrf']) . '">';
}

function flash(?string $message = null): ?string
{
    if ($message !== null) {
        $_SESSION['flash'] = $message;
        return null;
    }
    $m = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return $m;
}

function admin_header(string $title, string $tab): void
{
    $cfg = config();
    $tabs = [
        'admin-analytics.php' => 'Аналітика',
        'admin.php'           => 'Замовлення',
        'admin-products.php'  => 'Товари',
        'admin-settings.php'  => 'Налаштування',
    ];
    ?><!DOCTYPE html>
<html lang="uk">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title><?= h($title) ?> — <?= h($cfg['shop_name']) ?></title>
    <?= favicon_tags() ?>
    <?= stylesheet_tag() ?>
</head>
<body class="bg-stone-100 text-stone-800 text-sm">
<div class="max-w-6xl mx-auto p-4 space-y-4">
    <header class="flex flex-wrap items-center justify-between gap-3">
        <nav class="flex flex-wrap items-center gap-1 bg-white rounded-full p-1 shadow-sm">
            <?php foreach ($tabs as $file => $label): ?>
                <a href="<?= $file ?>" class="px-4 py-1.5 rounded-full font-semibold <?= $tab === $file ? 'bg-stone-900 text-white' : 'text-stone-600 hover:bg-stone-100' ?>"><?= $label ?></a>
            <?php endforeach; ?>
        </nav>
        <div class="flex items-center gap-3">
            <span class="font-bold"><?= h($cfg['shop_name']) ?></span>
            <a href="?logout=1" class="text-stone-500 underline">Вийти</a>
        </div>
    </header>
    <?php if (empty(read_settings()['password_hash']) && $tab !== 'admin-settings.php'): ?>
        <div class="bg-amber-50 border border-amber-200 text-amber-800 rounded-xl px-4 py-3">
            ⚠️ Ви входите зі стандартним паролем з config.php. <a href="admin-settings.php" class="underline font-semibold">Змініть його в Налаштуваннях</a>.
        </div>
    <?php endif; ?>
    <?php if ($m = flash()): ?>
        <div class="<?= str_starts_with($m, '⚠️') ? 'bg-red-50 border-red-200 text-red-700' : 'bg-emerald-50 border-emerald-200 text-emerald-800' ?> border rounded-xl px-4 py-3"><?= h($m) ?></div>
    <?php endif;
}

function admin_footer(): void
{
    echo "</div>\n</body>\n</html>\n";
}
