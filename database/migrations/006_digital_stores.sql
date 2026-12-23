-- =========================================================
-- Migrasi 006 — Etalase per Toko (produk digital)
-- Jalankan SEKALI di phpMyAdmin (setelah 005). Instalasi baru: sudah termasuk di schema.sql.
-- Toko dibuat otomatis dari kolom "Nama toko" produk yang sudah ada.
-- Butuh MySQL 8+ / MariaDB 10.0.5+ (REGEXP_REPLACE).
-- =========================================================
CREATE TABLE IF NOT EXISTS digital_stores (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  slug        VARCHAR(80)  NOT NULL,
  name        VARCHAR(100) NOT NULL,
  tagline     VARCHAR(200) NULL,                    -- satu baris di bawah nama toko
  description TEXT         NULL,
  logo        VARCHAR(255) NULL,                    -- path gambar di assets/uploads/digital/stores/
  is_active   TINYINT(1)   NOT NULL DEFAULT 1,      -- 0 = toko & semua produknya disembunyikan
  sort_order  INT          NOT NULL DEFAULT 0,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_ds_slug (slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE digital_products
  ADD COLUMN store_id INT UNSIGNED NULL AFTER category_id,
  ADD KEY idx_dp_store (store_id, is_active),
  ADD CONSTRAINT fk_dp_store FOREIGN KEY (store_id) REFERENCES digital_stores(id) ON DELETE SET NULL;

-- Buat toko dari nama toko yang sudah dipakai produk, lalu hubungkan produknya
INSERT IGNORE INTO digital_stores (slug, name)
  SELECT TRIM(BOTH '-' FROM LOWER(REGEXP_REPLACE(TRIM(store_name), '[^A-Za-z0-9]+', '-'))) AS s, MIN(TRIM(store_name))
  FROM digital_products WHERE store_name IS NOT NULL AND TRIM(store_name) <> '' GROUP BY s;
UPDATE digital_products p JOIN digital_stores s
  ON s.slug = TRIM(BOTH '-' FROM LOWER(REGEXP_REPLACE(TRIM(p.store_name), '[^A-Za-z0-9]+', '-')))
  SET p.store_id = s.id, p.store_name = s.name
  WHERE p.store_id IS NULL AND p.store_name IS NOT NULL AND TRIM(p.store_name) <> '';
