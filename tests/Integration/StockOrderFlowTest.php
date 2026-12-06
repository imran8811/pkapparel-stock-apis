<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\RateLimiter;
use App\Models\Order;
use App\Models\Settings;
use App\Models\StaffUser;
use App\Models\StockColor;
use App\Models\StockStyle;
use App\Services\DailyJob;
use App\Services\StockLevels;

/**
 * Stock orders: the cart (guest and buyer), checkout by cargo or collection, payment reports and slips, the sets taken
 * out of stock when the payment is confirmed (and put back when a paid order is cancelled), the receipt, dispatch,
 * collection, the buyer's own cancelling and the daily job. Fixture: a listing of 6-piece sets at Rs 6,900 (Rs 1,150 a
 * piece) with 5 sets in stock.
 */
final class StockOrderFlowTest extends BuyerApiTestCase
{
    private const BUYER = 'stock-buyer@example.test';

    private const OTHER = 'stock-other-buyer@example.test';

    private const STAFF = 'stock-orders-staff@example.test';

    private const SET_PRICE = 690000;

    private int $colorId = 0;

    /** @var list<array<string, mixed>> the settings rows as they were before the test */
    private array $savedSettings = [];

    /** @var list<array<string, mixed>> */
    private array $savedSequences = [];

    protected function testIp(): string
    {
        return '192.0.2.83';
    }

    protected function testEmails(): array
    {
        return [self::BUYER, self::OTHER];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->cleanUpFixtures();
        $container = $this->app->container;

        $styleId = $container->get(StockStyle::class)->create([
            'slug' => 'test-stock-order-jeans', 'name' => 'TEST stock jeans', 'style_no' => 'PK-77', 'segment' => 'men', 'category' => 'jeans',
            'specs' => [], 'description_html' => '', 'piece_price_cents' => 115000, 'status' => 'active',
            'set_sizes' => [['size' => '28', 'pcs' => 1], ['size' => '30', 'pcs' => 2], ['size' => '32', 'pcs' => 2], ['size' => '34', 'pcs' => 1]],
        ]);
        $this->colorId = $container->get(StockColor::class)->create($styleId, ['code' => 'TEST-SO-1', 'name' => 'Test blue', 'slug' => 'test-blue', 'is_active' => true, 'sort_order' => 10], []);
        $container->get(StockLevels::class)->change($this->colorId, 'received', 5, 'Test stock', null);

        $this->savedSettings = $this->db->fetchAll("SELECT name, value, is_public FROM settings WHERE name IN ('stock', 'stock_payment', 'contact', 'daily_job')");
        $settings = $container->get(Settings::class);
        $settings->set('stock_payment', ['account_title' => 'PK Apparel', 'bank_name' => 'Test Bank', 'account_number' => '0101', 'jazzcash_name' => 'PK Apparel', 'jazzcash_number' => '0300 0000000'], false);
        $settings->set('stock', ['min_sets_per_order' => 1, 'dispatch_days' => 2, 'payment_days' => 7, 'pickup_address' => '1 Test Road, Lahore', 'pickup_hours' => '10 to 6'], false);
        $settings->set('contact', ['phone' => '+92 3 000-911-000', 'whatsapp' => '923000911000', 'email' => 'stock-staff@example.test'], true);
        $this->savedSequences = $this->db->fetchAll('SELECT * FROM document_sequences');

        $container->get(StaffUser::class)->create('Stock Staff', self::STAFF, self::PASSWORD);
    }

    protected function tearDown(): void
    {
        $this->db->execute("DELETE FROM settings WHERE name = 'daily_job'");
        foreach ($this->savedSettings as $row) {
            $this->db->execute(
                'INSERT INTO settings (name, value, is_public) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value), is_public = VALUES(is_public)',
                [$row['name'], $row['value'], $row['is_public']],
            );
        }
        parent::tearDown();
        $this->db->execute('DELETE FROM document_sequences');
        foreach ($this->savedSequences as $row) {
            $this->db->insert('document_sequences', $row);
        }
        $this->cleanUpFixtures();
    }

