<?php

declare(strict_types=1);

namespace App\Models;

use App\Core\Database;

/**
 * Carts of buyers (customer_id) and guests (token_hash of the guest's cart cookie). Their lines are in StockCart.
 */
final class Cart
{
    /** Guest carts not touched for this many days are deleted. */
    public const GUEST_DAYS = 30;

    public function __construct(private readonly Database $db)
    {
    }

    public function idForCustomer(int $customerId): ?int
    {
        $id = $this->db->fetchValue('SELECT id FROM carts WHERE customer_id = ?', [$customerId]);

        return $id === null ? null : (int) $id;
    }

    public function idForToken(string $token): ?int
    {
        if (preg_match('/^[a-f0-9]{64}$/', $token) !== 1) {
            return null;
        }
        $id = $this->db->fetchValue(
            'SELECT id FROM carts WHERE token_hash = ? AND customer_id IS NULL AND updated_at > UTC_TIMESTAMP() - INTERVAL ' . self::GUEST_DAYS . ' DAY',
            [hash('sha256', $token)],
        );

        return $id === null ? null : (int) $id;
    }

    public function createForCustomer(int $customerId): int
    {
        $this->db->execute('INSERT IGNORE INTO carts (customer_id) VALUES (?)', [$customerId]);

        return (int) $this->idForCustomer($customerId);
    }

    /** @return array{id: int, token: string} A new guest cart and the token for its cookie. */
    public function createGuest(): array
    {
        $this->purgeGuests();
        $token = bin2hex(random_bytes(32));

        return ['id' => $this->db->insert('carts', ['token_hash' => hash('sha256', $token)]), 'token' => $token];
    }

    public function delete(int $cartId): void
    {
        $this->db->execute('DELETE FROM carts WHERE id = ?', [$cartId]);
    }

    /** Deletes guest carts nobody used for GUEST_DAYS days (their lines go with them). */
    public function purgeGuests(): int
    {
        return $this->db->execute('DELETE FROM carts WHERE customer_id IS NULL AND updated_at < UTC_TIMESTAMP() - INTERVAL ' . self::GUEST_DAYS . ' DAY');
    }
}
