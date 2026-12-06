-- Settings as JSON values, one row per group, edited in Admin → Settings (App\Controllers\Admin\SettingsController).
-- is_public: whether GET /v1/site may show the group to visitors. The payment accounts are private: they are only shown
-- to the buyer of an order that has something to pay.
--
-- company, contact: who sells and how buyers reach us. The contact starts as pkapparel.com's phone and WhatsApp number
-- and stock@pkapparel.com, the stock's own mailbox (owner decision 2026-12-06); staff can change them.
-- stock: min_sets_per_order (the smallest order), dispatch_days (days to send a paid order), payment_days (an unpaid
-- order is cancelled after this many days: its stock was never held), and where and when buyers collect an order.
-- stock_payment: the accounts buyers pay into (bank, JazzCash, Easypaisa).

CREATE TABLE settings (
    name       VARCHAR(100) NOT NULL,
    value      JSON         NOT NULL,
    is_public  TINYINT(1)   NOT NULL DEFAULT 1,
    updated_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO settings (name, value, is_public) VALUES
('company', '{"name":"PK Apparel","legal_name":null,"address":null,"city":"Lahore","postal_code":null}', 1),
('contact', '{"phone":"+92 3 000-911-000","whatsapp":"923000911000","email":"stock@pkapparel.com"}', 1),
('stock', '{"min_sets_per_order":1,"dispatch_days":2,"payment_days":7,"pickup_address":null,"pickup_hours":null}', 0),
('stock_payment', '{"bank_name":null,"account_title":null,"account_number":null,"iban":null,"jazzcash_name":null,"jazzcash_number":null,"easypaisa_name":null,"easypaisa_number":null,"notes":null}', 0);

-- Pages whose text staff edit (Admin → Pages): the terms (with returns) and the privacy page, as on the old stock pages.
CREATE TABLE pages (
    slug            VARCHAR(60)  NOT NULL,
    title           VARCHAR(160) NOT NULL,
    body_html       MEDIUMTEXT   NOT NULL,
    seo_title       VARCHAR(200) NULL,
    seo_description VARCHAR(320) NULL,
    is_published    TINYINT(1)   NOT NULL DEFAULT 1,
    created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO pages (slug, title, body_html, seo_description) VALUES
(
    'terms', 'Terms and returns',
    '<p>These terms apply to every order from our stock. By ordering, you agree to them.</p><h2>Sets and prices</h2><p>Stock is sold by set only. Each listing has one set, made of the sizes and pieces shown on its page. Prices are per piece, in Pakistani rupees; a set costs its pieces times that price.</p><h2>Orders and payment</h2><p>Place your order on this website, or send it to us on WhatsApp. Pay the full amount by bank transfer, JazzCash or Easypaisa and report the payment on your order page with the transaction ID.</p><p>Your sets are taken out of stock once your payment is confirmed. If a colour sells out before your payment arrives, we tell you straight away and refund what you paid for it. An order that is not paid within 7 days is cancelled.</p><h2>Delivery</h2><p>We deliver within Pakistan only. Once your order is paid, we book the cargo to your city and send your order. You pay the cargo charges to the cargo company when the goods arrive. You can also collect your order from us yourself.</p><h2>Returns</h2><p>If there is an issue with your order, such as a fault, a wrong size or a wrong colour, tell us within 7 days of receiving it and send us photos. Returned goods must be unused and still have their tags. Once we receive them and confirm the issue, we replace them or refund them.</p><h2>Questions</h2><p>Contact us by WhatsApp, phone or email about any order.</p>',
    'Terms for orders from our stock: sets and prices, payment, cargo delivery or collection, and returns within 7 days.'
),
(
    'privacy', 'Privacy',
    '<p>This page explains what we do with the details you give us when you contact us or order from our stock.</p><h2>What we keep</h2><p>Your name, shop name, city, phone number and email address, and the details of your orders and payments.</p><h2>How we use it</h2><p>Only to answer you, to prepare and send your orders, and to keep the records the law requires. We never sell your details. We share them only with the cargo company that delivers your order.</p><h2>Visits to this website</h2><p>We count visits to this website with Google Analytics, without showing adverts.</p><h2>Your choices</h2><p>You can ask us at any time to show, correct or delete your details. Contact us by WhatsApp, phone or email.</p>',
    'What we do with the details you give us when you contact us or order from our stock.'
);
