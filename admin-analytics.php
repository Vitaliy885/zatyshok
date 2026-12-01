<?php
// Адмінка → Аналітика: продажі, виторг, собівартість і прибуток за період, по днях і по товарах.

require __DIR__ . '/admin_boot.php';

$PERIODS = [
    'today'      => 'Сьогодні',
    '7'          => '7 днів',
    '30'         => '30 днів',
    'month'      => 'Цей місяць',
    'prev_month' => 'Минулий місяць',
    'all'        => 'Весь час',
];
$BASES = [
    'active' => 'Усі, крім скасованих',
    'done'   => 'Лише виконані (гроші отримано)',
];

$orders = read_orders();
$get = fn(string $k) => is_string($_GET[$k] ?? null) ? $_GET[$k] : '';
$period = isset($PERIODS[$get('period')]) || $get('period') === 'custom' ? $get('period') : '30';
$basis = isset($BASES[$get('basis')]) ? $get('basis') : 'active';

// --- Межі періоду (включно) ---
$today = date('Y-m-d');
$isDate = fn($d) => is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && strtotime($d);
[$from, $to] = match ($period) {
    'today'      => [$today, $today],
    '7'          => [date('Y-m-d', strtotime('-6 days')), $today],
    '30'         => [date('Y-m-d', strtotime('-29 days')), $today],
    'month'      => [date('Y-m-01'), $today],
    'prev_month' => [date('Y-m-01', strtotime('first day of last month')), date('Y-m-t', strtotime('first day of last month'))],
    'all'        => [$orders ? substr(min(array_column($orders, 'created_at')), 0, 10) : $today, $today],
    'custom'     => [$isDate($get('from')) ? $get('from') : $today, $isDate($get('to')) ? $get('to') : $today],
};
if ($from > $to) {
    [$from, $to] = [$to, $from];
}
$days = (int) round((strtotime($to) - strtotime($from)) / 86400) + 1;

// --- Собівартість замовлення: збережена при оформленні, а для старих замовлень — поточна з товару ---
$bundleCosts = [];
foreach (read_products() as $p) {
    foreach ($p['bundles'] ?? [] as $b) {
        if (isset($b['cost']) && $b['cost'] !== '') {
            $bundleCosts[$p['slug'] . '|' . $b['title']] = (int) $b['cost'];
        }
    }
}
// Рахуємо по позиціях замовлення (основний комплект + додаткові товари), щоб прибуток ділився між товарами правильно
$itemCost = fn(array $i): ?int => $i['cost'] ?? $bundleCosts[$i['product'] . '|' . $i['bundle']] ?? null;

$inRange = fn(array $o, string $a, string $b) => ($d = substr($o['created_at'], 0, 10)) >= $a && $d <= $b;
$counts = fn(array $o) => $basis === 'done' ? $o['status'] === 'done' : $o['status'] !== 'cancelled';

/** Підсумки по набору позицій: orders = кількість позицій, unknown = позицій без собівартості. */
$summarizeItems = function (array $items) use ($itemCost): array {
    $s = ['orders' => 0, 'revenue' => 0, 'cost' => 0, 'known_revenue' => 0, 'unknown' => 0];
    foreach ($items as $i) {
        $s['orders']++;
        $s['revenue'] += (int) $i['price'];
        $c = $itemCost($i);
        if ($c === null) {
            $s['unknown']++;
        } else {
            $s['cost'] += $c;
            $s['known_revenue'] += (int) $i['price'];
        }
    }
    $s['profit'] = $s['known_revenue'] - $s['cost'];
    $s['margin'] = $s['known_revenue'] > 0 ? $s['profit'] / $s['known_revenue'] * 100 : null;
    return $s;
};

/** Підсумки по набору замовлень: orders = кількість замовлень, unknown = замовлень, де хоч одна позиція без собівартості. */
$summarize = function (array $orders) use ($summarizeItems, $itemCost): array {
    $s = $summarizeItems(array_merge([], ...array_map('order_items', array_values($orders))));
    $s['orders'] = count($orders);
    $s['unknown'] = count(array_filter($orders, fn($o) => in_array(null, array_map($itemCost, order_items($o)), true)));
    $s['avg'] = $s['orders'] ? $s['revenue'] / $s['orders'] : 0;
    return $s;
};

$periodAll = array_filter($orders, fn($o) => $inRange($o, $from, $to)); // усі, включно зі скасованими
$counted = array_filter($periodAll, $counts);
$sum = $summarize($counted);

