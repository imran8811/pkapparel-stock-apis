-- Orders (the old stock orders' rules, owner decisions 2026-11-09): placed from the cart, in rupees, paid in full before
-- dispatch by bank transfer, JazzCash or Easypaisa. The stock is not held for an order: its sets leave the stock when
-- staff confirm the payment, and go back when a paid order is cancelled.
--
-- status: awaiting_payment → payment_review (the buyer reported a payment) → confirmed (paid) → shipped (by cargo)
-- → delivered; an order the buyer collects goes from confirmed to delivered. cancelled: by the buyer before paying, by
-- staff, or when unpaid after the stock settings' payment_days.
-- delivery: cargo (we book the cargo to the buyer's city; the buyer pays it on arrival) or pickup (the buyer collects it).
-- cargo_company: the cargo company the buyer would like. shipment: {cargo_company, bilty_no, shipped_on, note}.
-- customer and address are frozen copies; address is null for an order the buyer collects.

CREATE TABLE orders (
    id             INT UNSIGNED     NOT NULL AUTO_INCREMENT,
    order_no       VARCHAR(20)      NOT NULL,
    customer_id    INT UNSIGNED     NOT NULL,
    status         VARCHAR(30)      NOT NULL DEFAULT 'awaiting_payment',
    total_sets     INT UNSIGNED     NOT NULL,
    total_pcs      INT UNSIGNED     NOT NULL,
    total_cents    INT UNSIGNED     NOT NULL,
    paid_cents     INT UNSIGNED     NOT NULL DEFAULT 0,
    delivery       VARCHAR(20)      NOT NULL,
    cargo_company  VARCHAR(120)     NULL,
    customer       JSON             NOT NULL,
    address        JSON             NULL,
    shipment       JSON             NULL,
    notes          TEXT             NULL,
    reminders_sent TINYINT UNSIGNED NOT NULL DEFAULT 0,
    placed_at      DATETIME         NOT NULL,
    confirmed_at   DATETIME         NULL,
    shipped_at     DATETIME         NULL,
    delivered_at   DATETIME         NULL,
    cancelled_at   DATETIME         NULL,
    cancel_reason  VARCHAR(500)     NULL,
    created_at     DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at     DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY orders_order_no (order_no),
    KEY orders_customer (customer_id, placed_at),
    KEY orders_status (status, placed_at),
    CONSTRAINT orders_customer FOREIGN KEY (customer_id) REFERENCES customers (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A line: sets of one stock colour, with frozen copies of the listing, the set and the price.
-- size_qty: the pieces of each size in all the line's sets, e.g. {"28": 4, "30": 4}.
CREATE TABLE order_lines (
    id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_id        INT UNSIGNED NOT NULL,
    stock_color_id  INT UNSIGNED NULL,
    style_no        VARCHAR(40)  NULL,
    style_name      VARCHAR(200) NOT NULL,
    style_slug      VARCHAR(190) NOT NULL,
    segment         VARCHAR(20)  NOT NULL,
    product_type    VARCHAR(40)  NOT NULL,
    color_code      VARCHAR(40)  NOT NULL,
    color_name      VARCHAR(80)  NOT NULL,
    color_hex       CHAR(7)      NULL,
    image_path      VARCHAR(255) NULL,
    set_sizes       JSON         NOT NULL,
    size_qty        JSON         NOT NULL,
    sets            INT UNSIGNED NOT NULL,
    qty             INT UNSIGNED NOT NULL,
    set_price_cents INT UNSIGNED NOT NULL,
    line_cents      INT UNSIGNED NOT NULL,
    sort_order      INT          NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    KEY order_lines_order (order_id),
    KEY order_lines_stock_color (stock_color_id),
    CONSTRAINT order_lines_order FOREIGN KEY (order_id) REFERENCES orders (id) ON DELETE CASCADE,
    CONSTRAINT order_lines_stock_color FOREIGN KEY (stock_color_id) REFERENCES stock_colors (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The order's history: status changes, payments, notes. is_public 0: staff only.
CREATE TABLE order_events (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_id    INT UNSIGNED    NOT NULL,
    type        VARCHAR(30)     NOT NULL,
    from_status VARCHAR(30)     NULL,
    to_status   VARCHAR(30)     NULL,
    note        TEXT            NULL,
    actor_type  VARCHAR(20)     NOT NULL,
    actor_id    INT UNSIGNED    NULL,
    is_public   TINYINT(1)      NOT NULL DEFAULT 1,
    created_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY order_events_order (order_id, created_at),
    CONSTRAINT order_events_order FOREIGN KEY (order_id) REFERENCES orders (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Payments the buyer reports (or staff record), checked by staff. transaction_key is the transaction ID without spaces,
-- dashes or letter case, so one transfer cannot be reported twice. slip_*: the optional slip, a private file under
-- storage/private. received_*: what staff found in the account. receipt_no: the receipt emailed once confirmed.
CREATE TABLE order_payments (
    id                INT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_id          INT UNSIGNED NOT NULL,
    amount_cents      INT UNSIGNED NOT NULL,
    received_cents    INT UNSIGNED NULL,
    transaction_id    VARCHAR(64)  NOT NULL,
    transaction_key   VARCHAR(64)  NULL,
    transferred_on    DATE         NOT NULL,
    received_on       DATE         NULL,
    payer_name        VARCHAR(120) NOT NULL,
    payer_bank        VARCHAR(120) NOT NULL,
    slip_path         VARCHAR(255) NULL,
    slip_name         VARCHAR(190) NULL,
    slip_type         VARCHAR(60)  NULL,
    notes             TEXT         NULL,
    recorded_by_staff TINYINT(1)   NOT NULL DEFAULT 0,
    status            VARCHAR(20)  NOT NULL DEFAULT 'submitted',
    reviewed_by       INT UNSIGNED NULL,
    reviewed_at       DATETIME     NULL,
    rejection_reason  VARCHAR(500) NULL,
    receipt_no        VARCHAR(30)  NULL,
    receipt_sent_at   DATETIME     NULL,
    created_at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY order_payments_transaction (transaction_key),
    UNIQUE KEY order_payments_receipt (receipt_no),
    KEY order_payments_order (order_id),
    KEY order_payments_status (status, created_at),
    CONSTRAINT order_payments_order FOREIGN KEY (order_id) REFERENCES orders (id) ON DELETE CASCADE,
    CONSTRAINT order_payments_reviewer FOREIGN KEY (reviewed_by) REFERENCES staff_users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Yearly numbers for receipts: RCPT-2026-00001.
CREATE TABLE document_sequences (
    name         VARCHAR(30)       NOT NULL,
    year         SMALLINT UNSIGNED NOT NULL,
    `last_value` INT UNSIGNED      NOT NULL DEFAULT 0,
    PRIMARY KEY (name, year)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE stock_movements
    ADD CONSTRAINT stock_movements_order FOREIGN KEY (order_id) REFERENCES orders (id) ON DELETE SET NULL;
