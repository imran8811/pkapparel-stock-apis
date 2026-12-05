<?php

declare(strict_types=1);

namespace App\Models;

use App\Core\Database;

/**
 * Stock orders, with frozen copies of the lines, prices, buyer and address (App\Services\StockOrders places them).
 * Status changes always go through changeStatus(), which also writes the history (order_events).
 *
 * delivery "cargo": we book the cargo to the buyer's city and the buyer pays it on arrival; "pickup": the buyer collects
 * the order, which has no address.
 */
final class Order
{
    public const STATUSES = [
        'awaiting_payment' => 'Awaiting payment',
        'payment_review' => 'Payment being checked',
        'confirmed' => 'Paid, being packed',
        'shipped' => 'Sent by cargo',
        'delivered' => 'Delivered',
        'cancelled' => 'Cancelled',
    ];

    public const DELIVERIES = [
        'cargo' => 'Cargo to your city',
        'pickup' => 'Collect from us',
    ];

    /** Statuses in which an order is still open. */
    public const OPEN_STATUSES = ['awaiting_payment', 'payment_review', 'confirmed', 'shipped'];

    /** Statuses in which an order waits for its payment (it can be cancelled by the buyer, reminded and auto-cancelled). */
    public const UNPAID_STATUSES = ['awaiting_payment', 'payment_review'];

    private const JSON_COLUMNS = ['customer', 'address', 'shipment'];

    public function __construct(private readonly Database $db)
    {
    }

    public function orderNoExists(string $orderNo): bool
    {
        return $this->db->fetchValue('SELECT id FROM orders WHERE order_no = ?', [$orderNo]) !== null;
    }

    /**
     * @param array<string, mixed> $order
     * @param list<array<string, mixed>> $lines
     */
    public function create(array $order, array $lines): int
    {
        return $this->db->transaction(function () use ($order, $lines): int {
            $id = $this->db->insert('orders', self::encode($order));
            foreach ($lines as $index => $line) {
                $line['set_sizes'] = json_encode(array_values($line['set_sizes']), JSON_THROW_ON_ERROR);
                $line['size_qty'] = json_encode((object) $line['size_qty'], JSON_THROW_ON_ERROR);
                $this->db->insert('order_lines', ['order_id' => $id, 'sort_order' => $index * 10] + $line);
            }

            return $id;
        });
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        $row = $this->db->fetch('SELECT * FROM orders WHERE id = ?', [$id]);

        return $row === null ? null : self::decode($row);
    }

    /** @return array<string, mixed>|null Only when the order belongs to this buyer. */
    public function findForCustomer(int $customerId, string $orderNo): ?array
    {
        $row = $this->db->fetch('SELECT * FROM orders WHERE order_no = ? AND customer_id = ?', [$orderNo, $customerId]);

        return $row === null ? null : self::decode($row);
    }

    /**
     * A buyer's orders, newest first, with a summary of their lines.
     *
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public function forCustomer(int $customerId, int $page, int $perPage): array
    {
        $total = (int) $this->db->fetchValue('SELECT COUNT(*) FROM orders WHERE customer_id = ?', [$customerId]);
        $rows = $this->db->fetchAll(
            'SELECT * FROM orders WHERE customer_id = ? ORDER BY placed_at DESC, id DESC LIMIT ' . (int) $perPage . ' OFFSET ' . (int) (($page - 1) * $perPage),
            [$customerId],
        );

        return ['items' => $this->withLineSummaries(array_map([self::class, 'decode'], $rows)), 'total' => $total];
    }

    /**
     * Orders for the admin, newest first. status "open": every open status. q: order no., shop, buyer or email.
     *
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public function adminList(?string $status, ?string $search, ?int $customerId, int $page, int $perPage): array
    {
        $where = ['1 = 1'];
        $params = [];
        if ($status === 'open') {
            $where[] = "o.status IN ('" . implode("','", self::OPEN_STATUSES) . "')";
        } elseif ($status !== null) {
            $where[] = 'o.status = ?';
            $params[] = $status;
        }
        if ($customerId !== null) {
            $where[] = 'o.customer_id = ?';
            $params[] = $customerId;
        }
        if ($search !== null && $search !== '') {
            $like = '%' . addcslashes($search, '%_\\') . '%';
            $where[] = '(o.order_no LIKE ? OR c.company_name LIKE ? OR c.contact_name LIKE ? OR c.email LIKE ? OR c.phone LIKE ?)';
            array_push($params, $like, $like, $like, $like, $like);
        }
        $condition = implode(' AND ', $where);

        $total = (int) $this->db->fetchValue("SELECT COUNT(*) FROM orders o JOIN customers c ON c.id = o.customer_id WHERE {$condition}", $params);
        $rows = $this->db->fetchAll(
            "SELECT o.* FROM orders o JOIN customers c ON c.id = o.customer_id WHERE {$condition}
             ORDER BY o.placed_at DESC, o.id DESC LIMIT " . (int) $perPage . ' OFFSET ' . (int) (($page - 1) * $perPage),
            $params,
        );

        return ['items' => $this->withLineSummaries(array_map([self::class, 'decode'], $rows)), 'total' => $total];
    }

    /** @return array<string, int> Orders per status. */
    public function countByStatus(): array
    {
        $counts = array_fill_keys(array_keys(self::STATUSES), 0);
        foreach ($this->db->fetchAll('SELECT status, COUNT(*) AS total FROM orders GROUP BY status') as $row) {
            $counts[(string) $row['status']] = (int) $row['total'];
        }

        return $counts;
    }

