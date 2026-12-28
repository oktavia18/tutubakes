-- =====================================================================
-- Tutu Bakes - Skema Database Siap Hosting (MySQL 8+ / MariaDB InnoDB)
-- Tanpa CREATE DATABASE / USE agar dapat langsung diimpor ke database
-- yang sudah dibuat di panel hosting (cPanel / DirectAdmin / Hostinger).
-- =====================================================================

SET NAMES utf8mb4;
SET time_zone = '+07:00';

-- ---------------------------------------------------------------------
-- Tabel: admins
-- Akun admin dibuat melalui scripts/create_admin.php (CLI) atau INSERT manual
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `admins` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `username` VARCHAR(50) NOT NULL,
  `name` VARCHAR(100) NOT NULL,
  `password_hash` VARCHAR(255) NOT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_admins_username` (`username`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Tabel: products
-- Katalog menu bakery Tutu Bakes
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `products` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `slug` VARCHAR(100) NOT NULL,
  `name` VARCHAR(120) NOT NULL,
  `category` VARCHAR(40) NOT NULL,
  `category_label` VARCHAR(60) NOT NULL,
  `description` TEXT NOT NULL,
  `serving_info` VARCHAR(80) NOT NULL DEFAULT '',
  `flavor_info` VARCHAR(200) NOT NULL DEFAULT '',
  `shelf_life` VARCHAR(120) NOT NULL DEFAULT '',
  `price` INT UNSIGNED NOT NULL,
  `stock` INT UNSIGNED NOT NULL DEFAULT 0,
  `badge` VARCHAR(40) DEFAULT NULL,
  `image_path` VARCHAR(255) NOT NULL,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `sort_order` INT NOT NULL DEFAULT 0,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_products_slug` (`slug`),
  KEY `idx_products_category_active` (`category`, `is_active`),
  KEY `idx_products_sort` (`sort_order`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Tabel: orders
-- Header pesanan pelanggan
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `orders` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `order_code` VARCHAR(30) NOT NULL,
  `customer_name` VARCHAR(100) NOT NULL,
  `customer_phone` VARCHAR(30) NOT NULL,
  `customer_phone_norm` VARCHAR(30) NOT NULL,
  `fulfillment_type` ENUM('pickup', 'delivery') NOT NULL DEFAULT 'pickup',
  `payment_method` ENUM('cash', 'transfer', 'ewallet', 'qris') NOT NULL DEFAULT 'transfer',
  `ewallet_provider` VARCHAR(40) DEFAULT NULL,
  `bank_provider` VARCHAR(40) DEFAULT NULL,
  `payment_status` ENUM('unpaid', 'pending_verification', 'verified', 'rejected') NOT NULL DEFAULT 'unpaid',
  `payment_proof` VARCHAR(255) DEFAULT NULL,
  `sender_name` VARCHAR(100) DEFAULT NULL,
  `payment_submitted_at` DATETIME DEFAULT NULL,
  `payment_verified_at` DATETIME DEFAULT NULL,
  `delivery_address` TEXT DEFAULT NULL,
  `delivery_lat` DECIMAL(10, 7) DEFAULT NULL,
  `delivery_lng` DECIMAL(10, 7) DEFAULT NULL,
  `live_location_active` TINYINT(1) NOT NULL DEFAULT 0,
  `location_updated_at` DATETIME DEFAULT NULL,
  `pickup_datetime` VARCHAR(100) DEFAULT NULL,
  `notes` TEXT DEFAULT NULL,
  `subtotal` INT UNSIGNED NOT NULL,
  `delivery_fee` INT UNSIGNED NOT NULL DEFAULT 0,
  `unique_code` INT UNSIGNED NOT NULL DEFAULT 0,
  `total_amount` INT UNSIGNED NOT NULL,
  `status` ENUM('pending', 'confirmed', 'baking', 'ready', 'completed', 'cancelled') NOT NULL DEFAULT 'pending',
  `wa_message` TEXT DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_orders_code` (`order_code`),
  KEY `idx_orders_code_phone` (`order_code`, `customer_phone_norm`),
  KEY `idx_orders_status` (`status`),
  KEY `idx_orders_payment_status` (`payment_status`),
  KEY `idx_orders_created_at` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Tabel: admin_notifications
-- Notifikasi otomatis real-time untuk dashboard admin
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `admin_notifications` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `order_id` INT UNSIGNED DEFAULT NULL,
  `type` ENUM('new_order', 'payment_proof_uploaded') NOT NULL,
  `title` VARCHAR(120) NOT NULL,
  `message` VARCHAR(255) NOT NULL,
  `is_read` TINYINT(1) NOT NULL DEFAULT 0,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_admin_notif_read_id` (`is_read`, `id`),
  KEY `idx_admin_notif_order` (`order_id`),
  CONSTRAINT `fk_admin_notif_order`
    FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Tabel: order_items
-- Detail item tiap pesanan (snapshot harga server saat checkout)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `order_items` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `order_id` INT UNSIGNED NOT NULL,
  `product_id` INT UNSIGNED DEFAULT NULL,
  `product_name` VARCHAR(120) NOT NULL,
  `unit_price` INT UNSIGNED NOT NULL,
  `quantity` INT UNSIGNED NOT NULL,
  `line_total` INT UNSIGNED NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_order_items_order` (`order_id`),
  KEY `idx_order_items_product` (`product_id`),
  CONSTRAINT `fk_order_items_order`
    FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_order_items_product`
    FOREIGN KEY (`product_id`) REFERENCES `products` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Seed 15 Produk Awal Tutu Bakes (idempoten: 6 Brownies, 3 Cookies, 3 Cake, 3 Dessert Box)
-- ---------------------------------------------------------------------
INSERT INTO `products`
  (`slug`, `name`, `category`, `category_label`, `description`, `serving_info`, `flavor_info`, `shelf_life`, `price`, `stock`, `badge`, `image_path`, `is_active`, `sort_order`)
VALUES
  (
    'fudgy-brownies-original',
    'Fudgy Original Brownies',
    'brownies',
    'Brownies',
    'Brownies cokelat pekat, lembut fudgy di dalam dengan lapisan atas renyah.',
    'Loyang 20×10 cm (8 potong)',
    'Dark Chocolate Original',
    '5–7 hari suhu ruang · 14 hari kulkas',
    48000,
    15,
    'Best Seller',
    'assets/images/products/fudgy-brownies-original.jpg',
    1,
    1
  ),
  (
    'double-choco-walnut-brownies',
    'Double Choco Walnut Brownies',
    'brownies',
    'Brownies',
    'Ekstra dark chocolate chunks dengan taburan kacang walnut panggang gurih.',
    'Loyang 20×10 cm (8 potong)',
    'Dark Chocolate · Walnut Panggang',
    '5–7 hari suhu ruang · 14 hari kulkas',
    56000,
    14,
    'Favorit',
    'assets/images/products/double-choco-walnut-brownies.jpg',
    1,
    2
  ),
  (
    'matcha-almond-brownies',
    'Matcha Almond Brownies',
    'brownies',
    'Brownies',
    'Perpaduan matcha lembut dengan taburan irisan almond renyah di atasnya.',
    'Loyang 20×10 cm (8 potong)',
    'Matcha Uji · Almond Panggang',
    '5–7 hari suhu ruang · 14 hari kulkas',
    55000,
    12,
    'Baru',
    'assets/images/products/matcha-almond-brownies.jpg',
    1,
    3
  ),
  (
    'fudgy-brownies-almond',
    'Fudgy Brownies Almond',
    'brownies',
    'Brownies',
    'Perpaduan klasik fudgy brownies cokelat gelap dengan taburan almond slice panggang yang gurih, harum, dan memberikan sensasi renyah di setiap gigitan.',
    'Loyang 20×10 cm (8 potong)',
    'Dark Chocolate · Almond Slice',
    '5–7 hari suhu ruang · 14 hari kulkas',
    75000,
    12,
    'Favorit',
    'assets/images/products/fudgy-brownies-almond.jpg',
    1,
    4
  ),
  (
    'brownies-lotus-biscoff',
    'Brownies Lotus Biscoff',
    'brownies',
    'Brownies',
    'Fudgy brownies khas Tutu Bakes dilapisi lelehan selai karamel Lotus Biscoff asli dan remahan biskuit renyah yang manisnya seimbang.',
    'Loyang 20×10 cm (8 potong)',
    'Dark Chocolate · Lotus Biscoff Karamel',
    '4–6 hari suhu ruang · 12 hari kulkas',
    85000,
    10,
    'Baru',
    'assets/images/products/brownies-lotus-biscoff.jpg',
    1,
    5
  ),
  (
    'brownies-bites-cup',
    'Brownies Bites Cup',
    'brownies',
    'Brownies',
    'Potongan mini fudgy brownies ukuran sekali gigit dalam cup praktis, lengkap dengan cocolan saus cokelat Belgian lembut yang lumer.',
    'Cup isi 12 pcs + saus cokelat',
    'Fudgy Dark Chocolate + Saus Belgian',
    '4–5 hari suhu ruang · 10 hari kulkas',
    28000,
    24,
    'Hemat',
    'assets/images/products/brownies-bites-cup.jpg',
    1,
    6
  ),
  (
    'choco-chunk-soft-cookies',
    'Choco Chunk Soft Cookies',
    'cookies',
    'Cookies',
    'Soft cookies tebal yang renyah di pinggir dan chewy lembut di tengah dengan lelehan dark chocolate chunk serta sentuhan tipis flaky sea salt.',
    'Box isi 4 pcs',
    'Dark Chocolate Chunk · Flaky Sea Salt',
    '5–6 hari suhu ruang (wadah tertutup)',
    55000,
    18,
    'Best Seller',
    'assets/images/products/choco-chunk-soft-cookies.jpg',
    1,
    7
  ),
  (
    'matcha-white-choco-cookies',
    'Matcha White Choco Cookies',
    'cookies',
    'Cookies',
    'Cookies aroma teh hijau matcha Uji yang earthy berpadu manis lembut potongan white chocolate chunk. Cocok dinikmati bersama kopi atau teh hangat.',
    'Box isi 4 pcs',
    'Matcha Uji · White Chocolate Chunk',
    '5–6 hari suhu ruang (wadah tertutup)',
    60000,
    14,
    NULL,
    'assets/images/products/matcha-white-choco-cookies.jpg',
    1,
    8
  ),
  (
    'red-velvet-cream-cheese-cookies',
    'Red Velvet Cream Cheese Cookies',
    'cookies',
    'Cookies',
    'Soft cookies red velvet cokelat lembut berwarna merah marun alami dengan kejutan isian cream cheese lumer gurih di bagian tengahnya.',
    'Box isi 4 pcs',
    'Red Velvet · Cream Cheese Lumer',
    '3 hari suhu ruang · 7 hari kulkas',
    62000,
    10,
    'Favorit',
    'assets/images/products/red-velvet-cream-cheese-cookies.jpg',
    1,
    9
  ),
  (
    'mini-burnt-basque-cheesecake',
    'Mini Burnt Basque Cheesecake',
    'cake',
    'Cake',
    'Cheesecake panggang ala Basque dengan permukaan caramelize eksotis dan tekstur tengah yang super lembut, lumer, serta ringan di lidah.',
    'Diameter 12 cm (3–4 porsi)',
    'Cream Cheese Panggang Karamel',
    '4–5 hari di kulkas (sajikan dingin)',
    78000,
    8,
    'Terbatas',
    'assets/images/products/mini-burnt-basque-cheesecake.jpg',
    1,
    10
  ),
  (
    'classic-choco-fudge-cake',
    'Classic Choco Fudge Cake',
    'cake',
    'Cake',
    'Bolu cokelat lembap dua lapis berbalut ganache dark chocolate pekat yang lembut dan tidak terlalu manis.',
    'Diameter 12 cm (3–4 porsi)',
    'Dark Chocolate Ganache',
    '3–4 hari suhu ruang · 7 hari kulkas',
    82000,
    10,
    'Best Seller',
    'assets/images/products/classic-choco-fudge-cake.jpg',
    1,
    11
  ),
  (
    'lemon-butter-pound-cake',
    'Lemon Butter Pound Cake',
    'cake',
    'Cake',
    'Pound cake butter lembut dengan aroma parutan kulit lemon segar dan lapisan tipis glaze manis asam menyegarkan.',
    'Loaf 18×8 cm (6–8 potong)',
    'Butter · Parutan Kulit Lemon Segar',
    '4–5 hari suhu ruang · 10 hari kulkas',
    58000,
    12,
    'Baru',
    'assets/images/products/lemon-butter-pound-cake.jpg',
    1,
    12
  ),
  (
    'tiramisu-dessert-box',
    'Tiramisu Dessert Box',
    'dessert-box',
    'Dessert Box',
    'Lapisan sponge cake lembut yang direndam espresso harum, krim mascarpone ringan tidak enek, dan taburan bubuk kakao pahit premium di atasnya.',
    'Box 350 ml',
    'Espresso · Mascarpone · Kakao',
    '3–4 hari di kulkas (wajib simpan dingin)',
    45000,
    16,
    'Favorit',
    'assets/images/products/tiramisu-dessert-box.jpg',
    1,
    13
  ),
  (
    'lotus-biscoff-dessert-box',
    'Lotus Biscoff Dessert Box',
    'dessert-box',
    'Dessert Box',
    'Lapisan sponge karamel, krim keju lembut, lelehan selai Lotus Biscoff, dan taburan remahan biskuit renyah.',
    'Box 350 ml',
    'Karamel · Krim Keju · Lotus Biscoff',
    '3–4 hari di kulkas (wajib simpan dingin)',
    48000,
    15,
    'Favorit',
    'assets/images/products/lotus-biscoff-dessert-box.jpg',
    1,
    14
  ),
  (
    'belgian-choco-mousse-box',
    'Belgian Choco Mousse Box',
    'dessert-box',
    'Dessert Box',
    'Perpaduan sponge cokelat moist, mousse dark chocolate Belgian yang ringan dan lumer, serta siraman ganache mengilap.',
    'Box 350 ml',
    'Belgian Dark Chocolate Mousse',
    '3–4 hari di kulkas (wajib simpan dingin)',
    46000,
    14,
    'Baru',
    'assets/images/products/belgian-choco-mousse-box.jpg',
    1,
    15
  )
ON DUPLICATE KEY UPDATE
  `flavor_info` = IF(`flavor_info` = '', VALUES(`flavor_info`), `flavor_info`),
  `shelf_life`  = IF(`shelf_life` = '', VALUES(`shelf_life`), `shelf_life`);
