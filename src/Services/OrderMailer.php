<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use App\Core\Format;
use App\Models\Settings;

/**
 * Order emails, in the old stock pages' wording. The buyer's link to their order pages on the website; staff
 * notifications go to the contact email (Admin → Settings → Contact) and link to the admin. Each email to the buyer has
 * the staff address as its reply-to, and each to staff the buyer's.
 */
final class OrderMailer
{
    public function __construct(
        private readonly Mailer $mailer,
        private readonly Config $config,
        private readonly Settings $settings,
        private readonly StockSettings $stock,
    ) {
    }

    /**
     * Order placed: the buyer gets the amount, the payment details and the next steps; staff get a summary.
     *
     * @param array<string, mixed> $order buyer's view of the order
     * @param array<string, mixed> $staffView staff view (with ids)
     */
    public function placed(array $order, array $staffView): void
    {
        $links = $this->links($order['order_no'], $staffView['id']);
        $total = self::money($order['amounts']['total_cents']);
        $due = self::money($order['amounts']['due_cents']);
        $cargo = $order['delivery'] === 'cargo';

        $this->toBuyer($order, "Your order {$order['order_no']}", [
            'title' => 'Thank you for your order',
            'intro' => sprintf('Please pay %s to confirm your order. Your sets are taken out of stock for you once the payment is confirmed.', $due),
            'facts' => [
                'Order' => $order['order_no'],
                'Sets' => self::setsText($order),
                'Total' => $total,
                'Delivery' => $cargo ? sprintf('Cargo to %s', $order['address']['city'] ?? 'your city') : 'You collect it from us',
                'Payment reference' => $order['order_no'],
            ],
            'paragraphs' => [
                'Pay by bank transfer, JazzCash or Easypaisa, then tell us the transaction ID on the Confirm payment page.',
                $cargo
                    ? sprintf('Once the payment is confirmed, we book the cargo and send your order within %d days. You pay the cargo charges when it arrives.', $order['dispatch_days'])
                    : sprintf('Once the payment is confirmed, your order is ready to collect within %d days.', $order['dispatch_days']),
                sprintf('An order that is not paid within %d days is cancelled.', $this->stock->paymentDays()),
            ],
            'stockPayment' => $order['payment_details'] ?? [],
            'button' => ['label' => 'Confirm payment', 'url' => $links['confirm_payment']],
        ]);

        $this->toStaff($staffView, sprintf('[%s] New order from %s, %s', $order['order_no'], $order['customer']['company_name'], $total), [
            'title' => 'New order',
            'intro' => sprintf('%s placed an order. It waits for the payment; the sets are taken out of stock when you confirm it.', $order['customer']['company_name']),
            'facts' => [
                'Buyer' => trim($order['customer']['contact_name'] . ', ' . ($order['customer']['city'] ?? ''), ', '),
                'Phone' => $order['customer']['phone'],
                'Sets' => self::setsText($order),
                'Total' => $total,
                'Delivery' => $cargo ? sprintf('Cargo to %s', $order['address']['city'] ?? '') : 'Collects it',
                'Cargo company wanted' => $order['cargo_company'],
                'Notes' => $order['notes'],
            ],
            'lines' => true,
        ], $links);
    }

    /**
     * The buyer reported a payment: staff are asked to check it, the buyer is told we are checking it.
     *
     * @param array<string, mixed> $order buyer's view
     * @param array<string, mixed> $staffView
     * @param array<string, mixed> $payment
     */
    public function paymentSubmitted(array $order, array $staffView, array $payment): void
    {
        $links = $this->links($order['order_no'], $staffView['id']);
        $amount = self::money($payment['amount_cents']);

        $this->toStaff($staffView, sprintf('[%s] Payment to check: %s, transaction %s', $order['order_no'], $amount, $payment['transaction_id']), [
            'title' => 'A payment to check',
            'intro' => sprintf('%s reported a payment of %s. Check it against the account, then confirm or reject it on the order.', $order['customer']['company_name'], $amount),
            'facts' => [
                'Transaction ID' => $payment['transaction_id'],
                'Sent on' => Format::date($payment['transferred_on']),
                'Sent by' => $payment['payer_name'],
                'Paid from' => $payment['payer_bank'],
                'Slip' => $payment['has_slip'] ? 'Attached on the order page' : null,
                'Notes' => $payment['notes'],
            ],
        ], $links);

        $this->toBuyer($order, "We received your payment details for {$order['order_no']}", [
            'title' => 'Thank you, we are checking your payment',
            'intro' => sprintf('You reported a payment of %s (transaction %s, sent on %s).', $amount, $payment['transaction_id'], Format::date($payment['transferred_on'])),
            'paragraphs' => ['We match it with our account and email you a receipt once it is confirmed. Your sets are then taken out of stock for you.'],
            'button' => ['label' => 'View your order', 'url' => $links['order']],
        ]);
    }