    private function cleanUpFixtures(): void
    {
        $this->db->execute("DELETE FROM stock_styles WHERE slug = 'test-stock-order-jeans'");
        $this->db->execute("DELETE t FROM auth_tokens t JOIN staff_users s ON s.id = t.user_id AND t.user_type = 'staff' WHERE s.email = ?", [self::STAFF]);
        $this->db->execute('DELETE FROM staff_users WHERE email = ?', [self::STAFF]);
        $limiter = new RateLimiter($this->db);
        $limiter->clear('staff-login:' . self::STAFF);
        $limiter->clear('staff-login-ip:' . $this->testIp());
    }

    public function testGuestCartToPaidAndShippedOrder(): void
    {
        // A guest's cart: sets, never more than in stock.
        $added = $this->send('POST', '/v1/stock/cart/lines', ['color_id' => $this->colorId, 'sets' => 2]);
        self::assertSame(200, $added->status(), $added->body());
        $guestToken = $added->decoded()['meta']['cart_token'];
        self::assertSame([2, 12, 2 * self::SET_PRICE, 'PKR'], [$added->decoded()['data']['total_sets'], $added->decoded()['data']['total_pieces'], $added->decoded()['data']['total_cents'], $added->decoded()['data']['currency']]);
        $tooMany = $this->send('POST', '/v1/stock/cart/lines', ['color_id' => $this->colorId, 'sets' => 4], null, $guestToken);
        self::assertSame(422, $tooMany->status());
        self::assertSame('Only 5 sets are in stock. You already have 2 in your cart.', $tooMany->decoded()['error']['fields']['sets']);

        // Signing up moves the guest's sets into the account.
        $token = $this->signup(self::BUYER, ['cart_token' => $guestToken, 'city' => 'Multan'])['token'];
        self::assertSame(2, $this->send('GET', '/v1/stock/cart', null, $token)->decoded()['data']['total_sets'], 'The guest cart was merged');
        self::assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM carts WHERE token_hash = ?', [hash('sha256', $guestToken)]), 'The guest cart is gone');

        // Orders need a confirmed email address.
        $checkout = $this->send('GET', '/v1/account/stock-checkout', null, $token)->decoded()['data'];
        self::assertSame([true, false, ['Bank transfer', 'JazzCash'], 7], [$checkout['cart']['can_checkout'], $checkout['email_verified'], $checkout['payment_methods'], $checkout['payment_days']]);
        $unverified = $this->send('POST', '/v1/account/stock-orders', ['delivery' => 'pickup', 'accept_terms' => true], $token);
        self::assertSame([403, 'email_unverified'], [$unverified->status(), $unverified->decoded()['error']['code']]);
        $this->verify(self::BUYER);

        self::assertSame(422, $this->send('POST', '/v1/account/stock-orders', ['delivery' => 'cargo', 'accept_terms' => true], $token)->status(), 'Cargo needs an address');
        self::assertSame(422, $this->send('POST', '/v1/account/stock-orders', ['delivery' => 'pickup', 'accept_terms' => false], $token)->status(), 'The terms must be accepted');
        $address = $this->send('POST', '/v1/account/addresses', ['company' => 'Anarkali Denim House', 'contact_name' => 'Ayesha Khan', 'phone' => '0300-1234567', 'line1' => 'Shop 4, Hussain Agahi Market', 'city' => 'Multan'], $token);
        self::assertSame(201, $address->status(), $address->body());
        $stale = $this->send('POST', '/v1/account/stock-orders', ['delivery' => 'cargo', 'address_id' => $address->decoded()['data']['id'], 'accept_terms' => true, 'expected_total_cents' => self::SET_PRICE], $token);
        self::assertSame([409, 'totals_changed'], [$stale->status(), $stale->decoded()['error']['code']], 'The total the buyer saw must still be right');

        $placed = $this->send('POST', '/v1/account/stock-orders', [
            'delivery' => 'cargo', 'address_id' => $address->decoded()['data']['id'], 'cargo_company' => 'Daewoo Cargo', 'notes' => 'Please pack in two cartons.',
            'accept_terms' => true, 'expected_total_cents' => 2 * self::SET_PRICE,
        ], $token);
        self::assertSame(201, $placed->status(), $placed->body());
        $order = $placed->decoded()['data'];
        self::assertMatchesRegularExpression('/^PK-\d{6}-\d{3,4}$/', $order['order_no']);
        self::assertSame(['PKR', 'awaiting_payment', 'Awaiting payment', 'cargo', 'Cargo to your city', 'Daewoo Cargo'], [$order['currency'], $order['status'], $order['status_label'], $order['delivery'], $order['delivery_label'], $order['cargo_company']]);
        self::assertSame(['total_cents' => 2 * self::SET_PRICE, 'paid_cents' => 0, 'due_cents' => 2 * self::SET_PRICE], $order['amounts']);
        self::assertSame(['0101', '0300 0000000'], [$order['payment_details']['account_number'], $order['payment_details']['jazzcash_number']], 'Where to pay');
        self::assertSame([2, 12, ['28' => 2, '30' => 4, '32' => 4, '34' => 2], 'PK-77'], [$order['lines'][0]['sets'], $order['lines'][0]['qty'], $order['lines'][0]['size_qty'], $order['lines'][0]['style_no']]);
        self::assertSame(['Anarkali Denim House', 'Multan'], [$order['customer']['company_name'], $order['address']['city']]);
        self::assertTrue($order['can_cancel']);
        $placedOn = (new \DateTimeImmutable($order['placed_at']))->setTimezone(new \DateTimeZone('Asia/Karachi'));
        self::assertSame([$placedOn->modify('+6 days')->format('Y-m-d'), null], [$order['pay_by'], $order['dispatch_by']], 'Paid within 7 days, the order day included: cancelled on the 8th');
        self::assertSame(0, $this->send('GET', '/v1/stock/cart', null, $token)->decoded()['data']['line_count'], 'The cart is empty');
        self::assertSame(5, $this->sets(), 'Placing an order does not take stock');
        $this->assertSubjectStartsWith("[{$order['order_no']}] New order from Anarkali Denim House", 'stock-staff@example.test');

        // Another buyer never sees it.
        $other = $this->signup(self::OTHER)['token'];
        self::assertSame(404, $this->send('GET', "/v1/account/orders/{$order['order_no']}", null, $other)->status());
        self::assertSame([], $this->send('GET', '/v1/account/orders', null, $other)->decoded()['data']);
        self::assertSame([$order['order_no']], array_column($this->send('GET', '/v1/account/orders', null, $token)->decoded()['data'], 'order_no'));

        // The payment, reported with a slip: the order waits for staff, and the buyer can no longer cancel it.
        $paymentId = $this->reportPayment($token, $order['order_no'], 2 * self::SET_PRICE, 'TX-SLIP-1', true);
        $reported = $this->send('GET', "/v1/account/orders/{$order['order_no']}", null, $token)->decoded()['data'];
        self::assertSame(['payment_review', false, 'submitted'], [$reported['status'], $reported['can_cancel'], $reported['payments'][0]['status']]);
        self::assertSame(422, $this->sendForm("/v1/account/orders/{$order['order_no']}/payments", $this->paymentFields(self::SET_PRICE, 'TX-SLIP-1'), [], $token)->status(), 'A transaction ID is used once');
        $staff = $this->staff();
        $slip = $this->send('GET', "/v1/admin/payments/{$paymentId}/slip", null, $staff);
        self::assertSame([200, 'image/jpeg'], [$slip->status(), $slip->headers()['Content-Type'] ?? null]);
        $queue = $this->send('GET', '/v1/admin/payments', null, $staff)->decoded();
        self::assertSame([$order['order_no'], 'Anarkali Denim House', true], [$queue['data'][0]['order']['order_no'], $queue['data'][0]['order']['company_name'], $queue['data'][0]['has_slip']]);
        self::assertSame(1, $this->send('GET', '/v1/admin/dashboard', null, $staff)->decoded()['data']['orders']['payments_to_check']);

        // Confirmed: the sets leave the stock, and the buyer gets a receipt.
        $confirmed = $this->send('POST', "/v1/admin/payments/{$paymentId}/confirm", ['received_cents' => 2 * self::SET_PRICE, 'received_on' => gmdate('Y-m-d')], $staff);
        self::assertSame(200, $confirmed->status(), $confirmed->body());
        self::assertSame(['confirmed', 'Paid, being packed', 0], [$confirmed->decoded()['data']['status'], $confirmed->decoded()['data']['status_label'], $confirmed->decoded()['data']['amounts']['due_cents']]);
        self::assertSame(3, $this->sets());
        self::assertSame(['sold', -2], array_values((array) $this->db->fetch(
            "SELECT m.reason, m.change_sets FROM stock_movements m JOIN orders o ON o.id = m.order_id WHERE o.order_no = ? AND m.reason = 'sold'",
            [$order['order_no']],
        )));
        $receiptNo = $confirmed->decoded()['data']['payments'][0]['receipt_no'];
        self::assertMatchesRegularExpression('/^RCPT-\d{4}-\d{5}$/', $receiptNo);
        $receipt = $this->send('GET', "/v1/account/orders/{$order['order_no']}/receipts/{$receiptNo}", null, $token);
        self::assertSame(200, $receipt->status());
        self::assertStringStartsWith('%PDF', $receipt->body());
        self::assertSame(404, $this->send('GET', "/v1/account/orders/{$order['order_no']}/receipts/{$receiptNo}", null, $other)->status());
        self::assertNull($this->send('GET', "/v1/account/orders/{$order['order_no']}", null, $token)->decoded()['data']['payment_details'], 'Nothing left to pay');

        // Sent by cargo, then delivered.
        $orderId = (int) $this->db->fetchValue('SELECT id FROM orders WHERE order_no = ?', [$order['order_no']]);
        self::assertSame(409, $this->send('POST', "/v1/admin/orders/{$orderId}/collected", [], $staff)->status(), 'A cargo order is not collected');
        $shipped = $this->send('POST', "/v1/admin/orders/{$orderId}/ship", ['cargo_company' => 'Daewoo Cargo', 'bilty_no' => 'BILTY-1', 'shipped_on' => gmdate('Y-m-d')], $staff);
        self::assertSame(['shipped', 'Sent by cargo', 'BILTY-1'], [$shipped->decoded()['data']['status'], $shipped->decoded()['data']['status_label'], $shipped->decoded()['data']['shipment']['bilty_no']], $shipped->body());
        self::assertSame(409, $this->send('POST', "/v1/admin/orders/{$orderId}/cancel", ['reason' => 'Too late to cancel'], $staff)->status(), 'A sent order is not cancelled');
        self::assertSame('delivered', $this->send('POST', "/v1/admin/orders/{$orderId}/deliver", [], $staff)->decoded()['data']['status']);

        // The buyer's emails link to the order on the stock website, in rupees.
        $emails = array_filter(explode('==== ', $this->mailLog()), static fn (string $entry): bool => str_contains($entry, $order['order_no']) && str_contains($entry, 'To: ' . self::BUYER . "\n"));
        self::assertGreaterThanOrEqual(5, count($emails), 'Placed, payment reported, confirmed, shipped, delivered');
        self::assertStringContainsString("http://localhost:3000/account/orders/{$order['order_no']}", implode('', $emails));
        self::assertStringContainsString('Rs 13,800', implode('', $emails));
        self::assertStringContainsString("Attachments: {$receiptNo}.pdf (application/pdf", implode('', $emails), 'The receipt is attached');
    }