// Попередній період такої ж довжини — для порівняння
$prev = null;
if ($period !== 'all') {
    $pTo = date('Y-m-d', strtotime($from . ' -1 day'));
    $pFrom = date('Y-m-d', strtotime($pTo . ' -' . ($days - 1) . ' days'));
    $prev = $summarize(array_filter($orders, fn($o) => $inRange($o, $pFrom, $pTo) && $counts($o)));
}

// --- Статуси (усі замовлення періоду) ---
$byStatus = array_fill_keys(array_keys($cfg['statuses']), ['n' => 0, 'sum' => 0]);
$refused = 0;
foreach ($periodAll as $o) {
    $byStatus[$o['status']] ??= ['n' => 0, 'sum' => 0];
    $byStatus[$o['status']]['n']++;
    $byStatus[$o['status']]['sum'] += (int) $o['price'];
    $refused += np_status_group($o['np_status']['code'] ?? 0) === 'refused';
}
$cancelRate = $periodAll ? $byStatus['cancelled']['n'] / count($periodAll) * 100 : 0;

// --- Графік: по днях, а для довгих періодів — по місяцях ---
$byMonth = $days > 62;
$buckets = [];
for ($t = strtotime($from); $t <= strtotime($to); $t = strtotime($byMonth ? 'first day of next month' : '+1 day', $t)) {
    $buckets[date($byMonth ? 'Y-m' : 'Y-m-d', $t)] = ['revenue' => 0, 'cost' => 0, 'unknown' => 0, 'orders' => 0];
}
foreach ($counted as $o) {
    $k = substr($o['created_at'], 0, $byMonth ? 7 : 10);
    if (!isset($buckets[$k])) {
        continue;
    }
    $buckets[$k]['orders']++;
    foreach (order_items($o) as $item) {
        $c = $itemCost($item);
        $buckets[$k]['revenue'] += (int) $item['price'];
        if ($c === null) {
            $buckets[$k]['unknown'] += (int) $item['price'];
        } else {
            $buckets[$k]['cost'] += $c;
        }
    }
}
$chartMax = max(1, ...array_column($buckets, 'revenue'));
$MONTHS = ['01' => 'січ', '02' => 'лют', '03' => 'бер', '04' => 'кві', '05' => 'тра', '06' => 'чер',
           '07' => 'лип', '08' => 'сер', '09' => 'вер', '10' => 'жов', '11' => 'лис', '12' => 'гру'];
$bucketLabel = fn(string $k) => $byMonth ? $MONTHS[substr($k, 5, 2)] . ' ' . substr($k, 2, 2) : date('d.m', strtotime($k));
$labelEvery = max(1, (int) ceil(count($buckets) / 10));

// --- По товарах і комплектах ---
$byProduct = [];
$withAddons = $addonRevenue = 0;
foreach ($counted as $o) {
    $hasAddon = false;
    foreach (order_items($o) as $item) {
        $name = $item['product_name'] ?: $item['product'] ?: '—';
        $byProduct[$name]['bundles'][$item['bundle']][] = $item;
        $byProduct[$name]['all'][] = $item;
        if ($item['addon']) {
            $hasAddon = true;
            $addonRevenue += (int) $item['price'];
        }
    }
    $withAddons += $hasAddon;
}
uasort($byProduct, fn($a, $b) => array_sum(array_column($b['all'], 'price')) <=> array_sum(array_column($a['all'], 'price')));

// --- Форматування ---
$money = fn($n) => number_format((float) $n, 0, ',', ' ') . ' грн';
$pct = fn(?float $n) => $n === null ? '—' : number_format($n, 1, ',', '') . '%';
$delta = function (float $now, ?float $before) {
    if ($before === null) {
        return '';
    }
    if ($before == 0) {
        return $now > 0 ? '<span class="text-emerald-700">нове</span>' : '';
    }
    $d = ($now - $before) / abs($before) * 100;
    if (abs($d) < 0.5) {
        return '<span class="text-stone-500">0%</span>';
    }
    $cls = $d >= 0 ? 'text-emerald-700' : 'text-red-700';
    return "<span class=\"{$cls}\">" . ($d >= 0 ? '▲ +' : '▼ ') . number_format($d, 0, ',', '') . '%</span>';
};
$query = fn(array $over) => '?' . http_build_query(array_filter($over + ['period' => $period, 'basis' => $basis,
    'from' => $period === 'custom' ? $from : null, 'to' => $period === 'custom' ? $to : null], fn($v) => $v !== null));

