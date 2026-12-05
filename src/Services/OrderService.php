<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\Format;
use App\Core\HttpException;
use App\Core\Logger;
use App\Core\ValidationException;
use App\Models\Order;
use App\Models\OrderPayment;
use PDOException;
use Throwable;

/**
 * Orders as the buyer and staff see them, the buyer's payment reports and cancellations, and order numbers.
 * An order is paid in full before it is sent or collected; the buyer reports each payment with its transaction ID
 * (and a slip if they like), and staff confirm it (PaymentReview).
 */
final class OrderService
{
    public function __construct(
        private readonly Database $db,
        private readonly Order $orders,
        private readonly OrderPayment $payments,
        private readonly PrivateFiles $files,
        private readonly StockSettings $stock,
        private readonly OrderMailer $mailer,
        private readonly Logger $logger,
    ) {
    }

    /**
     * The whole order. The buyer's view leaves out staff notes and ids, and has the payment details while something is
     * left to pay.
     *
     * @param array<string, mixed> $order database row
     * @return array<string, mixed>
     */
    public function present(array $order, bool $forStaff): array
    {
        $payments = $this->payments->forOrder($order['id']);
        $amounts = self::amounts($order);
        $canPay = self::canPay($order);
        $dispatchDays = $this->stock->dispatchDays();

        $presented = [
            'order_no' => $order['order_no'],
            'status' => $order['status'],
            'status_label' => self::statusLabel($order),
            'placed_at' => $order['placed_at'],
            'currency' => StockSettings::CURRENCY,
            'delivery' => $order['delivery'],
            'delivery_label' => Order::DELIVERIES[$order['delivery']] ?? $order['delivery'],
            'cargo_company' => $order['cargo_company'],
            'notes' => $order['notes'],
            'customer' => $order['customer'],
            'address' => $order['address'],
            'total_sets' => $order['total_sets'],
            'total_pcs' => $order['total_pcs'],
            'lines' => $this->orders->lines($order['id']),
            'amounts' => $amounts,
            'payments' => array_map(static fn (array $p): array => self::presentPayment($p, $forStaff), $payments),
            'events' => $this->orders->events($order['id'], !$forStaff),
            'can_submit_payment' => $canPay,
            'can_cancel' => self::canCancel($order, $payments),
            // Where to pay, while something is left to pay.
            'payment_details' => !$forStaff && $canPay ? $this->stock->payment() : null,
            // Where an order the buyer collects is ready.
            'pickup' => $order['delivery'] === 'pickup' ? $this->stock->pickup() : null,
            'dispatch_days' => $dispatchDays,
            // Once paid: the day it should be sent or ready to collect.
            'dispatch_by' => $order['confirmed_at'] === null ? null : Format::local($order['confirmed_at'])->modify("+{$dispatchDays} days")->format('Y-m-d'),
            // While unpaid: the last day to pay. The daily job cancels an unpaid order the next day (DailyJob::handleUnpaid).
            'pay_by' => in_array($order['status'], Order::UNPAID_STATUSES, true)
                ? Format::local($order['placed_at'])->modify('+' . ($this->stock->paymentDays() - 1) . ' days')->format('Y-m-d')
                : null,
            'shipment' => $order['shipment'],
            'confirmed_at' => $order['confirmed_at'],
            'shipped_at' => $order['shipped_at'],
            'delivered_at' => $order['delivered_at'],
            'cancelled_at' => $order['cancelled_at'],
            'cancel_reason' => $order['cancel_reason'],
        ];
        if ($forStaff) {
            $presented = ['id' => $order['id'], 'customer_id' => $order['customer_id']] + $presented;
        }

        return $presented;
    }

    /**
     * One row of an order list (buyer's account or admin).
     *
     * @param array<string, mixed> $order database row with line summaries (Order::forCustomer / adminList)
     * @return array<string, mixed>
     */
    public static function summary(array $order, bool $forStaff): array
    {
        $amounts = self::amounts($order);
        $summary = [
            'order_no' => $order['order_no'],
            'status' => $order['status'],
            'status_label' => self::statusLabel($order),
            'placed_at' => $order['placed_at'],
            'delivery' => $order['delivery'],
            'delivery_label' => Order::DELIVERIES[$order['delivery']] ?? $order['delivery'],
            'total_sets' => $order['total_sets'],
            'total_pcs' => $order['total_pcs'],
            'styles' => $order['styles'] ?? [],
            'color_count' => $order['color_count'] ?? 0,
            'image_path' => $order['image_path'] ?? null,
            'total_cents' => $amounts['total_cents'],
            'due_cents' => $amounts['due_cents'],
        ];
        if ($forStaff) {
            $summary = ['id' => $order['id'], 'customer_id' => $order['customer_id']] + $summary + [
                'company_name' => $order['customer']['company_name'] ?? '',
                'city' => $order['address']['city'] ?? ($order['customer']['city'] ?? ''),
            ];
        }

        return $summary;
    }

