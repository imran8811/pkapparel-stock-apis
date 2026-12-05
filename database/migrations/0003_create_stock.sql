-- The stock (owner decisions 2026-11-09, kept when stock became a project of its own on 2026-12-04): ready clothes
-- sold from stock on hand, by set only. One set per listing (waist sizes with the pieces of each), priced per piece.
-- Stock is counted in sets per colour, one colour per listing. Amounts are in paisa (rupees × 100).

-- Departments (Men, Women, Boys…) and categories (Jeans, Cotton pants…), kept by staff. Their slugs are part of the
-- shop's addresses (/men, /boys), so they never change once made; names can.
CREATE TABLE stock_departments (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    slug       VARCHAR(20)  NOT NULL,
    name       VARCHAR(60)  NOT NULL,
    sort_order INT          NOT NULL DEFAULT 0,
    created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY stock_departments_slug (slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- product_type: the kind of clothes (App\Models\ProductTypes) whose details the category's listings have.
CREATE TABLE stock_categories (
    id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
    slug         VARCHAR(40)  NOT NULL,
    name         VARCHAR(60)  NOT NULL,
    product_type VARCHAR(40)  NOT NULL,
    sort_order   INT          NOT NULL DEFAULT 0,
    created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY stock_categories_slug (slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO stock_departments (slug, name, sort_order) VALUES
('men', 'Men', 10),
('women', 'Women', 20),
('boys', 'Boys', 30);

INSERT INTO stock_categories (slug, name, product_type, sort_order) VALUES
('jeans', 'Jeans', 'jeans-pant', 10),
('cotton-pants', 'Cotton pants', 'chino-pant', 20);

-- Listings. segment: the department's slug; category: the category's slug.
-- specs: {key: value}, the details of the category's product type and the label.
-- set_sizes: the set, smallest size first: [{"size": "28", "pcs": 2}, …].
-- set_price_cents is always the set's pieces times piece_price_cents (App\Models\StockStyle::encode()).
CREATE TABLE stock_styles (
    id                INT UNSIGNED NOT NULL AUTO_INCREMENT,
    slug              VARCHAR(190) NOT NULL,
    name              VARCHAR(200) NOT NULL,
    style_no          VARCHAR(40)  NULL,
    segment           VARCHAR(20)  NOT NULL,
    category          VARCHAR(40)  NOT NULL,
    specs             JSON         NOT NULL,
    description_html  MEDIUMTEXT   NOT NULL,
    set_sizes         JSON         NOT NULL,
    piece_price_cents INT UNSIGNED NOT NULL DEFAULT 0,
    set_price_cents   INT UNSIGNED NOT NULL,
    seo_title         VARCHAR(200) NULL,
    seo_description   VARCHAR(320) NULL,
    status            VARCHAR(20)  NOT NULL DEFAULT 'draft',
    is_featured       TINYINT(1)   NOT NULL DEFAULT 0,
    sort_order        INT          NOT NULL DEFAULT 0,
    created_at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY stock_styles_slug (slug),
    KEY stock_styles_listing (status, segment, sort_order),
    CONSTRAINT stock_styles_department FOREIGN KEY (segment) REFERENCES stock_departments (slug),
    CONSTRAINT stock_styles_category FOREIGN KEY (category) REFERENCES stock_categories (slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A listing's colour, with the sets on hand. Only stock movements change sets_in_stock (App\Services\StockLevels).
CREATE TABLE stock_colors (
    id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
    style_id      INT UNSIGNED NOT NULL,
    code          VARCHAR(40)  NOT NULL,
    name          VARCHAR(80)  NOT NULL,
    slug          VARCHAR(80)  NOT NULL,
    hex           CHAR(7)      NULL,
    sets_in_stock INT UNSIGNED NOT NULL DEFAULT 0,
    is_active     TINYINT(1)   NOT NULL DEFAULT 1,
    sort_order    INT          NOT NULL DEFAULT 0,
    created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY stock_colors_code (code),
    UNIQUE KEY stock_colors_slug (style_id, slug),
    CONSTRAINT stock_colors_style FOREIGN KEY (style_id) REFERENCES stock_styles (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE stock_images (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    style_id   INT UNSIGNED NOT NULL,
    color_id   INT UNSIGNED NOT NULL,
    path       VARCHAR(255) NOT NULL,
    alt        VARCHAR(200) NOT NULL,
    width      INT UNSIGNED NOT NULL,
    height     INT UNSIGNED NOT NULL,
    sort_order INT          NOT NULL DEFAULT 0,
    created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY stock_images_color (color_id, sort_order),
    CONSTRAINT stock_images_style FOREIGN KEY (style_id) REFERENCES stock_styles (id) ON DELETE CASCADE,
    CONSTRAINT stock_images_color FOREIGN KEY (color_id) REFERENCES stock_colors (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Every change to a colour's stock, with who made it and why: received, correction, damaged, returned, sold or
-- cancelled. change_sets is positive for sets added, negative for sets taken out; sets_after is the stock after it.
-- order_id (sales and cancellations) gets its foreign key with the orders table (0005).
CREATE TABLE stock_movements (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    color_id    INT UNSIGNED    NOT NULL,
    change_sets INT             NOT NULL,
    sets_after  INT UNSIGNED    NOT NULL,
    reason      VARCHAR(20)     NOT NULL,
    note        VARCHAR(500)    NULL,
    order_id    INT UNSIGNED    NULL,
    staff_id    INT UNSIGNED    NULL,
    created_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY stock_movements_color (color_id, created_at),
    KEY stock_movements_created (created_at),
    KEY stock_movements_order (order_id),
    CONSTRAINT stock_movements_color FOREIGN KEY (color_id) REFERENCES stock_colors (id) ON DELETE CASCADE,
    CONSTRAINT stock_movements_staff FOREIGN KEY (staff_id) REFERENCES staff_users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The old web addresses of shown listings that were renamed or moved to another department: the website sends a visitor
-- of an old address to the listing's current one.
CREATE TABLE stock_style_redirects (
    old_path   VARCHAR(255) NOT NULL,
    style_id   INT UNSIGNED NOT NULL,
    created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (old_path),
    KEY stock_style_redirects_style (style_id),
    CONSTRAINT stock_style_redirects_style FOREIGN KEY (style_id) REFERENCES stock_styles (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