    public function testConfirmingNeedsTheStockAndCancellingPutsItBack(): void
    {
        $token = $this->stockBuyer();
        $orderNo = $this->placePickup($token, 3);
        $paymentId = $this->reportPayment($token, $orderNo, 3 * self::SET_PRICE);
        $staff = $this->staff();

        // Sold elsewhere meanwhile: only 1 set left, so the payment cannot be confirmed.
        $this->app->container->get(StockLevels::class)->change($this->colorId, 'correction', 1, 'Test count', null);
        $short = $this->send('POST', "/v1/admin/payments/{$paymentId}/confirm", ['received_cents' => 3 * self::SET_PRICE, 'received_on' => gmdate('Y-m-d')], $staff);
        self::assertSame(409, $short->status());
        self::assertStringContainsString('has 1 set in stock, but this order needs 3', $short->decoded()['error']['message']);
        self::assertSame('submitted', $this->db->fetchValue('SELECT status FROM order_payments WHERE id = ?', [$paymentId]), 'Nothing was confirmed');
        self::assertSame(1, $this->sets());

        // New stock arrives: confirmed, then cancelled by staff: the sets go back.
        $this->app->container->get(StockLevels::class)->change($this->colorId, 'received', 4, 'Test delivery', null);
        self::assertSame(200, $this->send('POST', "/v1/admin/payments/{$paymentId}/confirm", ['received_cents' => 3 * self::SET_PRICE, 'received_on' => gmdate('Y-m-d')], $staff)->status());
        self::assertSame(2, $this->sets());
        $orderId = (int) $this->db->fetchValue('SELECT id FROM orders WHERE order_no = ?', [$orderNo]);
        $cancelled = $this->send('POST', "/v1/admin/orders/{$orderId}/cancel", ['reason' => 'Test: buyer changed their mind', 'notify' => false], $staff);
        self::assertSame('cancelled', $cancelled->decoded()['data']['status'], $cancelled->body());
        self::assertSame(5, $this->sets());
    }