    /**
     * Orders waiting for their payment with no payment reported or confirmed, oldest first: the daily job reminds the
     * buyer and cancels them in the end.
     *
     * @return list<array<string, mixed>>
     */
    public function unpaid(): array
    {
        $rows = $this->db->fetchAll(
            "SELECT o.* FROM orders o
             WHERE o.status = 'awaiting_payment'
               AND NOT EXISTS (SELECT 1 FROM order_payments p WHERE p.order_id = o.id AND p.status IN ('submitted', 'confirmed'))
             ORDER BY o.placed_at, o.id",
        );

        return array_map([self::class, 'decode'], $rows);
    }

    /** @return list<array<string, mixed>> */
    public function lines(int $orderId): array
    {
        $rows = $this->db->fetchAll('SELECT * FROM order_lines WHERE order_id = ? ORDER BY sort_order, id', [$orderId]);

        return array_map(static function (array $row): array {
            $sizes = json_decode((string) $row['set_sizes'], true);
            $sizeQty = json_decode((string) $row['size_qty'], true);

            return [
                'id' => (int) $row['id'],
                'stock_color_id' => $row['stock_color_id'] === null ? null : (int) $row['stock_color_id'],
                'style_no' => $row['style_no'],
                'style_name' => (string) $row['style_name'],
                'style_slug' => (string) $row['style_slug'],
                'segment' => (string) $row['segment'],
                'product_type' => (string) $row['product_type'],
                'color_code' => (string) $row['color_code'],
                'color_name' => (string) $row['color_name'],
                'color_hex' => $row['color_hex'],
                'image_path' => $row['image_path'],
                'set_sizes' => is_array($sizes) ? $sizes : [],
                'size_qty' => is_array($sizeQty) ? $sizeQty : [],
                'sets' => (int) $row['sets'],
                'qty' => (int) $row['qty'],
                'set_price_cents' => (int) $row['set_price_cents'],
                'line_cents' => (int) $row['line_cents'],
            ];
        }, $rows);
    }

    /**
     * Changes the status when it is still $from (so two changes at the same moment cannot both happen), and records it.
     *
     * @param array<string, mixed> $extra other columns to set, e.g. confirmed_at
     */
    public function changeStatus(int $id, string $from, string $to, string $actorType, ?int $actorId, ?string $note = null, array $extra = []): bool
    {
        return $this->db->transaction(function () use ($id, $from, $to, $actorType, $actorId, $note, $extra): bool {
            $fields = ['status' => $to] + self::encode($extra);
            $set = implode(', ', array_map(static fn (string $column): string => "`{$column}` = ?", array_keys($fields)));
            $changed = $this->db->execute("UPDATE orders SET {$set} WHERE id = ? AND status = ?", [...array_values($fields), $id, $from]);
            if ($changed === 0) {
                return false;
            }
            $this->addEvent($id, 'status', $from, $to, $note, $actorType, $actorId);

            return true;
        });
    }