    /** @param array<string, mixed> $staffView The buyer cancelled before paying. */
    public function cancelledByBuyer(array $staffView): void
    {
        $this->toStaff($staffView, sprintf('[%s] Order cancelled by %s', $staffView['order_no'], $staffView['customer']['company_name']), [
            'title' => 'Order cancelled by the buyer',
            'intro' => sprintf('%s cancelled the order before paying. Nothing else needs to be done.', $staffView['customer']['company_name']),
            'facts' => ['Reason' => $staffView['cancel_reason']],
        ], $this->links($staffView['order_no'], $staffView['id']));
    }

    /**
     * A payment was confirmed: the receipt (PDF) goes to the buyer.
     *
     * @param array<string, mixed> $order buyer's view after the confirmation
     * @param array<string, mixed> $payment the confirmed payment (with the receipt number)
     * @param bool $confirmed whether this payment confirmed the order (its sets left the stock)
     */
    public function paymentConfirmed(array $order, array $payment, string $receiptPdf, bool $confirmed): void
    {
        $outstanding = $order['amounts']['due_cents'];
        $paragraphs = [];
        if ($confirmed && $order['delivery'] === 'cargo') {
            $paragraphs[] = sprintf('Your sets are taken out of stock for you. We are packing your order and will send it by cargo by %s, then email you the cargo company and the bilty number.', Format::date($order['dispatch_by']));
        } elseif ($confirmed) {
            $pickup = $this->stock->pickup();
            $paragraphs[] = sprintf('Your sets are taken out of stock for you. Your order will be ready to collect on %s%s.', Format::date($order['dispatch_by']), $pickup['address'] !== null ? ' at ' . $pickup['address'] : '');
            if ($pickup['hours'] !== null) {
                $paragraphs[] = 'Collection times: ' . $pickup['hours'] . '.';
            }
        } elseif ($outstanding > 0) {
            $paragraphs[] = 'This does not cover the full amount yet. Please send the rest, or contact us if you think this is a mistake.';
        }

        $this->toBuyer($order, sprintf('Payment received for %s (receipt %s)', $order['order_no'], $payment['receipt_no']), [
            'title' => 'Thank you, we received your payment',
            'intro' => sprintf('Your payment of %s is confirmed. Your receipt is attached.', self::money((int) $payment['received_cents'])),
            'facts' => [
                'Receipt' => $payment['receipt_no'],
                'Amount received' => self::money((int) $payment['received_cents']),
                'Still to pay' => $outstanding > 0 ? self::money($outstanding) : null,
            ],
            'paragraphs' => $paragraphs,
            'button' => ['label' => 'View your order', 'url' => $this->links($order['order_no'])['order']],
        ], [['name' => OrderPdfs::receiptFilename($payment['receipt_no']), 'content' => $receiptPdf, 'type' => 'application/pdf']]);
    }

    /**
     * @param array<string, mixed> $order buyer's view
     * @param array<string, mixed> $payment
     */
    public function paymentRejected(array $order, array $payment): void
    {
        $this->toBuyer($order, "We could not confirm your payment for {$order['order_no']}", [
            'title' => 'We could not confirm your payment',
            'intro' => sprintf('You reported a payment of %s (transaction %s), but we could not match it with our accounts.', self::money((int) $payment['amount_cents']), $payment['transaction_id']),
            'facts' => ['Reason' => (string) $payment['rejection_reason']],
            'paragraphs' => ['Please check the details and report the payment again, or reply to this email and we will help.'],
            'button' => $order['can_submit_payment'] ? ['label' => 'Report the payment again', 'url' => $this->links($order['order_no'])['confirm_payment']] : null,
        ]);
    }

    /** @param array<string, mixed> $order buyer's view */
    public function shipped(array $order): void
    {
        $shipment = $order['shipment'] ?? [];
        $this->toBuyer($order, "Your order {$order['order_no']} is on its way", [
            'title' => 'Your order is on its way',
            'intro' => sprintf('We sent your order by %s to %s.', $shipment['cargo_company'] ?? 'cargo', $order['address']['city'] ?? 'your city'),
            'facts' => [
                'Sent on' => isset($shipment['shipped_on']) ? Format::date($shipment['shipped_on']) : null,
                'Cargo company' => $shipment['cargo_company'] ?? null,
                'Bilty / tracking number' => $shipment['bilty_no'] ?? null,
                'Note' => $shipment['note'] ?? null,
            ],
            'paragraphs' => [
                'Pay the cargo charges to the cargo company when you collect your goods.',
                'If there is an issue with your order, tell us within 7 days of receiving it.',
            ],
            'button' => ['label' => 'View your order', 'url' => $this->links($order['order_no'])['order']],
        ]);
    }

    /** @param array<string, mixed> $order buyer's view */
    public function delivered(array $order): void
    {
        $collected = $order['delivery'] === 'pickup';
        $this->toBuyer($order, $collected ? "Thank you for collecting order {$order['order_no']}" : "Your order {$order['order_no']} was delivered", [
            'title' => $collected ? 'Thank you for your order' : 'Your order was delivered',
            'intro' => $collected ? 'You collected your order. We hope it sells well.' : 'Your order has arrived. We hope it sells well.',
            'paragraphs' => ['If there is an issue with your order, such as a fault, a wrong size or a wrong color, tell us within 7 days and send us photos.'],
            'button' => ['label' => 'See what is in stock', 'url' => $this->webUrl('/')],
        ]);
    }

