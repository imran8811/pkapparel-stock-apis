<?php

declare(strict_types=1);

// The API's scheduled work, from cron (cPanel → Cron Jobs) every 15 minutes:
//
//   */15 * * * * php /home/<account>/<api folder>/bin/cron.php
//
// Once a day (Pakistan date) it reminds buyers of unpaid orders, cancels those unpaid for too long, and cleans up (old
// guest carts, expired logins and links). Running it more often, or twice at once, does no harm.

use App\Core\App;
use App\Services\DailyJob;

require dirname(__DIR__) . '/vendor/autoload.php';

$app = App::create(dirname(__DIR__));

$daily = $app->container->get(DailyJob::class)->runIfDue();
if ($daily === null) {
    echo 'The daily job already ran today.' . PHP_EOL;
} else {
    echo 'Daily job: ' . implode(', ', array_map(static fn (string $what, int $count): string => "{$what}: {$count}", array_keys($daily), $daily)) . PHP_EOL;
}
