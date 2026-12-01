<?php
// Проксі до API Нової Пошти для підказок у формі замовлення.
//   np.php?action=cities&q=київ
//   np.php?action=warehouses&city=<DeliveryCity ref>&q=25

require __DIR__ . '/lib.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: public, max-age=3600');

function out(array $items, bool $ok = true): never
{
    echo json_encode(['ok' => $ok, 'items' => $items], JSON_UNESCAPED_UNICODE);
    exit;
}

$action = $_GET['action'] ?? '';
$q = trim(mb_substr((string) ($_GET['q'] ?? ''), 0, 60));

if ($action === 'cities') {
    if (mb_strlen($q) < 2) {
        out([]);
    }
    $data = np_call('Address', 'searchSettlements', ['CityName' => $q, 'Limit' => '15', 'Page' => '1']);
    if ($data === null) {
        out([], false);
    }
    $items = [];
    foreach ($data[0]['Addresses'] ?? [] as $a) {
        if ((int) $a['Warehouses'] > 0) { // лише населені пункти, де є відділення
            $items[] = ['label' => $a['Present'], 'ref' => $a['DeliveryCity']];
        }
    }
    out($items);
}

if ($action === 'warehouses') {
    $city = (string) ($_GET['city'] ?? '');
    if (!preg_match('/^[0-9a-f-]{36}$/i', $city)) {
        out([]);
    }
    $props = ['CityRef' => $city, 'Limit' => '30', 'Page' => '1'];
    if (ctype_digit($q)) {
        $props['WarehouseId'] = $q;     // ввели номер — шукаємо точне відділення/поштомат
    } elseif ($q !== '') {
        $props['FindByString'] = $q;    // інакше — за вулицею/описом
    }
    $data = np_call('AddressGeneral', 'getWarehouses', $props);
    if ($data === null) {
        out([], false);
    }
    out(array_map(fn($w) => ['label' => $w['Description'], 'ref' => $w['Ref']], $data));
}

http_response_code(400);
out([], false);
