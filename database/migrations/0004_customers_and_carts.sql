-- Buyer accounts (owner decisions 2026-12-04/05): stock's own accounts, for shops and wholesalers in Pakistan. Sign-up
-- asks for the shop (company_name), the buyer's name, business type (retailer or wholesaler), city and phone.
-- Logins are in auth_tokens (user_type "customer").

CREATE TABLE customers (
    id                INT UNSIGNED NOT NULL AUTO_INCREMENT,
    email             VARCHAR(190) NOT NULL,
    password_hash     VARCHAR(255) NOT NULL,
    email_verified_at DATETIME     NULL,
    company_name      VARCHAR(160) NOT NULL,
    contact_name      VARCHAR(120) NOT NULL,
    business_type     VARCHAR(30)  NOT NULL,
    city              VARCHAR(120) NOT NULL,
    phone             VARCHAR(30)  NOT NULL,
    status            VARCHAR(20)  NOT NULL DEFAULT 'active',
    staff_notes       TEXT         NULL,
    last_login_at     DATETIME     NULL,
    created_at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY customers_email (email),
    KEY customers_status (status, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Where cargo goes: an address in Pakistan.
CREATE TABLE customer_addresses (
    id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
    customer_id  INT UNSIGNED NOT NULL,
    company      VARCHAR(160) NOT NULL,
    contact_name VARCHAR(120) NOT NULL,
    phone        VARCHAR(30)  NOT NULL,
    line1        VARCHAR(190) NOT NULL,
    line2        VARCHAR(190) NULL,
    city         VARCHAR(120) NOT NULL,
    postal_code  VARCHAR(10)  NULL,
    is_default   TINYINT(1)   NOT NULL DEFAULT 0,
    created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY customer_addresses_customer (customer_id),
    CONSTRAINT customer_addresses_customer FOREIGN KEY (customer_id) REFERENCES customers (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Single-use emailed links: confirm the email address, reset the password. Only a SHA-256 hash is stored.
CREATE TABLE customer_tokens (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    customer_id INT UNSIGNED    NOT NULL,
    purpose     VARCHAR(20)     NOT NULL,
    token_hash  CHAR(64)        NOT NULL,
    email       VARCHAR(190)    NOT NULL,
    expires_at  DATETIME        NOT NULL,
    used_at     DATETIME        NULL,
    created_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY customer_tokens_hash (token_hash),
    KEY customer_tokens_customer (customer_id, purpose),
    CONSTRAINT customer_tokens_customer FOREIGN KEY (customer_id) REFERENCES customers (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One cart per buyer (customer_id) or guest (token_hash: the hash of the guest's cart cookie). A guest's lines move into
-- the account at login. Guest carts not used for 30 days are deleted.
CREATE TABLE carts (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    customer_id INT UNSIGNED NULL,
    token_hash  CHAR(64)     NULL,
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY carts_customer (customer_id),
    UNIQUE KEY carts_token (token_hash),
    KEY carts_updated (updated_at),
    CONSTRAINT carts_customer FOREIGN KEY (customer_id) REFERENCES customers (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Sets of a stock colour in a cart.
CREATE TABLE stock_cart_lines (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    cart_id    INT UNSIGNED NOT NULL,
    color_id   INT UNSIGNED NOT NULL,
    sets       INT UNSIGNED NOT NULL,
    created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY stock_cart_lines_color (cart_id, color_id),
    KEY stock_cart_lines_stock_color (color_id),
    CONSTRAINT stock_cart_lines_cart FOREIGN KEY (cart_id) REFERENCES carts (id) ON DELETE CASCADE,
    CONSTRAINT stock_cart_lines_color FOREIGN KEY (color_id) REFERENCES stock_colors (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