    /**
     * Totals: the order is paid in full, in one or more payments. Nothing is due once it is cancelled.
     *
     * @param array<string, mixed> $order
     * @return array{total_cents: int, paid_cents: int, due_cents: int}
     */
    public static function amounts(array $order): array
    {
        $due = $order['status'] === 'cancelled' ? 0 : max(0, $order['total_cents'] - $order['paid_cents']);

        return ['total_cents' => $order['total_cents'], 'paid_cents' => $order['paid_cents'], 'due_cents' => $due];
    }

    /** @param array<string, mixed> $order */
    public static function statusLabel(array $order): string
    {
        if ($order['status'] === 'confirmed' && $order['delivery'] === 'pickup') {
            return 'Paid, ready to collect soon';
        }
        if ($order['status'] === 'delivered' && $order['delivery'] === 'pickup') {
            return 'Collected';
        }

        return Order::STATUSES[$order['status']] ?? $order['status'];
    }

    /**
     * @param array<string, mixed> $payment database row
     * @return array<string, mixed>
     */
    public static function presentPayment(array $payment, bool $forStaff): array
    {
        $presented = [
            'amount_cents' => $payment['amount_cents'],
            'transaction_id' => $payment['transaction_id'],
            'transferred_on' => $payment['transferred_on'],
            'payer_name' => $payment['payer_name'],
            'payer_bank' => $payment['payer_bank'],
            'has_slip' => $payment['slip_path'] !== null,
            'notes' => $payment['notes'],
            'status' => $payment['status'],
            'status_label' => OrderPayment::STATUSES[$payment['status']] ?? $payment['status'],
            'rejection_reason' => $payment['rejection_reason'],
            'receipt_no' => $payment['receipt_no'],
            'received_cents' => $payment['received_cents'],
            'received_on' => $payment['received_on'],
            'reviewed_at' => $payment['reviewed_at'],
            'created_at' => $payment['created_at'],
        ];
        if ($forStaff) {
            $presented = ['id' => $payment['id']] + $presented + [
                'slip_name' => $payment['slip_name'],
                'reviewed_by' => $payment['reviewed_by'],
                'recorded_by_staff' => $payment['recorded_by_staff'],
            ];
        }

        return $presented;
    }

    /**
     * The buyer cancels an order before paying anything.
     *
     * @param array<string, mixed> $order
     */
    public function cancelByCustomer(array $order, int $customerId, ?string $reason): void
    {
        if (!self::canCancel($order, $this->payments->forOrder($order['id']))) {
            throw new HttpException(409, 'cannot_cancel', 'This order can no longer be cancelled online. Please contact us.');
        }
        $changed = $this->orders->changeStatus($order['id'], $order['status'], 'cancelled', 'customer', $customerId, $reason, [
            'cancelled_at' => gmdate('Y-m-d H:i:s'),
            'cancel_reason' => $reason === null ? 'Cancelled by the buyer' : mb_substr($reason, 0, 500),
        ]);
        if (!$changed) {
            throw new HttpException(409, 'cannot_cancel', 'This order changed in the meantime. Reload the page.');
        }

        $fresh = $this->orders->find($order['id']);
        if ($fresh !== null) {
            try {
                $this->mailer->cancelledByBuyer($this->present($fresh, true));
            } catch (Throwable $e) {
                $this->logger->error('Cancellation email could not be sent', ['order' => $order['order_no'], 'error' => $e->getMessage()]);
            }
        }
    }

