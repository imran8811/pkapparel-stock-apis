<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Services\OrderService;
use App\Services\StockSettings;

/**
 * GET /v1/admin/dashboard: what needs attention (payments to check, paid orders to send, late ones), new buyer
 * accounts, the stock at a glance, and the latest orders.
 */
final class DashboardController extends AdminController
{
    public function __construct(
        private readonly Database $db,
        private readonly Order $orders,
        private readonly OrderPayment $payments,
        private readonly StockSettings $settings,
    ) {
    }

    public function show(Request $request): Response
    {
        $counts = $this->orders->countByStatus();
        $latest = $this->orders->adminList(null, null, null, 1, 5)['items'];
        // A paid order is late once it has waited longer than the days to send it (confirmed_at is UTC).
        $late = (int) $this->db->fetchValue(
            "SELECT COUNT(*) FROM orders WHERE status = 'confirmed' AND confirmed_at < UTC_TIMESTAMP() - INTERVAL ? DAY",
            [$this->settings->dispatchDays()],
        );
        $stock = $this->db->fetch(
            "SELECT
                COUNT(DISTINCT CASE WHEN s.status = 'active' AND c.is_active = 1 THEN s.id END) AS listings_shown,
                COALESCE(SUM(CASE WHEN s.status = 'active' AND c.is_active = 1 AND c.sets_in_stock = 0 THEN 1 ELSE 0 END), 0) AS colors_sold_out,
                COALESCE(SUM(c.sets_in_stock), 0) AS sets_in_stock,
                COALESCE(SUM(c.sets_in_stock * s.set_price_cents), 0) AS value_cents
             FROM stock_colors c JOIN stock_styles s ON s.id = c.style_id",
        ) ?? [];

        return Response::data([
            'orders' => [
                'payments_to_check' => $this->payments->countByStatus('submitted'),
                'awaiting_payment' => $counts['awaiting_payment'] + $counts['payment_review'],
                'to_send' => $counts['confirmed'],
                'late' => $late,
                'shipped' => $counts['shipped'],
            ],
            'customers' => [
                'total' => (int) $this->db->fetchValue('SELECT COUNT(*) FROM customers'),
                'new_30_days' => (int) $this->db->fetchValue('SELECT COUNT(*) FROM customers WHERE created_at >= UTC_TIMESTAMP() - INTERVAL 30 DAY'),
            ],
            'stock' => [
                'listings_shown' => (int) ($stock['listings_shown'] ?? 0),
                'colors_sold_out' => (int) ($stock['colors_sold_out'] ?? 0),
                'sets_in_stock' => (int) ($stock['sets_in_stock'] ?? 0),
                'value_cents' => (int) ($stock['value_cents'] ?? 0),
            ],
            'latest_orders' => array_map(static fn (array $order): array => OrderService::summary($order, true), $latest),
        ]);
    }
}
