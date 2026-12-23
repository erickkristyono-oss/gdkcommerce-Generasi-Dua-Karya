<?php
/**
 * Panel Admin — Toko (etalase) produk digital
 * GET                                — daftar semua toko + jumlah produk
 * POST multipart action=save         — tambah/ubah toko (+ upload logo)
 * POST JSON {action: delete, id}     — hapus (hanya bila tidak punya produk; selain itu nonaktifkan)
 */
require __DIR__ . '/../bootstrap.php';
$method = Http::allow('GET', 'POST');
$admin = Admin::require();

const STORE_IMG_TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
const STORE_LOGO_DIR  = 'assets/uploads/digital/stores';

function ds_row(int $id): array {
    $s = Db::one('SELECT * FROM digital_stores WHERE id = ?', [$id]);
    if (!$s) throw new HttpError('Toko tidak ditemukan.', 404);
    return $s;
}
function ds_slug(string $text): string {
    $s = strtolower(trim(preg_replace('/[^A-Za-z0-9]+/', '-', iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text) ?: $text), '-'));
    return substr($s ?: 'toko', 0, 70);
}

if ($method === 'POST') {
    $isMultipart = str_starts_with((string)($_SERVER['CONTENT_TYPE'] ?? ''), 'multipart/form-data');
    if ($isMultipart && empty($_POST) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        throw new HttpError('Ukuran upload melebihi batas server (post_max_size).', 413);
    }
    $action = $isMultipart ? (string)($_POST['action'] ?? '') : Http::str('action', 30);

    if ($action === 'save') {
        $in = fn(string $k, int $max = 255) => mb_substr(trim((string)($_POST[$k] ?? '')), 0, $max);
        $id = (int)($_POST['id'] ?? 0);
        $old = $id ? ds_row($id) : null;

        $name = $in('name', 100);
        if (mb_strlen($name) < 2) throw new HttpError('Nama toko minimal 2 karakter.', 422, ['field' => 'name']);
        if (Db::value('SELECT 1 FROM digital_stores WHERE name = ? AND id <> ?', [$name, $id])) {
            throw new HttpError('Nama toko sudah dipakai.', 422, ['field' => 'name']);
        }
        // Slug: pakai input; bila kosong saat edit, pertahankan slug lama agar link toko tidak rusak
        $slug = $in('slug', 80) !== '' ? ds_slug($in('slug', 80)) : ($old['slug'] ?? ds_slug($name));
        $base = $slug; $n = 2;
        while (Db::value('SELECT 1 FROM digital_stores WHERE slug = ? AND id <> ?', [$slug, $id])) $slug = $base . '-' . $n++;

        $logo = $old['logo'] ?? null;
        $toDelete = [];
        if (!empty($_POST['remove_logo']) && $logo) { $toDelete[] = GDK_ROOT . '/' . $logo; $logo = null; }
        if (!empty($_FILES['logo']) && $_FILES['logo']['error'] !== UPLOAD_ERR_NO_FILE) {
            $f = $_FILES['logo'];
            if ($f['error'] !== UPLOAD_ERR_OK) throw new HttpError('Upload logo gagal (kode ' . $f['error'] . ').', 422, ['field' => 'logo']);
            if ($f['size'] > 2 * 1024 * 1024) throw new HttpError('Logo maksimal 2 MB.', 422, ['field' => 'logo']);
            $mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
            if (!isset(STORE_IMG_TYPES[$mime]) || !@getimagesize($f['tmp_name'])) throw new HttpError('Logo harus JPG, PNG, atau WEBP.', 422, ['field' => 'logo']);
            $dir = GDK_ROOT . '/' . STORE_LOGO_DIR;
            if (!is_dir($dir)) mkdir($dir, 0755, true);
            $rel = STORE_LOGO_DIR . '/' . $slug . '-' . bin2hex(random_bytes(4)) . '.' . STORE_IMG_TYPES[$mime];
            if (!move_uploaded_file($f['tmp_name'], GDK_ROOT . '/' . $rel)) throw new HttpError('Gagal menyimpan logo.', 500);
            if ($logo) $toDelete[] = GDK_ROOT . '/' . $logo;
            $logo = $rel;
        }

        $data = [
            'slug' => $slug, 'name' => $name, 'tagline' => $in('tagline', 200) ?: null,
            'description' => mb_substr(trim((string)($_POST['description'] ?? '')), 0, 5000) ?: null,
            'logo' => $logo, 'is_active' => !empty($_POST['is_active']) ? 1 : 0, 'sort_order' => (int)($_POST['sort_order'] ?? 0),
        ];
        $cols = array_keys($data);
        Db::tx(function () use (&$id, $old, $data, $cols, $name) {
            if ($old) {
                Db::run('UPDATE digital_stores SET ' . implode(', ', array_map(fn($c) => "$c = ?", $cols)) . ' WHERE id = ?', [...array_values($data), $id]);
                Db::run('UPDATE digital_products SET store_name = ? WHERE store_id = ?', [$name, $id]); // salinan nama untuk pencarian
            } else {
                $id = Db::insert('INSERT INTO digital_stores (' . implode(', ', $cols) . ') VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')', array_values($data));
            }
        });
        foreach ($toDelete as $f) if (is_file($f)) @unlink($f);
        Admin::audit($old ? 'store.update' : 'store.create', null, ['id' => $id, 'slug' => $slug]);
        Http::ok(['message' => $old ? 'Toko disimpan.' : 'Toko ditambahkan.', 'id' => $id, 'slug' => $slug]);
    }

    if ($action === 'delete') {
        $s = ds_row((int)Http::input('id', 0));
        if (Db::value('SELECT 1 FROM digital_products WHERE store_id = ? LIMIT 1', [$s['id']])) {
            Db::run('UPDATE digital_stores SET is_active = 0 WHERE id = ?', [$s['id']]);
            Admin::audit('store.deactivate', null, ['id' => $s['id']]);
            Http::ok(['message' => 'Toko masih punya produk, jadi dinonaktifkan (tidak dihapus). Pindahkan produknya ke toko lain bila ingin menghapus.']);
        }
        Db::run('DELETE FROM digital_stores WHERE id = ?', [$s['id']]);
        if ($s['logo'] && is_file(GDK_ROOT . '/' . $s['logo'])) @unlink(GDK_ROOT . '/' . $s['logo']);
        Admin::audit('store.delete', null, ['id' => $s['id'], 'slug' => $s['slug']]);
        Http::ok(['message' => 'Toko dihapus.']);
    }
    throw new HttpError('Aksi tidak dikenal.', 400);
}

$rows = Db::all(
    "SELECT s.*, COUNT(p.id) AS products, COALESCE(SUM(p.is_active), 0) AS active_products
     FROM digital_stores s LEFT JOIN digital_products p ON p.store_id = s.id
     GROUP BY s.id ORDER BY s.sort_order, s.name");
Http::ok(['stores' => array_map(fn($s) => [
    'id' => (int)$s['id'], 'slug' => $s['slug'], 'name' => $s['name'], 'tagline' => $s['tagline'], 'description' => $s['description'],
    'logo' => $s['logo'], 'is_active' => (bool)$s['is_active'], 'sort_order' => (int)$s['sort_order'],
    'products' => (int)$s['products'], 'active_products' => (int)$s['active_products'],
], $rows)]);
