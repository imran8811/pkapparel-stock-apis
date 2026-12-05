<?php

declare(strict_types=1);

namespace Tests\Integration;

/**
 * Buyer accounts through App::handle: signup, login, email confirmation, password reset, profile and addresses (real
 * routes, real database; emails go to the mail log). Accounts made here use @example.test addresses.
 */
final class AccountApiTest extends BuyerApiTestCase
{
    private const EMAIL = 'ayesha-account@example.test';

    private const OTHER = 'bilal-account@example.test';

    protected function testIp(): string
    {
        return '192.0.2.80';
    }

    protected function testEmails(): array
    {
        return [self::EMAIL, self::OTHER, 'ayesha-new@example.test', 'nobody-here@example.test'];
    }

    public function testSignupLoginAndEmailConfirmation(): void
    {
        $session = $this->signup('Ayesha-Account@Example.test');
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $session['token']);
        self::assertSame(
            ['id', 'email', 'email_verified', 'company_name', 'contact_name', 'business_type', 'business_type_label', 'city', 'phone', 'created_at'],
            array_keys($session['customer']),
            'Never the password hash or staff notes',
        );
        self::assertSame(self::EMAIL, $session['customer']['email'], 'Emails are kept in lower case');
        self::assertSame('Retailer or shop', $session['customer']['business_type_label']);
        self::assertFalse($session['customer']['email_verified']);

        $valid = ['email' => self::OTHER, 'password' => self::PASSWORD, 'company_name' => 'Bilal Traders', 'contact_name' => 'Bilal Ahmed',
            'business_type' => 'wholesaler', 'city' => 'Faisalabad', 'phone' => '0321-7654321', 'accept_terms' => true];
        self::assertSame(422, $this->send('POST', '/v1/account/signup', ['email' => self::EMAIL] + $valid)->status(), 'One account per email');
        self::assertSame(422, $this->send('POST', '/v1/account/signup', ['password' => self::OTHER] + $valid)->status(), 'Not the email as password');
        self::assertSame(422, $this->send('POST', '/v1/account/signup', ['password' => 'short'] + $valid)->status());
        self::assertSame(422, $this->send('POST', '/v1/account/signup', ['business_type' => 'brand'] + $valid)->status(), 'Retailers and wholesalers only');
        self::assertSame(422, $this->send('POST', '/v1/account/signup', ['accept_terms' => false] + $valid)->status(), 'The terms must be accepted');
        self::assertSame(422, $this->send('POST', '/v1/account/signup', ['fax_number' => '123'] + $valid)->status(), 'The hidden trap field');
        $missing = $this->send('POST', '/v1/account/signup', ['email' => self::OTHER, 'password' => self::PASSWORD, 'accept_terms' => true]);
        self::assertSame(['company_name', 'contact_name', 'business_type', 'city', 'phone'], array_keys($missing->decoded()['error']['fields']));

        // The confirmation email carries a single-use link.
        $token = $this->lastMailedToken(self::EMAIL, '/verify-email');
        self::assertSame(200, $this->send('POST', '/v1/account/verify-email', ['token' => $token])->status());
        self::assertSame(200, $this->send('POST', '/v1/account/verify-email', ['token' => $token])->status(), 'Opening the link twice still counts');
        self::assertSame(400, $this->send('POST', '/v1/account/verify-email', ['token' => str_repeat('a', 64)])->status());

        self::assertSame(401, $this->send('POST', '/v1/account/login', ['email' => self::EMAIL, 'password' => 'not my password'])->status());
        $login = $this->send('POST', '/v1/account/login', ['email' => self::EMAIL, 'password' => self::PASSWORD]);
        self::assertSame(200, $login->status(), $login->body());
        $me = $this->send('GET', '/v1/account', null, $login->decoded()['data']['token'])->decoded()['data'];
        self::assertTrue($me['email_verified']);
        self::assertSame('Anarkali Denim House', $me['company_name']);