    /**
     * A short notice to the buyer (e.g. the order was cancelled by staff).
     *
     * @param array<string, mixed> $order buyer's view
     */
    public function notice(array $order, string $title, string $message, ?string $reason = null): void
    {
        $this->toBuyer($order, "{$title}: order {$order['order_no']}", [
            'title' => $title,
            'intro' => $message,
            'facts' => ['Reason' => $reason],
            'button' => ['label' => 'View your order', 'url' => $this->links($order['order_no'])['order']],
        ]);
    }

    /**
     * The reminder for an unpaid order, with the last day to pay (pay_by); the daily job cancels it the day after.
     *
     * @param array<string, mixed> $order buyer's view (with the payment details)
     */
    public function paymentReminder(array $order): void
    {
        $due = self::money($order['amounts']['due_cents']);
        $this->toBuyer($order, "Reminder: payment for order {$order['order_no']}", [
            'title' => 'Your order is waiting for the payment',
            'intro' => sprintf('We have not received the payment of %s for your order yet. Your sets are only taken out of stock for you once it is confirmed, so they may sell out.', $due),
            'facts' => ['Payment due' => $due, 'Payment reference' => $order['order_no']],
            'paragraphs' => [
                sprintf('Please pay by %s. If the payment has not arrived by then, the order is cancelled automatically.', Format::date((string) $order['pay_by'])),
                'Already paid? Tell us the transaction ID on the Confirm payment page. Changed your mind? You can cancel the order on your order page.',
            ],
            'stockPayment' => $order['payment_details'] ?? [],
            'button' => ['label' => 'Confirm payment', 'url' => $this->links($order['order_no'])['confirm_payment']],
        ]);
    }

    /** @param array<string, mixed> $order buyer's view */
    public function autoCancelled(array $order): void
    {
        $this->toBuyer($order, "Order {$order['order_no']} was cancelled", [
            'title' => 'Your order was cancelled',
            'intro' => sprintf('We did not receive the payment within %d days, so the order was cancelled automatically. Nothing else needs to be done.', $this->stock->paymentDays()),
            'paragraphs' => ['If you still want these goods, place a new order while they are in stock, or reply to this email and we will help.'],
            'button' => ['label' => 'See what is in stock', 'url' => $this->webUrl('/')],
        ]);
    }

    /** "12 sets (72 pcs)" */
    private static function setsText(array $order): string
    {
        return sprintf('%d %s (%d pcs)', $order['total_sets'], $order['total_sets'] === 1 ? 'set' : 'sets', $order['total_pcs']);
    }

    private static function money(int $cents): string
    {
        return Format::money($cents, StockSettings::CURRENCY);
    }

    /**
     * @param array<string, mixed> $order
     * @param array<string, mixed> $content order-update template variables
     * @param list<array{name: string, content: string, type: string}> $attachments
     */
    private function toBuyer(array $order, string $subject, array $content, array $attachments = []): void
    {
        $this->mailer->send(
            (string) $order['customer']['email'],
            "{$subject} | PK Apparel Stock",
            // The content's own values (e.g. the payment block) come first; the rest are defaults.
            $this->mailer->render('order-update', $content + ['order' => $order, 'stockPayment' => false, 'preheader' => $content['intro']] + $this->layoutData()),
            $this->staffAddress(),
            $attachments,
        );
    }

    /**
     * A staff notification (stock-staff template), to the contact email.
     *
     * @param array<string, mixed> $order staff view
     * @param array<string, mixed> $content title, intro, facts, lines (bool: list the order's lines)
     * @param array<string, string> $links
     */
    private function toStaff(array $order, string $subject, array $content, array $links): void
    {
        $to = $this->staffAddress();
        if ($to === null) {
            return;
        }
        $this->mailer->send(
            $to,
            $subject,
            $this->mailer->render('stock-staff', $content + ['order' => $order, 'links' => $links, 'preheader' => $content['intro']] + $this->layoutData()),
            (string) $order['customer']['email'],
        );
    }

    /** @return array<string, string> The buyer's order pages and the admin's. */
    private function links(string $orderNo, int $orderId = 0): array
    {
        return [
            'order' => $this->webUrl("/account/orders/{$orderNo}"),
            'confirm_payment' => $this->webUrl("/account/orders/{$orderNo}/confirm-payment"),
            'admin' => $this->webUrl("/admin/orders/{$orderId}"),
        ];
    }

    /** @return array<string, mixed> */
    private function layoutData(): array
    {
        return ['contact' => $this->settings->get('contact', []), 'shop_url' => $this->webUrl('/')];
    }

    /** Where staff notifications go: the contact email (Admin → Settings), or nowhere while it is empty. */
    private function staffAddress(): ?string
    {
        $contact = $this->settings->get('contact', []);
        $email = is_array($contact) ? trim((string) ($contact['email'] ?? '')) : '';

        return filter_var($email, FILTER_VALIDATE_EMAIL) === false ? null : $email;
    }

    private function webUrl(string $path): string
    {
        return rtrim($this->config->string('web.url'), '/') . $path;
    }
}
