<?php

declare(strict_types=1);

namespace App\Models;

use App\Core\Database;

/**
 * Buyer accounts: shops and wholesalers in Pakistan (owner decisions 2026-11-09, kept 2026-12-05), with email and
 * password. Staff accounts are separate (StaffUser).
 */
final class Customer
{
    public const STATUSES = ['active', 'blocked'];

    public const BUSINESS_TYPES = [
        'retailer' => 'Retailer or shop',
        'wholesaler' => 'Wholesaler',
    ];

    /** Profile fields the buyer can change. */
    public const PROFILE = ['company_name', 'contact_name', 'business_type', 'city', 'phone'];

    public function __construct(private readonly Database $db)
    {
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->fetch('SELECT * FROM customers WHERE id = ?', [$id]);
    }

    /** @return array<string, mixed>|null */
    public function findByEmail(string $email): ?array
    {
        return $this->db->fetch('SELECT * FROM customers WHERE email = ?', [self::normaliseEmail($email)]);
    }

    public function emailTaken(string $email, ?int $exceptId = null): bool
    {
        return $this->db->fetchValue('SELECT id FROM customers WHERE email = ? AND id <> ?', [self::normaliseEmail($email), $exceptId ?? 0]) !== null;
    }

    /** @param array<string, mixed> $profile */
    public function create(string $email, string $password, array $profile): int
    {
        return $this->db->insert('customers', [
            'email' => self::normaliseEmail($email),
            'password_hash' => password_hash($password, PASSWORD_DEFAULT),
        ] + array_intersect_key($profile, array_flip(self::PROFILE)));
    }

    /** @param array<string, mixed> $profile */
    public function updateProfile(int $id, array $profile): void
    {
        $fields = array_intersect_key($profile, array_flip(self::PROFILE));
        if ($fields !== []) {
            $this->db->update('customers', $fields, ['id' => $id]);
        }
    }

    /** A new email address must be confirmed again. */
    public function changeEmail(int $id, string $email): void
    {
        $this->db->update('customers', ['email' => self::normaliseEmail($email), 'email_verified_at' => null], ['id' => $id]);
    }

    public function updatePassword(int $id, string $password): void
    {
        $this->db->update('customers', ['password_hash' => password_hash($password, PASSWORD_DEFAULT)], ['id' => $id]);
    }

    public function markVerified(int $id): void
    {
        $this->db->execute('UPDATE customers SET email_verified_at = UTC_TIMESTAMP() WHERE id = ? AND email_verified_at IS NULL', [$id]);
    }

    public function recordLogin(int $id): void
    {
        $this->db->execute('UPDATE customers SET last_login_at = UTC_TIMESTAMP() WHERE id = ?', [$id]);
    }

    /** @param array{status?: string, staff_notes?: ?string} $fields */
    public function updateByStaff(int $id, array $fields): void
    {
        $fields = array_intersect_key($fields, ['status' => true, 'staff_notes' => true]);
        if ($fields !== []) {
            $this->db->update('customers', $fields, ['id' => $id]);
        }
    }

    /**
     * Staff's list, newest first, with each account's orders (not cancelled) and their value.
     *
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public function adminList(?string $search, int $page, int $perPage): array
    {
        $where = '';
        $params = [];
        if ($search !== null && $search !== '') {
            $like = '%' . addcslashes($search, '%_\\') . '%';
            $where = 'WHERE c.email LIKE ? OR c.company_name LIKE ? OR c.contact_name LIKE ? OR c.phone LIKE ? OR c.city LIKE ?';
            $params = [$like, $like, $like, $like, $like];
        }
        $total = (int) $this->db->fetchValue("SELECT COUNT(*) FROM customers c {$where}", $params);
        $rows = $this->db->fetchAll(
            "SELECT c.*,
                (SELECT COUNT(*) FROM orders o WHERE o.customer_id = c.id AND o.status <> 'cancelled') AS orders,
                (SELECT COALESCE(SUM(o.total_cents), 0) FROM orders o WHERE o.customer_id = c.id AND o.status <> 'cancelled') AS total_cents
             FROM customers c {$where} ORDER BY c.id DESC LIMIT " . (int) $perPage . ' OFFSET ' . (int) (($page - 1) * $perPage),
            $params,
        );

        return ['items' => array_map(static fn (array $row): array => self::presentForStaff($row) + [
            'orders' => (int) $row['orders'],
            'total_cents' => (int) $row['total_cents'],
        ], $rows), 'total' => $total];
    }

    public static function normaliseEmail(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    /**
     * What the buyer sees about their own account (never the password hash or staff notes).
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function present(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'email' => (string) $row['email'],
            'email_verified' => $row['email_verified_at'] !== null,
            'company_name' => (string) $row['company_name'],
            'contact_name' => (string) $row['contact_name'],
            'business_type' => (string) $row['business_type'],
            'business_type_label' => self::BUSINESS_TYPES[$row['business_type']] ?? (string) $row['business_type'],
            'city' => (string) $row['city'],
            'phone' => (string) $row['phone'],
            'created_at' => gmdate(DATE_ATOM, (int) strtotime($row['created_at'] . ' UTC')),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function presentForStaff(array $row): array
    {
        return self::present($row) + [
            'status' => (string) $row['status'],
            'staff_notes' => $row['staff_notes'],
            'last_login_at' => $row['last_login_at'] === null ? null : gmdate(DATE_ATOM, (int) strtotime($row['last_login_at'] . ' UTC')),
        ];
    }
}
