<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\HttpException;
use App\Core\Logger;
use App\Models\Order;
use Throwable;

/**
 * What staff do with a paid order: send it by cargo (cargo company and bilty number), mark it delivered, or mark it
 * collected; cancel an order; add notes for the team. The buyer is emailed after each change.
 */
final class OrderWorkflow
{
    public function __construct(
        private readonly Database $db,
        private readonly Order $orders,
        private readonly StockOrders $stock,
        private readonly OrderService $service,
        private readonly OrderMailer $mailer,
        private readonly Logger $logger,
    ) {
    }

    /**
     * Cancels an open order. A paid order's sets left the stock when its payment was confirmed: they go back.
     *
     * @param array<string, mixed> $order
     * @param array{id: int} $staff
     */
    public function cancel(array $order, array $staff, string $reason, bool $notify): void
    {
        $this->expect($order, ['awaiting_payment', 'payment_review', 'confirmed'], 'This order can no longer be cancelled.');
        $this->db->transaction(function () use ($order, $staff, $reason): void {
            $this->change($order, 'cancelled', $staff, $reason, ['cancelled_at' => gmdate('Y-m-d H:i:s'), 'cancel_reason' => $reason]);
            if ($order['confirmed_at'] !== null) {
                $this->stock->restock($order, $staff['id']);
            }
        });
        if ($notify) {
            $paid = $order['paid_cents'] > 0 ? ' We will contact you about the payment you made.' : '';
            $this->notify($order['id'], fn (array $view) => $this->mailer->notice($view, 'Your order was cancelled', 'We have cancelled your order.' . $paid, $reason));
        }
    }

    /**
     * A paid order went by cargo.
     *
     * @param array<string, mixed> $order
     * @param array{id: int} $staff
     * @param array{cargo_company: string, bilty_no: ?string, shipped_on: string, note: ?string} $data
     */
    public function ship(array $order, array $staff, array $data): void
    {
        if ($order['delivery'] !== 'cargo') {
            throw new HttpException(409, 'wrong_delivery', 'The buyer collects this order: mark it as collected instead.');
        }
        $this->expect($order, ['confirmed'], 'An order is sent once its payment is confirmed.');
        $shipment = [
            'cargo_company' => $data['cargo_company'],
            'bilty_no' => $data['bilty_no'] ?? null,
            'shipped_on' => $data['shipped_on'],
            'note' => $data['note'] ?? null,
        ];
        $this->change($order, 'shipped', $staff, sprintf('Sent by %s%s', $shipment['cargo_company'], $shipment['bilty_no'] ? ", bilty {$shipment['bilty_no']}" : ''), [
            'shipped_at' => gmdate('Y-m-d H:i:s'),
            'shipment' => $shipment,
        ]);
        $this->notify($order['id'], fn (array $view) => $this->mailer->shipped($view));
    }

    /**
     * @param array<string, mixed> $order
     * @param array{id: int} $staff
     */
    public function deliver(array $order, array $staff): void
    {
        $this->expect($order, ['shipped'], 'Only an order sent by cargo can be marked delivered.');
        $this->change($order, 'delivered', $staff, null, ['delivered_at' => gmdate('Y-m-d H:i:s')]);
        $this->notify($order['id'], fn (array $view) => $this->mailer->delivered($view));
    }

    /**
     * The buyer collected a paid order.
     *
     * @param array<string, mixed> $order
     * @param array{id: int} $staff
     */
    public function collected(array $order, array $staff): void
    {
        if ($order['delivery'] !== 'pickup') {
            throw new HttpException(409, 'wrong_delivery', 'Only an order the buyer collects can be marked as collected.');
        }
        $this->expect($order, ['confirmed'], 'The order can be collected once its payment is confirmed.');
        $this->change($order, 'delivered', $staff, 'Collected by the buyer', ['delivered_at' => gmdate('Y-m-d H:i:s')]);
        $this->notify($order['id'], fn (array $view) => $this->mailer->delivered($view));
    }

    /**
     * A note for the team (never shown to the buyer).
     *
     * @param array<string, mixed> $order
     * @param array{id: int} $staff
     */
    public function addNote(array $order, array $staff, string $note): void
    {
        $this->orders->addEvent($order['id'], 'note', null, null, $note, 'staff', $staff['id'], false);
    }

    /**
     * @param array<string, mixed> $order
     * @param list<string> $allowed
     */
    private function expect(array $order, array $allowed, string $message): void
    {
        if (!in_array($order['status'], $allowed, true)) {
            throw new HttpException(409, 'wrong_status', $message);
        }
    }

    /**
     * @param array<string, mixed> $order
     * @param array{id: int} $staff
     * @param array<string, mixed> $extra
     */
    private function change(array $order, string $to, array $staff, ?string $note, array $extra = []): void
    {
        $changed = $this->orders->changeStatus($order['id'], $order['status'], $to, 'staff', $staff['id'], $note, $extra);
        if (!$changed) {
            throw new HttpException(409, 'changed_meanwhile', 'The order changed in the meantime. Reload the page.');
        }
    }

    /** Emails the buyer after a change (failures are logged, never shown to staff as errors). */
    private function notify(int $orderId, callable $send): void
    {
        $order = $this->orders->find($orderId);
        if ($order === null) {
            return;
        }
        try {
            $send($this->service->present($order, false));
        } catch (Throwable $e) {
            $this->logger->error('Order email could not be sent', ['order' => $order['order_no'], 'error' => $e->getMessage()]);
        }
    }
}
