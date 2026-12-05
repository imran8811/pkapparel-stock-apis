<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\RateLimiter;
use App\Core\Request;
use App\Core\Response;
use App\Models\Customer;
use App\Models\Settings;
use App\Models\StaffUser;
use App\Services\TokenService;

/** The admin API through App::handle: login, staff accounts, settings, the dashboard and buyers (real routes, real database). */
final class AdminApiTest extends IntegrationTestCase
{
    private const TEST_IP = '192.0.2.78'; // TEST-NET address

    private const PASSWORD = 'correct horse battery';

    private const FIRST = 'first@example.test';

    private const SECOND = 'second@example.test';

    private const ADDED = 'added@example.test';

    private const BUYER = 'buyer-admin@example.test';

    /** @var list<array<string, mixed>> the settings rows as they were before the test */
    private array $savedSettings = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->cleanUp();

        $staff = $this->app->container->get(StaffUser::class);
        $staff->create('First Tester', self::FIRST, self::PASSWORD);
        $staff->create('Second Tester', self::SECOND, self::PASSWORD);

        $this->savedSettings = $this->db->fetchAll("SELECT name, value, is_public FROM settings WHERE name IN ('company', 'contact', 'stock', 'stock_payment')");
    }

    protected function tearDown(): void
    {
        foreach ($this->savedSettings as $row) {
            $this->db->execute('UPDATE settings SET value = ?, is_public = ? WHERE name = ?', [$row['value'], $row['is_public'], $row['name']]);
        }
        $this->cleanUp();
    }

    public function testLoginMeAndLogout(): void
    {
        $wrong = $this->send('POST', '/v1/admin/auth/login', ['email' => self::FIRST, 'password' => 'nope']);
        self::assertSame(401, $wrong->status());
        self::assertSame('invalid_credentials', $wrong->decoded()['error']['code']);

        $token = $this->login(self::FIRST);
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $token);
        $stored = $this->db->fetchValue('SELECT token_hash FROM auth_tokens WHERE token_hash = ?', [hash('sha256', $token)]);
        self::assertNotNull($stored, 'Only the hash of the token is stored');

        $me = $this->send('GET', '/v1/admin/auth/me', null, $token)->decoded()['data'];
        self::assertSame(['id', 'name', 'email'], array_keys($me));
        self::assertSame(self::FIRST, $me['email']);

        self::assertSame(204, $this->send('POST', '/v1/admin/auth/logout', null, $token)->status());
        $after = $this->send('GET', '/v1/admin/auth/me', null, $token);
        self::assertSame(401, $after->status());
        self::assertSame('session_expired', $after->decoded()['error']['code']);
    }

    public function testAdminRoutesNeedAValidToken(): void
    {
        self::assertSame(401, $this->send('GET', '/v1/admin/staff')->status());
        self::assertSame(401, $this->send('GET', '/v1/admin/staff', null, str_repeat('a', 64))->status());

        $noClientKey = $this->app->handle(new Request('POST', '/v1/admin/auth/login', [], ['content-type' => 'application/json'], '{}'));
        self::assertSame(401, $noClientKey->status());
    }

    public function testSwitchedOffAccountsAreLockedOutImmediately(): void
    {
        $first = $this->login(self::FIRST);
        $second = $this->login(self::SECOND);
        $secondId = (int) $this->db->fetchValue('SELECT id FROM staff_users WHERE email = ?', [self::SECOND]);

        $off = $this->send('PUT', "/v1/admin/staff/{$secondId}", ['name' => 'Second Tester', 'is_active' => false], $first);
        self::assertSame(200, $off->status(), $off->body());
        self::assertFalse($off->decoded()['data']['is_active']);

        self::assertSame(401, $this->send('GET', '/v1/admin/auth/me', null, $second)->status());
        self::assertSame(401, $this->send('POST', '/v1/admin/auth/login', ['email' => self::SECOND, 'password' => self::PASSWORD])->status());
    }

    public function testNobodyCanSwitchOffTheirOwnAccount(): void
    {
        $token = $this->login(self::FIRST);
        $id = (int) $this->db->fetchValue('SELECT id FROM staff_users WHERE email = ?', [self::FIRST]);

        $response = $this->send('PUT', "/v1/admin/staff/{$id}", ['name' => 'First Tester', 'is_active' => false], $token);
        self::assertSame(422, $response->status());
        self::assertArrayHasKey('is_active', $response->decoded()['error']['fields']);
        self::assertSame(1, (int) $this->db->fetchValue('SELECT is_active FROM staff_users WHERE id = ?', [$id]));

        $own = $this->send('POST', "/v1/admin/staff/{$id}/reset-password", null, $token);
        self::assertSame(409, $own->status());
    }

    public function testAddingAnAccountAndResettingItsPassword(): void
    {
        $token = $this->login(self::FIRST);

        $created = $this->send('POST', '/v1/admin/staff', ['name' => 'Added Person', 'email' => strtoupper(self::ADDED)], $token);
        self::assertSame(201, $created->status(), $created->body());
        $data = $created->decoded()['data'];
        self::assertSame(self::ADDED, $data['staff']['email'], 'Emails are stored in lower case');
        self::assertSame(16, strlen($data['password']));
        self::assertArrayNotHasKey('password_hash', $data['staff']);

        $again = $this->send('POST', '/v1/admin/staff', ['name' => 'Someone Else', 'email' => self::ADDED], $token);
        self::assertSame(422, $again->status());

        $session = $this->login(self::ADDED, $data['password']);
        $reset = $this->send('POST', "/v1/admin/staff/{$data['staff']['id']}/reset-password", null, $token);
        self::assertSame(200, $reset->status());
        self::assertSame(401, $this->send('GET', '/v1/admin/auth/me', null, $session)->status(), 'A reset ends the account\'s sessions');
        $this->login(self::ADDED, $reset->decoded()['data']['password']);

        $list = $this->send('GET', '/v1/admin/staff', null, $token)->decoded()['data'];
        self::assertContains(self::ADDED, array_column($list, 'email'));
    }

    public function testLoginIsRateLimitedPerAccount(): void
    {
        for ($i = 0; $i < 8; $i++) {
            $this->send('POST', '/v1/admin/auth/login', ['email' => self::SECOND, 'password' => 'wrong-' . $i]);
        }

        $blocked = $this->send('POST', '/v1/admin/auth/login', ['email' => self::SECOND, 'password' => self::PASSWORD]);
        self::assertSame(429, $blocked->status());
        self::assertArrayHasKey('Retry-After', $blocked->headers());
    }

    public function testChangingThePasswordEndsOtherSessions(): void
    {
        $first = $this->login(self::SECOND);
        $second = $this->login(self::SECOND);

        $wrong = $this->send('PUT', '/v1/admin/auth/password', ['current_password' => 'nope', 'password' => 'a much longer secret'], $first);
        self::assertSame(422, $wrong->status());

        $changed = $this->send('PUT', '/v1/admin/auth/password', ['current_password' => self::PASSWORD, 'password' => 'a much longer secret'], $first);
        self::assertSame(204, $changed->status());
        self::assertSame(200, $this->send('GET', '/v1/admin/auth/me', null, $first)->status(), 'The current session stays');
        self::assertSame(401, $this->send('GET', '/v1/admin/auth/me', null, $second)->status(), 'Other sessions end');
    }

    public function testCompanyAndContactSettings(): void
    {
        $token = $this->login(self::FIRST);

        $settings = $this->send('GET', '/v1/admin/settings', null, $token)->decoded()['data'];
        self::assertSame(['company', 'contact', 'stock', 'stock_payment'], array_keys($settings));

        $company = $this->send('PUT', '/v1/admin/settings/company', [
            'name' => 'PK Apparel',
            'legal_name' => '',
            'address' => 'Ferozepur Road',
            'city' => 'Lahore',
            'postal_code' => '54000',
        ], $token);
        self::assertSame(200, $company->status(), $company->body());
        self::assertNull($company->decoded()['data']['legal_name'], 'An empty field is stored as null');

        $badContact = $this->send('PUT', '/v1/admin/settings/contact', ['phone' => 'call us', 'whatsapp' => '0300 abc', 'email' => 'nope'], $token);
        self::assertSame(422, $badContact->status());
        self::assertSame(['phone', 'whatsapp', 'email'], array_keys($badContact->decoded()['error']['fields']));

        $contact = $this->send('PUT', '/v1/admin/settings/contact', ['phone' => '0300-1234567', 'whatsapp' => '+92 300 1234567', 'email' => 'Shop@Example.TEST'], $token);
        self::assertSame(200, $contact->status(), $contact->body());
        self::assertSame(['phone' => '0300-1234567', 'whatsapp' => '923001234567', 'email' => 'shop@example.test'], $contact->decoded()['data']);
        // assertEquals: MySQL stores JSON objects with their keys re-sorted (email, phone, whatsapp).
        self::assertEquals($contact->decoded()['data'], $this->app->container->get(Settings::class)->get('contact'));

        self::assertSame(404, $this->send('PUT', '/v1/admin/settings/bank', [], $token)->status());

        $site = $this->send('GET', '/v1/site')->decoded()['data'];
        self::assertSame(['company', 'contact'], array_keys($site), 'Visitors see the company and contact only');
        self::assertSame('shop@example.test', $site['contact']['email']);
    }

    public function testStockRulesAndPaymentAccountsStayPrivate(): void
    {
        $token = $this->login(self::FIRST);

        $settings = $this->send('GET', '/v1/admin/settings', null, $token)->decoded()['data'];
        self::assertSame(1, $settings['stock']['min_sets_per_order']);
        self::assertSame(7, $settings['stock']['payment_days']);
        self::assertSame(['bank_name', 'account_title', 'account_number', 'iban', 'jazzcash_name', 'jazzcash_number', 'easypaisa_name', 'easypaisa_number', 'notes'], array_keys($settings['stock_payment']));

        $bad = $this->send('PUT', '/v1/admin/settings/stock', ['min_sets_per_order' => 0, 'dispatch_days' => 2, 'payment_days' => 99], $token);
        self::assertSame(['min_sets_per_order', 'payment_days'], array_keys($bad->decoded()['error']['fields']));
        $rules = $this->send('PUT', '/v1/admin/settings/stock', ['min_sets_per_order' => 3, 'dispatch_days' => 2, 'payment_days' => 5, 'pickup_address' => 'Shop 4, Azam Cloth Market, Lahore', 'pickup_hours' => ''], $token);
        self::assertSame(200, $rules->status(), $rules->body());
        self::assertNull($rules->decoded()['data']['pickup_hours']);

        $noTitle = $this->send('PUT', '/v1/admin/settings/stock_payment', ['bank_name' => 'Meezan Bank', 'account_number' => '0101-0123456789'], $token);
        self::assertSame(['account_title'], array_keys($noTitle->decoded()['error']['fields']), 'An account number needs its title');
        $noName = $this->send('PUT', '/v1/admin/settings/stock_payment', ['jazzcash_number' => '0300-1234567'], $token);
        self::assertSame(['jazzcash_name'], array_keys($noName->decoded()['error']['fields']));
        $payment = $this->send('PUT', '/v1/admin/settings/stock_payment', [
            'bank_name' => 'Meezan Bank', 'account_title' => 'PK Apparel', 'account_number' => '0101-0123456789',
            'iban' => 'pk36 mezn 0001 0101 2345 6789', 'jazzcash_name' => '', 'jazzcash_number' => '',
        ], $token);
        self::assertSame(200, $payment->status(), $payment->body());
        self::assertSame('PK36 MEZN 0001 0101 2345 6789', $payment->decoded()['data']['iban']);
        self::assertNull($payment->decoded()['data']['jazzcash_number']);

        self::assertSame(['company', 'contact'], array_keys($this->send('GET', '/v1/site')->decoded()['data']), 'Never the stock rules or the accounts');
        self::assertEquals([0, 0], array_column($this->db->fetchAll("SELECT is_public FROM settings WHERE name IN ('stock', 'stock_payment')"), 'is_public'));
    }

    public function testDashboard(): void
    {
        $dashboard = $this->send('GET', '/v1/admin/dashboard', null, $this->login(self::FIRST));
        self::assertSame(200, $dashboard->status(), $dashboard->body());
        $data = $dashboard->decoded()['data'];
        self::assertSame(['orders', 'customers', 'stock', 'latest_orders'], array_keys($data));
        self::assertSame(['payments_to_check', 'awaiting_payment', 'to_send', 'late', 'shipped'], array_keys($data['orders']));
        self::assertSame(['listings_shown', 'colors_sold_out', 'sets_in_stock', 'value_cents'], array_keys($data['stock']));
    }

    public function testBuyersForStaff(): void
    {
        $token = $this->login(self::FIRST);
        $customers = $this->app->container->get(Customer::class);
        $id = $customers->create(self::BUYER, 'a long password', [
            'company_name' => 'Saddar Jeans Corner', 'contact_name' => 'Imran Ali', 'business_type' => 'wholesaler', 'city' => 'Rawalpindi', 'phone' => '0333-5556667',
        ]);
        $session = $this->app->container->get(TokenService::class)->issue('customer', $id, 3600);

        $list = $this->send('GET', '/v1/admin/customers', ['q' => 'Saddar'], $token)->decoded();
        self::assertSame([self::BUYER], array_column($list['data'], 'email'));
        self::assertSame(['Wholesaler', 0, 0], [$list['data'][0]['business_type_label'], $list['data'][0]['orders'], $list['data'][0]['total_cents']]);

        $shown = $this->send('GET', "/v1/admin/customers/{$id}", null, $token);
        self::assertSame(200, $shown->status(), $shown->body());
        self::assertSame([], $shown->decoded()['data']['addresses']);
        self::assertSame(404, $this->send('GET', '/v1/admin/customers/999999', null, $token)->status());

        $blocked = $this->send('PUT', "/v1/admin/customers/{$id}", ['status' => 'blocked', 'staff_notes' => 'Asked us to close the account.'], $token);
        self::assertSame(200, $blocked->status(), $blocked->body());
        self::assertSame(['blocked', 'Asked us to close the account.'], [$blocked->decoded()['data']['status'], $blocked->decoded()['data']['staff_notes']]);
        self::assertNull($this->app->container->get(TokenService::class)->resolve('customer', $session['token']), 'Blocking logs the buyer out');
    }

    private function login(string $email, string $password = self::PASSWORD): string
    {
        $response = $this->send('POST', '/v1/admin/auth/login', ['email' => $email, 'password' => $password]);
        self::assertSame(200, $response->status(), $response->body());

        return $response->decoded()['data']['token'];
    }

    /**
     * @param array<string, mixed>|null $body JSON body; for GET requests, the query string
     */
    private function send(string $method, string $path, ?array $body = null, ?string $token = null): Response
    {
        $headers = ['x-client-key' => $this->app->config()->string('client_key'), 'x-client-ip' => self::TEST_IP];
        if ($token !== null) {
            $headers['authorization'] = 'Bearer ' . $token;
        }
        if ($method === 'GET') {
            return $this->app->handle(new Request('GET', $path, $body ?? [], $headers));
        }
        $headers['content-type'] = 'application/json';

        return $this->app->handle(new Request($method, $path, [], $headers, $body === null ? '' : (string) json_encode($body)));
    }

    private function cleanUp(): void
    {
        $emails = [self::FIRST, self::SECOND, self::ADDED];
        $marks = implode(',', array_fill(0, count($emails), '?'));
        $this->db->execute(
            "DELETE FROM auth_tokens WHERE user_type = 'staff' AND user_id IN (SELECT id FROM staff_users WHERE email IN ({$marks}))",
            $emails,
        );
        $this->db->execute("DELETE FROM staff_users WHERE email IN ({$marks})", $emails);
        $this->db->execute("DELETE FROM auth_tokens WHERE user_type = 'customer' AND user_id IN (SELECT id FROM customers WHERE email = ?)", [self::BUYER]);
        $this->db->execute('DELETE FROM customers WHERE email = ?', [self::BUYER]);

        $limiter = new RateLimiter($this->db);
        $limiter->clear('staff-login-ip:' . self::TEST_IP);
        foreach ($emails as $email) {
            $limiter->clear('staff-login:' . $email);
        }
    }
}
