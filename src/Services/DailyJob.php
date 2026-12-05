<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\Format;
use App\Core\Logger;
use App\Models\Cart;
use App\Models\Order;
use App\Models\Settings;
use Throwable;

/**
 * Once a day (bin/cron.php): unpaid orders get one payment reminder after 2 days and are cancelled after the stock
 * settings' payment days (7 by default), as on the old stock pages; their stock was never held, so nothing goes back.
 * Then the clean-ups: guest carts nobody touched for 30 days, expired logins and email links, old rate-limit counters.
 * It records when it ran.
 */
final class DailyJob
{
    /** Unpaid orders get one reminder after this many days. */
    public const REMINDER_DAYS = 2;

    public function __construct(
        private readonly Database $db,
        private readonly TokenService $tokens,
        private readonly Settings $settings,
        private readonly Order $orders,
        private readonly Cart $carts,
        private readonly StockSettings $stock,
        private readonly OrderService $service,
        private readonly OrderMailer $mailer,
        private readonly Logger $logger,
    ) {
    }

    /** @return array<string, int> What was done. */
    public function run(): array
    {
        $today = Format::local()->setTime(0, 0);
        $done = ['payment reminders sent' => 0, 'unpaid orders cancelled' => 0];
        foreach ($this->orders->unpaid() as $order) {
            try {
                $result = $this->handleUnpaid($order, $today);
            } catch (Throwable $e) {
                $this->logger->error('Daily job: unpaid order not handled', ['order' => $order['order_no'], 'error' => $e->getMessage()]);
                continue;
            }
            if ($result === 'reminded') {
                $done['payment reminders sent']++;
            } elseif ($result === 'cancelled') {
                $done['unpaid orders cancelled']++;
            }
        }

        $done += [
            'guest carts removed' => $this->carts->purgeGuests(),
            'expired logins removed' => $this->tokens->purgeExpired(),
            'old email links removed' => $this->db->execute('DELETE FROM customer_tokens WHERE expires_at < UTC_TIMESTAMP() - INTERVAL 30 DAY'),
            'old rate limits removed' => $this->db->execute('DELETE FROM rate_limits WHERE window_start < UTC_TIMESTAMP() - INTERVAL 1 DAY'),
        ];
        $this->settings->set('daily_job', ['last_run_at' => gmdate(DATE_ATOM)]);

        return $done;
    }

    /** @return array<string, int>|null what was done, or null when it already ran today (Pakistan date) */
    public function runIfDue(): ?array
    {
        $last = $this->settings->get('daily_job', []);
        $lastRun = is_array($last) && is_string($last['last_run_at'] ?? null) ? strtotime($last['last_run_at']) : false;
        if ($lastRun !== false && Format::local('@' . $lastRun)->format('Y-m-d') === Format::local()->format('Y-m-d')) {
            return null;
        }

        return $this->run();
    }

    /**
     * One unpaid order: a reminder after REMINDER_DAYS days, cancelled after the payment days.
     *
     * @param array<string, mixed> $order
     * @return string|null "reminded", "cancelled" or null (nothing due today)
     */
    public function handleUnpaid(array $order, \DateTimeImmutable $today): ?string
    {
        $placed = Format::local($order['placed_at'])->setTime(0, 0);
        $days = (int) $placed->diff($today)->format('%r%a');
        $cancelDays = $this->stock->paymentDays();

        if ($days >= $cancelDays) {
            $reason = sprintf('The payment did not arrive within %d days', $cancelDays);
            $changed = $this->orders->changeStatus($order['id'], 'awaiting_payment', 'cancelled', 'system', null, $reason, [
                'cancelled_at' => gmdate('Y-m-d H:i:s'),
                'cancel_reason' => $reason,
            ]);
            $fresh = $changed ? $this->orders->find($order['id']) : null;
            if ($fresh !== null) {
                $this->mailer->autoCancelled($this->service->present($fresh, false));
            }

            return $changed ? 'cancelled' : null;
        }
        if ($days >= self::REMINDER_DAYS && $order['reminders_sent'] < 1) {
            // Count the reminder first, so a failing mail server never causes repeated reminders.
            $this->orders->countReminder($order['id']);
            $this->orders->addEvent($order['id'], 'reminder', null, null, 'Payment reminder sent', 'system', null, false);
            $this->mailer->paymentReminder($this->service->present($order, false), $placed->modify("+{$cancelDays} days")->format('Y-m-d'));

            return 'reminded';
        }

        return null;
    }
}