    public function testPartPaymentsRejectionsAndTheBuyersOwnCancelling(): void
    {
        $token = $this->stockBuyer();
        $staff = $this->staff();

        // Part of the amount: the order waits for the rest.
        $orderNo = $this->placePickup($token, 2);
        $orderId = (int) $this->db->fetchValue('SELECT id FROM orders WHERE order_no = ?', [$orderNo]);
        $part = $this->reportPayment($token, $orderNo, self::SET_PRICE);
        $afterPart = $this->send('POST', "/v1/admin/payments/{$part}/confirm", ['received_cents' => self::SET_PRICE, 'received_on' => gmdate('Y-m-d')], $staff)->decoded()['data'];
        self::assertSame(['awaiting_payment', self::SET_PRICE, self::SET_PRICE], [$afterPart['status'], $afterPart['amounts']['paid_cents'], $afterPart['amounts']['due_cents']]);
        self::assertSame(5, $this->sets(), 'Not paid in full: the stock stays');

        // A report staff cannot match is rejected with the reason; the buyer can report again.
        $wrong = $this->reportPayment($token, $orderNo, self::SET_PRICE);
        $rejected = $this->send('POST', "/v1/admin/payments/{$wrong}/reject", ['reason' => 'No such transfer reached our account.'], $staff);
        self::assertSame(['awaiting_payment', ['confirmed', 'rejected']], [$rejected->decoded()['data']['status'], array_column($rejected->decoded()['data']['payments'], 'status')], $rejected->body());
        self::assertContains("We could not confirm your payment for {$orderNo} | PK Apparel Stock", $this->subjectsTo(self::BUYER));

        // Staff record the rest themselves: paid in full, confirmed.
        $recorded = $this->send('POST', "/v1/admin/orders/{$orderId}/payments", ['transaction_id' => 'CASH-1', 'amount_cents' => self::SET_PRICE, 'transferred_on' => gmdate('Y-m-d'), 'payer_name' => 'Anarkali Denim House', 'payer_bank' => 'Cash'], $staff);
        self::assertSame(['confirmed', 0], [$recorded->decoded()['data']['status'] ?? null, $recorded->decoded()['data']['amounts']['due_cents'] ?? null], $recorded->body());
        self::assertSame(3, $this->sets());

        // The buyer cancels an unpaid order themselves, but not one with a payment reported.
        $second = $this->placePickup($token, 1);
        $cancelled = $this->send('POST', "/v1/account/orders/{$second}/cancel", ['reason' => 'Ordered the wrong colour'], $token);
        self::assertSame(['cancelled', 'Ordered the wrong colour'], [$cancelled->decoded()['data']['status'], $cancelled->decoded()['data']['cancel_reason']], $cancelled->body());
        self::assertContains("[{$second}] Order cancelled by Anarkali Denim House", $this->subjectsTo('stock-staff@example.test'));
        $third = $this->placePickup($token, 1);
        $this->reportPayment($token, $third, self::SET_PRICE);
        self::assertSame(409, $this->send('POST', "/v1/account/orders/{$third}/cancel", [], $token)->status());
    }

