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
 * Staff check the payments buyers report, against the accounts:
 * - Confirming one records what arrived and gives it a receipt (emailed as a PDF). Once the order is paid in full, or
 *   when staff confirm it anyway ("confirm_anyway", e.g. the bank's charge was taken off), the order is confirmed and its
 *   sets are taken out of stock; when a color no longer has them, nothing is confirmed (StockOrders::deduct).
 * - Rejecting one tells the buyer why; they can report it again.
 * - Staff can also record a payment the buyer did not report (e.g. sent on WhatsApp): it is confirmed at once.
 */
final class PaymentReview
{
    public function __construct(
        private readonly Database $db,
        private readonly Order $orders,
        private readonly OrderPayment $payments,
        private readonly DocumentNumbers $numbers,
        private readonly StockOrders $stock,
        private readonly OrderService $service,
        private readonly OrderMailer $mailer,
        private readonly OrderPdfs $pdfs,
        private readonly Logger $logger,
    ) {
    }

    /**
     * @param array{id: int} $staff
     * @return array<string, mixed> the order (staff view)
     */
    public function confirm(int $paymentId, array $staff, int $receivedCents, string $receivedOn, bool $confirmAnyway): array
    {
        $payment = $this->payment($paymentId);
        $orderId = $payment['order_id'];
        $orderConfirmed = false;

        $this->db->transaction(function () use ($paymentId, $orderId, $staff, $receivedCents, $receivedOn, $confirmAnyway, &$orderConfirmed): void {
            $receiptNo = $this->numbers->next(DocumentNumbers::RECEIPT);
            if (!$this->payments->confirm($paymentId, $staff['id'], $receivedCents, $receivedOn, $receiptNo)) {
                throw new HttpException(409, 'already_reviewed', 'This payment was already reviewed. Reload the page.');
            }
            $this->orders->addPaid($orderId, $receivedCents);
            $order = (array) $this->orders->find($orderId);
            $this->orders->addEvent(
                $orderId,
                'payment_confirmed',
                null,
                null,
                sprintf('Payment of %s received (receipt %s)', Format::money($receivedCents, StockSettings::CURRENCY), $receiptNo),
                'staff',
                $staff['id'],
            );

            if (!in_array($order['status'], Order::UNPAID_STATUSES, true)) {
                return;
            }
            if ($order['paid_cents'] >= $order['total_cents'] || $confirmAnyway) {
                // The sets leave the stock now; when one is short this throws and nothing is confirmed.
                $this->stock->deduct($order, $staff['id']);
                $this->orders->changeStatus(
                    $orderId,
                    $order['status'],
                    'confirmed',
                    'staff',
                    $staff['id'],
                    $order['paid_cents'] < $order['total_cents'] ? 'Confirmed before the full payment arrived' : null,
                    ['confirmed_at' => gmdate('Y-m-d H:i:s')],
                );
                $orderConfirmed = true;
            } elseif ($order['status'] === 'payment_review' && $this->payments->countPending($orderId) === 0) {
                $this->orders->changeStatus($orderId, 'payment_review', 'awaiting_payment', 'staff', $staff['id'], 'Part of the payment received');
            }
        });

        $order = (array) $this->orders->find($orderId);
        $confirmed = OrderService::presentPayment((array) $this->payments->find($paymentId), true);
        try {
            $buyerView = $this->service->present($order, false);
            $this->mailer->paymentConfirmed($buyerView, $confirmed, $this->pdfs->receipt($buyerView, $confirmed), $orderConfirmed);
            $this->payments->markReceiptSent($paymentId);
        } catch (Throwable $e) {
            $this->logger->error('Receipt email could not be sent', ['order' => $order['order_no'], 'error' => $e->getMessage()]);
        }

        return $this->service->present($order, true);
    }

    /**
     * @param array{id: int} $staff
     * @return array<string, mixed> the order (staff view)
     */
    public function reject(int $paymentId, array $staff, string $reason): array
    {
        $payment = $this->payment($paymentId);
        $orderId = $payment['order_id'];

        $this->db->transaction(function () use ($payment, $paymentId, $orderId, $staff, $reason): void {
            if (!$this->payments->reject($paymentId, $staff['id'], $reason)) {
                throw new HttpException(409, 'already_reviewed', 'This payment was already reviewed. Reload the page.');
            }
            $this->orders->addEvent(
                $orderId,
                'payment_rejected',
                null,
                null,
                sprintf('Payment of %s not confirmed: %s', Format::money($payment['amount_cents'], StockSettings::CURRENCY), $reason),
                'staff',
                $staff['id'],
            );
            $order = (array) $this->orders->find($orderId);
            if ($order['status'] === 'payment_review' && $this->payments->countPending($orderId) === 0) {
                $this->orders->changeStatus($orderId, 'payment_review', 'awaiting_payment', 'staff', $staff['id']);
            }
        });

        $order = (array) $this->orders->find($orderId);
        try {
            $this->mailer->paymentRejected($this->service->present($order, false), OrderService::presentPayment((array) $this->payments->find($paymentId), true));
        } catch (Throwable $e) {
            $this->logger->error('Rejection email could not be sent', ['order' => $order['order_no'], 'error' => $e->getMessage()]);
        }

        return $this->service->present($order, true);
    }

    /**
     * Records a payment the buyer did not report and confirms it at once.
     *
     * @param array<string, mixed> $order
     * @param array{id: int} $staff
     * @param array<string, mixed> $data validated input
     * @return array<string, mixed> the order (staff view)
     */
    public function record(array $order, array $staff, array $data): array
    {
        if (!OrderService::canPay($order)) {
            throw new HttpException(409, 'payment_not_due', 'Nothing is left to pay on this order.');
        }
        if ($this->payments->transactionUsed((string) $data['transaction_id'])) {
            throw new ValidationException(['transaction_id' => 'This transaction ID has already been recorded.']);
        }

        try {
            $paymentId = $this->payments->create($order['id'], [
                'amount_cents' => $data['amount_cents'],
                'transaction_id' => $data['transaction_id'],
                'transferred_on' => $data['transferred_on'],
                'payer_name' => $data['payer_name'],
                'payer_bank' => $data['payer_bank'],
                'notes' => $data['notes'] ?? null,
                'recorded_by_staff' => 1,
            ]);
        } catch (PDOException $e) {
            if (str_contains($e->getMessage(), 'order_payments_transaction')) {
                throw new ValidationException(['transaction_id' => 'This transaction ID has already been recorded.']);
            }
            throw $e;
        }

        return $this->confirm($paymentId, $staff, (int) $data['amount_cents'], (string) ($data['received_on'] ?? $data['transferred_on']), (bool) ($data['confirm_anyway'] ?? false));
    }

    /** @return array<string, mixed> */
    private function payment(int $id): array
    {
        $payment = $this->payments->find($id);
        if ($payment === null) {
            throw HttpException::notFound('This payment does not exist.');
        }
        if ($payment['status'] !== 'submitted') {
            throw new HttpException(409, 'already_reviewed', 'This payment was already reviewed. Reload the page.');
        }

        return $payment;
    }
}