    /**
     * The buyer reports a payment (bank transfer, JazzCash or Easypaisa), with the transaction ID and an optional slip.
     *
     * @param array<string, mixed> $order
     * @param array<string, mixed> $data validated: amount_cents, transaction_id, transferred_on, payer_name, payer_bank, notes
     * @param array<string, mixed>|null $slip the uploaded slip ($_FILES entry) or null
     * @return array<string, mixed> the payment (buyer's view)
     */
    public function submitPayment(array $order, int $customerId, array $data, ?array $slip): array
    {
        if (!self::canPay($order)) {
            throw new HttpException(409, 'payment_not_due', 'No payment is due for this order right now.');
        }

        $placedOn = Format::local($order['placed_at'])->format('Y-m-d');
        $tomorrow = Format::local()->modify('+1 day')->format('Y-m-d');
        $errors = [];
        if ($data['transferred_on'] > $tomorrow) {
            $errors['transferred_on'] = 'The payment date cannot be in the future.';
        } elseif ($data['transferred_on'] < (new \DateTimeImmutable($placedOn))->modify('-1 day')->format('Y-m-d')) {
            $errors['transferred_on'] = 'The payment date cannot be before the order date (' . Format::date($placedOn) . ').';
        }
        if ($this->payments->transactionUsed($data['transaction_id'])) {
            $errors['transaction_id'] = 'This transaction ID has already been reported. Check the number, or contact us if you think this is a mistake.';
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        $file = $this->files->store($slip, 'payment-slips', 'slip');
        try {
            $paymentId = $this->db->transaction(function () use ($order, $customerId, $data, $file): int {
                $id = $this->payments->create($order['id'], [
                    'amount_cents' => $data['amount_cents'],
                    'transaction_id' => $data['transaction_id'],
                    'transferred_on' => $data['transferred_on'],
                    'payer_name' => $data['payer_name'],
                    'payer_bank' => $data['payer_bank'],
                    'slip_path' => $file['path'] ?? null,
                    'slip_name' => $file['name'] ?? null,
                    'slip_type' => $file['type'] ?? null,
                    'notes' => $data['notes'] ?? null,
                ]);
                $note = sprintf('Payment of %s reported, transaction %s', Format::money($data['amount_cents'], StockSettings::CURRENCY), $data['transaction_id']);
                if ($order['status'] === 'awaiting_payment') {
                    $this->orders->changeStatus($order['id'], 'awaiting_payment', 'payment_review', 'customer', $customerId, $note);
                } else {
                    $this->orders->addEvent($order['id'], 'payment_submitted', null, null, $note, 'customer', $customerId);
                }

                return $id;
            });
        } catch (PDOException $e) {
            $this->files->delete($file['path'] ?? null);
            if (str_contains($e->getMessage(), 'order_payments_transaction')) {
                throw new ValidationException(['transaction_id' => 'This transaction ID has already been reported.']);
            }
            throw $e;
        }

        $payment = (array) $this->payments->find($paymentId);
        $fresh = $this->orders->find($order['id']);
        if ($fresh !== null) {
            try {
                $this->mailer->paymentSubmitted($this->present($fresh, false), $this->present($fresh, true), self::presentPayment($payment, true));
            } catch (Throwable $e) {
                $this->logger->error('Payment emails could not be sent', ['order' => $order['order_no'], 'error' => $e->getMessage()]);
            }
        }

        return self::presentPayment($payment, false);
    }

    /** A new order number: PK-YYMMDD-NNN (Pakistan date, random, so the number of orders is not shown). */
    public function nextOrderNo(): string
    {
        $prefix = 'PK-' . Format::local()->format('ymd') . '-';
        for ($i = 0; $i < 50; $i++) {
            $orderNo = $prefix . random_int(100, 999);
            if (!$this->orders->orderNoExists($orderNo)) {
                return $orderNo;
            }
        }

        // 50 misses means a very busy day: add a fourth digit.
        return $prefix . random_int(1000, 9999);
    }

    /** @param array<string, mixed> $order Whether the buyer can report a payment: unpaid, or paid only in part. */
    public static function canPay(array $order): bool
    {
        return in_array($order['status'], Order::UNPAID_STATUSES, true) && $order['total_cents'] > $order['paid_cents'];
    }

    /**
     * The buyer can cancel an order until a payment is reported (a rejected report does not count).
     *
     * @param array<string, mixed> $order
     * @param list<array<string, mixed>> $payments
     */
    private static function canCancel(array $order, array $payments): bool
    {
        return $order['status'] === 'awaiting_payment'
            && array_filter($payments, static fn (array $p): bool => $p['status'] !== 'rejected') === [];
    }
}