    public function testPickupOrderIsCollectedAndUnpaidOrdersAreCancelled(): void
    {
        $token = $this->stockBuyer();
        $orderNo = $this->placePickup($token, 1);
        $staff = $this->staff();
        $orderId = (int) $this->db->fetchValue('SELECT id FROM orders WHERE order_no = ?', [$orderNo]);
        self::assertSame(409, $this->send('POST', "/v1/admin/orders/{$orderId}/collected", [], $staff)->status(), 'Collected once paid');

        $paymentId = $this->reportPayment($token, $orderNo, self::SET_PRICE);
        $paid = $this->send('POST', "/v1/admin/payments/{$paymentId}/confirm", ['received_cents' => self::SET_PRICE, 'received_on' => gmdate('Y-m-d')], $staff)->decoded()['data'];
        self::assertSame('Paid, ready to collect soon', $paid['status_label']);
        self::assertSame(['address' => '1 Test Road, Lahore', 'hours' => '10 to 6'], $paid['pickup']);
        self::assertSame(409, $this->send('POST', "/v1/admin/orders/{$orderId}/ship", ['cargo_company' => 'Daewoo Cargo', 'shipped_on' => gmdate('Y-m-d')], $staff)->status(), 'A collected order is not shipped');
        $collected = $this->send('POST', "/v1/admin/orders/{$orderId}/collected", [], $staff)->decoded()['data'];
        self::assertSame(['delivered', 'Collected'], [$collected['status'], $collected['status_label']]);

        // An unpaid order: one reminder after 2 days, cancelled after the payment days (7).
        $unpaid = $this->placePickup($token, 1);
        $orders = $this->app->container->get(Order::class);
        $job = $this->app->container->get(DailyJob::class);
        $unpaidId = (int) $this->db->fetchValue('SELECT id FROM orders WHERE order_no = ?', [$unpaid]);
        self::assertContains($unpaidId, array_column($orders->unpaid(), 'id'));
        $placed = new \DateTimeImmutable('today', new \DateTimeZone('Asia/Karachi'));
        self::assertNull($job->handleUnpaid((array) $orders->find($unpaidId), $placed->modify('+1 day')));
        self::assertSame('reminded', $job->handleUnpaid((array) $orders->find($unpaidId), $placed->modify('+2 days')));
        self::assertNull($job->handleUnpaid((array) $orders->find($unpaidId), $placed->modify('+5 days')), 'One reminder');
        self::assertNull($job->handleUnpaid((array) $orders->find($unpaidId), $placed->modify('+6 days')), 'The last day to pay (pay_by)');
        self::assertSame('cancelled', $job->handleUnpaid((array) $orders->find($unpaidId), $placed->modify('+7 days')));
        self::assertSame(4, $this->sets(), 'The cancelled order never held stock');
        $subjects = $this->subjectsTo(self::BUYER);
        self::assertContains("Reminder: payment for order {$unpaid} | PK Apparel Stock", $subjects);
        self::assertStringContainsString('Please pay by ' . $placed->modify('+6 days')->format('j M Y') . '.', $this->mailLog(), 'The reminder names the last day to pay');
        self::assertContains("Order {$unpaid} was cancelled | PK Apparel Stock", $subjects);

        // The daily job runs once a day.
        $this->db->execute("DELETE FROM settings WHERE name = 'daily_job'");
        self::assertNotNull($job->runIfDue());
        self::assertNull($job->runIfDue());
    }

