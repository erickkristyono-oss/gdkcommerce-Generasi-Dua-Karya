<?php
/**
 * GET                      — kategori + daftar produk digital (?category=&q=&sort=price_asc|price_desc|newest|popular&featured=1&store=slug)
 *                            + daftar toko; dengan ?store=slug juga profil toko tsb.
 * GET ?slug=xxx            — detail produk
 */
require __DIR__ . '/bootstrap.php';
Http::allow('GET');
if (!empty($_GET['slug'])) Http::ok(['product' => DigitalService::detail(substr((string)$_GET['slug'], 0, 120))]);

$f = $_GET;
unset($f['store_id']); // hanya diisi dari ?store=slug yang tervalidasi
$store = null;
if (!empty($_GET['store'])) {
    $store = DigitalService::store(substr((string)$_GET['store'], 0, 80));
    $f['store_id'] = $store['id'];
}
Http::ok([
    'categories' => DigitalService::categories($store['id'] ?? null),
    'products'   => DigitalService::list($f),
    'stores'     => $store ? [] : DigitalService::stores(),
    'store'      => $store,
]);