    public function addEvent(int $orderId, string $type, ?string $from, ?string $to, ?string $note, string $actorType, ?int $actorId, bool $public = true): void
    {
        $this->db->insert('order_events', [
            'order_id' => $orderId,
            'type' => $type,
            'from_status' => $from,
            'to_status' => $to,
            'note' => $note,
            'actor_type' => $actorType,
            'actor_id' => $actorId,
            'is_public' => $public ? 1 : 0,
        ]);
    }

    /** @return list<array<string, mixed>> The history, oldest first (the buyer sees only public events). */
    public function events(int $orderId, bool $publicOnly): array
    {
        $rows = $this->db->fetchAll(
            'SELECT e.*, s.name AS staff_name FROM order_events e
             LEFT JOIN staff_users s ON e.actor_type = \'staff\' AND s.id = e.actor_id
             WHERE e.order_id = ?' . ($publicOnly ? ' AND e.is_public = 1' : '') . ' ORDER BY e.created_at, e.id',
            [$orderId],
        );

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'type' => (string) $row['type'],
            'from_status' => $row['from_status'],
            'to_status' => $row['to_status'],
            'note' => $row['note'],
            'actor_type' => (string) $row['actor_type'],
            'staff_name' => $publicOnly ? null : $row['staff_name'],
            'is_public' => (bool) $row['is_public'],
            'created_at' => gmdate(DATE_ATOM, (int) strtotime($row['created_at'] . ' UTC')),
        ], $rows);
    }

    public function addPaid(int $id, int $cents): void
    {
        $this->db->execute('UPDATE orders SET paid_cents = paid_cents + ? WHERE id = ?', [$cents, $id]);
    }

    /** @param array<string, mixed> $fields */
    public function update(int $id, array $fields): void
    {
        $this->db->update('orders', self::encode($fields), ['id' => $id]);
    }

    public function countReminder(int $id): void
    {
        $this->db->execute('UPDATE orders SET reminders_sent = reminders_sent + 1 WHERE id = ?', [$id]);
    }

    /**
     * Adds the line summary each order list shows: the styles (up to 3 names), number of colors and the first photo.
     *
     * @param list<array<string, mixed>> $orders
     * @return list<array<string, mixed>>
     */
    private function withLineSummaries(array $orders): array
    {
        if ($orders === []) {
            return [];
        }
        $ids = array_column($orders, 'id');
        $rows = $this->db->fetchAll(
            'SELECT order_id, style_name, image_path FROM order_lines WHERE order_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY sort_order, id',
            $ids,
        );
        $byOrder = [];
        foreach ($rows as $row) {
            $byOrder[(int) $row['order_id']][] = $row;
        }

        return array_map(static function (array $order) use ($byOrder): array {
            $lines = $byOrder[$order['id']] ?? [];
            $order['styles'] = array_slice(array_values(array_unique(array_column($lines, 'style_name'))), 0, 3);
            $order['color_count'] = count($lines);
            $order['image_path'] = $lines[0]['image_path'] ?? null;

            return $order;
        }, $orders);
    }

    /**
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    private static function encode(array $fields): array
    {
        foreach (self::JSON_COLUMNS as $column) {
            if (array_key_exists($column, $fields) && $fields[$column] !== null) {
                $fields[$column] = json_encode($fields[$column], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            }
        }

        return $fields;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function decode(array $row): array
    {
        foreach (self::JSON_COLUMNS as $column) {
            $value = $row[$column] === null ? null : json_decode((string) $row[$column], true);
            $row[$column] = is_array($value) ? $value : null;
        }
        $row['customer'] ??= [];
        foreach (['id', 'customer_id', 'total_sets', 'total_pcs', 'total_cents', 'paid_cents', 'reminders_sent'] as $column) {
            $row[$column] = (int) $row[$column];
        }
        foreach (['placed_at', 'confirmed_at', 'shipped_at', 'delivered_at', 'cancelled_at', 'created_at', 'updated_at'] as $column) {
            if ($row[$column] !== null) {
                $row[$column] = gmdate(DATE_ATOM, (int) strtotime($row[$column] . ' UTC'));
            }
        }

        return $row;
    }
}