    private function sets(): int
    {
        return (int) $this->db->fetchValue('SELECT sets_in_stock FROM stock_colors WHERE id = ?', [$this->colorId]);
    }

    /** A verified buyer's token. */
    private function stockBuyer(): string
    {
        $token = $this->signup(self::BUYER)['token'];
        $this->verify(self::BUYER);

        return $token;
    }

    /** Places an order the buyer collects, for this many sets. */
    private function placePickup(string $token, int $sets): string
    {
        self::assertSame(200, $this->send('POST', '/v1/stock/cart/lines', ['color_id' => $this->colorId, 'sets' => $sets], $token)->status());
        $placed = $this->send('POST', '/v1/account/stock-orders', ['delivery' => 'pickup', 'accept_terms' => true], $token);
        self::assertSame(201, $placed->status(), $placed->body());
        self::assertSame(['pickup', null], [$placed->decoded()['data']['delivery'], $placed->decoded()['data']['address']]);

        return $placed->decoded()['data']['order_no'];
    }

    /** @return array<string, string> */
    private function paymentFields(int $cents, string $transactionId): array
    {
        return [
            'transaction_id' => $transactionId,
            'amount_cents' => (string) $cents,
            'transferred_on' => gmdate('Y-m-d'),
            'payer_name' => 'Anarkali Denim House',
            'payer_bank' => 'JazzCash',
        ];
    }