admin_header('Аналітика', 'admin-analytics.php');
?>
    <style>
        .viz { --profit: #257de0; --cost: #a8a29e; --unknown: #e7e5e4; }
    </style>

    <!-- Фільтри в один рядок над графіками -->
    <div class="flex flex-wrap items-center gap-2">
        <nav class="flex flex-wrap gap-1">
            <?php foreach ($PERIODS as $key => $label): ?>
                <a href="<?= h($query(['period' => $key, 'from' => null, 'to' => null])) ?>"
                   class="px-3 py-1.5 rounded-full border <?= $period === (string) $key ? 'bg-stone-900 text-white border-stone-900' : 'bg-white' ?>"><?= $label ?></a>
            <?php endforeach; ?>
        </nav>
        <form class="flex flex-wrap items-center gap-1">
            <input type="hidden" name="period" value="custom">
            <input type="hidden" name="basis" value="<?= h($basis) ?>">
            <input type="date" name="from" value="<?= h($from) ?>" class="border rounded-lg px-2 py-1 <?= $period === 'custom' ? 'border-stone-900' : '' ?>">
            <span>—</span>
            <input type="date" name="to" value="<?= h($to) ?>" class="border rounded-lg px-2 py-1 <?= $period === 'custom' ? 'border-stone-900' : '' ?>">
            <button class="px-3 py-1.5 rounded-lg border bg-white">Показати</button>
        </form>
        <select onchange="location.href=this.value" class="ml-auto border rounded-lg px-2 py-1.5 bg-white" title="Які замовлення рахувати як продажі">
            <?php foreach ($BASES as $key => $label): ?>
                <option value="<?= h($query(['basis' => $key])) ?>" <?= $basis === $key ? 'selected' : '' ?>><?= $label ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <p class="text-xs text-stone-500 -mt-2">
        <?= date('d.m.Y', strtotime($from)) ?> — <?= date('d.m.Y', strtotime($to)) ?>
        <?php if ($prev): ?>· ▲▼ — порівняння з попередніми <?= $days ?> дн.<?php endif; ?>
    </p>

    <?php if ($sum['unknown']): ?>
        <div class="bg-amber-50 border border-amber-200 text-amber-800 rounded-xl px-4 py-3">
            ⚠️ У <?= $sum['unknown'] ?> з <?= $sum['orders'] ?> замовлень невідома собівартість (<?= $money($sum['revenue'] - $sum['known_revenue']) ?> виторгу) —
            прибуток і маржа порахані без них. <a href="admin-products.php" class="underline font-semibold">Вкажіть собівартість у Товарах</a>.
        </div>
    <?php endif; ?>

    <!-- Ключові показники -->
    <div class="grid gap-2 grid-cols-2 md:grid-cols-3 lg:grid-cols-6">
        <?php foreach ([
            ['Замовлень', number_format($sum['orders'], 0, ',', ' '), $delta($sum['orders'], $prev['orders'] ?? null)],
            ['Виторг', $money($sum['revenue']), $delta($sum['revenue'], $prev['revenue'] ?? null)],
            ['Собівартість', $money($sum['cost']), ''],
            ['Прибуток', $money($sum['profit']), $delta($sum['profit'], $prev['profit'] ?? null)],
            ['Маржа', $pct($sum['margin']), ''],
            ['Середній чек', $money($sum['avg']), $delta($sum['avg'], $prev['avg'] ?? null)],
        ] as [$label, $value, $d]): ?>
            <div class="bg-white rounded-xl shadow-sm p-4">
                <div class="text-xs text-stone-500"><?= $label ?></div>
                <div class="text-xl font-bold mt-1 whitespace-nowrap <?= $label === 'Прибуток' && $sum['profit'] < 0 ? 'text-red-700' : '' ?>"><?= $value ?></div>
                <div class="text-xs mt-0.5 h-4"><?= $d ?></div>
            </div>
        <?php endforeach; ?>
    </div>

    <!-- Графік: виторг = собівартість + прибуток -->
    <section class="viz bg-white rounded-xl shadow-sm p-4 space-y-3">
        <div class="flex flex-wrap items-baseline justify-between gap-2">
            <h2 class="font-bold text-base">Виторг <?= $byMonth ? 'по місяцях' : 'по днях' ?></h2>
            <div class="flex flex-wrap gap-3 text-xs text-stone-600">
                <span class="flex items-center gap-1.5"><i class="inline-block w-3 h-3 rounded-sm" style="background:var(--profit)"></i>Прибуток</span>
                <span class="flex items-center gap-1.5"><i class="inline-block w-3 h-3 rounded-sm" style="background:var(--cost)"></i>Собівартість</span>
                <?php if ($sum['unknown']): ?>
                    <span class="flex items-center gap-1.5"><i class="inline-block w-3 h-3 rounded-sm border border-stone-300" style="background:var(--unknown)"></i>Собівартість невідома</span>
                <?php endif; ?>
            </div>
        </div>
        <?php if (!$counted): ?>
            <p class="text-center text-stone-500 py-10">За цей період продажів немає</p>
        <?php else: ?>
            <div class="flex gap-2">
                <div class="flex flex-col justify-between text-right text-xs text-stone-400 h-56 pb-5 shrink-0">
                    <span><?= $money($chartMax) ?></span><span><?= $money($chartMax / 2) ?></span><span>0</span>
                </div>
                <div class="relative flex-1 min-w-0">
                    <div class="absolute inset-x-0 top-0 h-[calc(100%-1.25rem)] flex flex-col justify-between pointer-events-none">
                        <div class="border-t border-stone-100"></div><div class="border-t border-stone-100"></div><div class="border-t border-stone-200"></div>
                    </div>
                    <div class="relative flex items-end gap-[2px] h-56">
                        <?php $i = 0; foreach ($buckets as $k => $b):
                            $profit = max(0, $b['revenue'] - $b['unknown'] - $b['cost']);
                            $costH = min($b['cost'], $b['revenue'] - $b['unknown']);
                            $tip = h(json_encode([
                                'label'   => $byMonth ? $bucketLabel($k) : date('d.m.Y', strtotime($k)),
                                'orders'  => $b['orders'],
                                'revenue' => $money($b['revenue']),
                                'cost'    => $money($b['cost']) . ($b['unknown'] ? ' + невідома' : ''),
                                'profit'  => $money($b['revenue'] - $b['unknown'] - $b['cost']),
                            ], JSON_UNESCAPED_UNICODE));
                        ?>
                            <div class="bar flex-1 min-w-0 h-full flex flex-col justify-end items-stretch cursor-default group" data-tip="<?= $tip ?>">
                                <div class="flex flex-col gap-[2px] rounded-t overflow-hidden group-hover:opacity-80" style="height:calc((100% - 1.25rem) * <?= round($b['revenue'] / $chartMax, 4) ?>)">
                                    <?php foreach ([['unknown', $b['unknown']], ['profit', $profit], ['cost', $costH]] as [$seg, $v]): if ($v <= 0) continue; ?>
                                        <div style="flex:<?= $v ?> 1 0;background:var(--<?= $seg ?>)"></div>
                                    <?php endforeach; ?>
                                </div>
                                <div class="h-5 text-[10px] text-stone-400 text-center leading-5 whitespace-nowrap overflow-visible">
                                    <?= $i++ % $labelEvery === 0 ? $bucketLabel($k) : '' ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <div id="tip" class="hidden absolute z-10 pointer-events-none bg-stone-900 text-white text-xs rounded-lg px-3 py-2 shadow-lg whitespace-nowrap"></div>
                </div>
            </div>
        <?php endif; ?>
    </section>

    <div class="grid gap-4 lg:grid-cols-[1fr_320px] items-start">
        <!-- По товарах -->
        <section class="bg-white rounded-xl shadow-sm p-4 space-y-2 overflow-x-auto">
            <h2 class="font-bold text-base">По товарах і комплектах</h2>
            <?php if (!$byProduct): ?>
                <p class="text-stone-500">Немає даних за період</p>
            <?php else: ?>
                <table class="w-full text-right whitespace-nowrap">
                    <thead class="text-xs text-stone-500">
                        <tr class="border-b"><th class="text-left py-2 font-medium">Товар / комплект</th><th class="font-medium px-2">Замовл.</th><th class="font-medium px-2">Виторг</th><th class="font-medium px-2">Собівартість</th><th class="font-medium px-2">Прибуток</th><th class="font-medium pl-2">Маржа</th></tr>
                    </thead>
                    <tbody>
                    <?php foreach ($byProduct as $name => $group):
                        $rows = [[$name, $summarizeItems($group['all']), true]];
                        foreach ($group['bundles'] as $bundle => $list) {
                            $rows[] = [$bundle, $summarizeItems($list), false];
                        }
                        foreach ($rows as [$label, $s, $isProduct]): ?>
                            <tr class="<?= $isProduct ? 'font-semibold border-t' : 'text-stone-600' ?>">
                                <td class="text-left py-1.5 <?= $isProduct ? '' : 'pl-4' ?>"><?= h($label) ?></td>
                                <td class="px-2"><?= $s['orders'] ?></td>
                                <td class="px-2"><?= $money($s['revenue']) ?></td>
                                <td class="px-2"><?= $s['unknown'] === $s['orders'] ? '<span class="text-amber-700">не вказано</span>' : $money($s['cost']) . ($s['unknown'] ? '<span class="text-amber-700">*</span>' : '') ?></td>
                                <td class="px-2 <?= $s['profit'] < 0 ? 'text-red-700' : '' ?>"><?= $s['unknown'] === $s['orders'] ? '—' : $money($s['profit']) ?></td>
                                <td class="pl-2"><?= $pct($s['margin']) ?></td>
                            </tr>
                        <?php endforeach;
                    endforeach; ?>
                    </tbody>
                </table>
                <?php if ($sum['unknown']): ?><p class="text-xs text-amber-700">* частина замовлень без собівартості — не врахована в прибутку</p><?php endif; ?>
            <?php endif; ?>
        </section>

        <!-- Статуси -->
        <section class="bg-white rounded-xl shadow-sm p-4 space-y-2">
            <h2 class="font-bold text-base">Статуси замовлень</h2>
            <p class="text-xs text-stone-500">Усі замовлення за період, включно зі скасованими</p>
            <table class="w-full text-right">
                <?php foreach ($byStatus as $st => $r): ?>
                    <tr class="border-t">
                        <td class="text-left py-1.5"><?= h($cfg['statuses'][$st] ?? $st) ?></td>
                        <td class="px-2"><?= $r['n'] ?></td>
                        <td class="text-stone-500 whitespace-nowrap"><?= $money($r['sum']) ?></td>
                    </tr>
                <?php endforeach; ?>
                <tr class="border-t font-semibold">
                    <td class="text-left py-1.5">Разом</td><td class="px-2"><?= count($periodAll) ?></td>
                    <td class="whitespace-nowrap"><?= $money(array_sum(array_column($periodAll, 'price'))) ?></td>
                </tr>
            </table>
            <div class="text-xs text-stone-600 space-y-0.5 pt-1">
                <div>Скасовано: <strong><?= $pct($cancelRate) ?></strong></div>
                <?php if ($refused): ?><div>Відмов на пошті (за статусом НП): <strong><?= $refused ?></strong></div><?php endif; ?>
                <?php if ($counted): ?>
                    <div title="Скільки замовлень (серед тих, що рахуються як продажі) мають хоча б один додатковий товар із форми">
                        Додаткові товари: <strong><?= $pct($withAddons / count($counted) * 100) ?></strong> замовлень
                        <?php if ($addonRevenue): ?>(<?= $withAddons ?> шт., +<?= $money($addonRevenue) ?>)<?php endif; ?>
                    </div>
                <?php endif; ?>
            </div>
        </section>
    </div>

    <script>
        // Підказка при наведенні на стовпчик графіка
        (() => {
            const tip = document.getElementById('tip');
            if (!tip) return;
            const box = tip.parentElement;
            document.querySelectorAll('.bar').forEach((bar) => {
                bar.addEventListener('mouseenter', () => {
                    const d = JSON.parse(bar.dataset.tip);
                    tip.innerHTML = '';
                    [[d.label + ' · замовлень: ' + d.orders, true], ['Виторг: ' + d.revenue], ['Собівартість: ' + d.cost], ['Прибуток: ' + d.profit]]
                        .forEach(([text, bold]) => { const el = document.createElement('div'); el.textContent = text; if (bold) el.className = 'font-semibold mb-0.5'; tip.appendChild(el); });
                    tip.classList.remove('hidden');
                });
                bar.addEventListener('mousemove', (e) => {
                    const r = box.getBoundingClientRect();
                    const x = Math.min(e.clientX - r.left + 12, r.width - tip.offsetWidth);
                    tip.style.left = Math.max(0, x) + 'px';
                    tip.style.top = Math.max(0, e.clientY - r.top - tip.offsetHeight - 8) + 'px';
                });
                bar.addEventListener('mouseleave', () => tip.classList.add('hidden'));
            });
        })();
    </script>
<?php
admin_footer();