        $this->db->execute("UPDATE customers SET status = 'blocked' WHERE email = ?", [self::EMAIL]);
        self::assertSame(403, $this->send('POST', '/v1/account/login', ['email' => self::EMAIL, 'password' => self::PASSWORD])->status());
        self::assertSame(401, $this->send('GET', '/v1/account', null, $login->decoded()['data']['token'])->status(), 'A blocked account is logged out at once');
    }

    public function testPasswordResetAndChange(): void
    {
        $first = $this->signup(self::EMAIL)['token'];
        $second = $this->send('POST', '/v1/account/login', ['email' => self::EMAIL, 'password' => self::PASSWORD])->decoded()['data']['token'];

        self::assertSame(204, $this->send('POST', '/v1/account/forgot-password', ['email' => 'nobody-here@example.test'])->status(), 'The same answer for unknown addresses');
        self::assertSame(204, $this->send('POST', '/v1/account/forgot-password', ['email' => self::EMAIL])->status());
        $token = $this->lastMailedToken(self::EMAIL, '/reset-password');

        $reset = $this->send('POST', '/v1/account/reset-password', ['token' => $token, 'password' => 'a brand new password']);
        self::assertSame(200, $reset->status(), $reset->body());
        self::assertTrue($reset->decoded()['data']['customer']['email_verified'], 'The link reached the mailbox, which proves the address');
        self::assertSame(401, $this->send('GET', '/v1/account', null, $first)->status(), 'A reset ends the other sessions');
        self::assertSame(400, $this->send('POST', '/v1/account/reset-password', ['token' => $token, 'password' => 'yet another password'])->status(), 'Single use');

        $current = $reset->decoded()['data']['token'];
        $wrong = $this->send('PUT', '/v1/account/password', ['current_password' => self::PASSWORD, 'password' => 'one more password'], $current);
        self::assertSame(422, $wrong->status());
        self::assertSame(204, $this->send('PUT', '/v1/account/password', ['current_password' => 'a brand new password', 'password' => 'one more password'], $current)->status());
        self::assertSame(200, $this->send('GET', '/v1/account', null, $current)->status(), 'The current session stays');
        self::assertSame(401, $this->send('GET', '/v1/account', null, $second)->status());
    }

    public function testProfileAndAddresses(): void
    {
        $token = $this->signup(self::EMAIL)['token'];
        $other = $this->signup(self::OTHER)['token'];

        $profile = ['company_name' => 'Anarkali Denim', 'contact_name' => 'Ayesha K.', 'business_type' => 'wholesaler', 'city' => 'Multan', 'phone' => '0300-1112223', 'email' => self::EMAIL];
        $updated = $this->send('PUT', '/v1/account', $profile, $token);
        self::assertSame(200, $updated->status(), $updated->body());
        self::assertSame(['Anarkali Denim', 'wholesaler', 'Multan'], [$updated->decoded()['data']['company_name'], $updated->decoded()['data']['business_type'], $updated->decoded()['data']['city']]);
        $noPassword = $this->send('PUT', '/v1/account', ['email' => 'ayesha-new@example.test'] + $profile, $token);
        self::assertSame(422, $noPassword->status(), 'A new email address needs the current password');
        $taken = $this->send('PUT', '/v1/account', ['email' => self::OTHER, 'current_password' => self::PASSWORD] + $profile, $token);
        self::assertSame(422, $taken->status());
        $moved = $this->send('PUT', '/v1/account', ['email' => 'ayesha-new@example.test', 'current_password' => self::PASSWORD] + $profile, $token);
        self::assertSame(200, $moved->status(), $moved->body());
        self::assertFalse($moved->decoded()['data']['email_verified'], 'A new address must be confirmed again');

        $address = ['company' => 'Anarkali Denim', 'contact_name' => 'Ayesha Khan', 'phone' => '0300-1234567', 'line1' => 'Shop 12, Azam Cloth Market', 'line2' => 'Shah Alam', 'city' => 'Lahore', 'postal_code' => '54000'];
        $first = $this->send('POST', '/v1/account/addresses', $address, $token);
        self::assertSame(201, $first->status(), $first->body());
        self::assertTrue($first->decoded()['data']['is_default'], 'The first address is the default');
        $second = $this->send('POST', '/v1/account/addresses', ['city' => 'Karachi', 'is_default' => true] + $address, $token)->decoded()['data'];
        $list = $this->send('GET', '/v1/account/addresses', null, $token)->decoded()['data'];
        self::assertSame([$second['id'], $first->decoded()['data']['id']], array_column($list, 'id'), 'The default first');

        $badPostcode = $this->send('POST', '/v1/account/addresses', ['postal_code' => '5400'] + $address, $token);
        self::assertSame('Use the 5-digit postal code, or leave it empty.', $badPostcode->decoded()['error']['fields']['postal_code']);
        self::assertSame(404, $this->send('PUT', "/v1/account/addresses/{$second['id']}", $address, $other)->status(), 'Nobody reaches another buyer\'s address');
        self::assertSame(404, $this->send('DELETE', "/v1/account/addresses/{$second['id']}", null, $other)->status());

        self::assertSame(204, $this->send('DELETE', "/v1/account/addresses/{$second['id']}", null, $token)->status());
        $left = $this->send('GET', '/v1/account/addresses', null, $token)->decoded()['data'];
        self::assertTrue($left[0]['is_default'], 'Deleting the default makes another one the default');
    }
}