    private function reportPayment(string $token, string $orderNo, int $cents, ?string $transactionId = null, bool $withSlip = false): int
    {
        $files = [];
        if ($withSlip) {
            $file = tempnam(sys_get_temp_dir(), 'slip') . '.jpg';
            $image = imagecreatetruecolor(600, 800);
            imagefill($image, 0, 0, imagecolorallocate($image, 240, 240, 240));
            imagejpeg($image, $file);
            $files['slip'] = ['name' => 'slip.jpg', 'type' => 'image/jpeg', 'tmp_name' => $file, 'error' => UPLOAD_ERR_OK, 'size' => (int) filesize($file)];
        }
        $response = $this->sendForm("/v1/account/orders/{$orderNo}/payments", $this->paymentFields($cents, $transactionId ?? 'TX-' . bin2hex(random_bytes(4))), $files, $token);
        if (isset($file)) {
            @unlink($file);
        }
        self::assertSame(201, $response->status(), $response->body());
        self::assertArrayNotHasKey('id', $response->decoded()['data']['payment'], 'Buyers see no staff fields');

        return (int) $this->db->fetchValue('SELECT p.id FROM order_payments p JOIN orders o ON o.id = p.order_id WHERE o.order_no = ? ORDER BY p.id DESC LIMIT 1', [$orderNo]);
    }

    private function assertSubjectStartsWith(string $start, string $email): void
    {
        self::assertNotSame([], array_filter($this->subjectsTo($email), static fn (string $subject): bool => str_starts_with($subject, $start)), "No email to {$email} starts with: {$start}");
    }

    private function staff(): string
    {
        $response = $this->send('POST', '/v1/admin/auth/login', ['email' => self::STAFF, 'password' => self::PASSWORD]);
        self::assertSame(200, $response->status(), $response->body());

        return $response->decoded()['data']['token'];
    }
}
