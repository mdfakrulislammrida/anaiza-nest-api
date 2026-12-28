<?php

use App\Support\System\SystemEvents;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// There is no queue worker on the host: everything timed runs from here, and the one cron line that drives it is
//   * * * * * cd /path/to/api && php artisan schedule:run >> /dev/null 2>&1
Schedule::command('reviews:request')->everyFiveMinutes()->withoutOverlapping(10);
Schedule::command('checkouts:recover')->everyFiveMinutes()->withoutOverlapping(10);
Schedule::command('checkouts:tidy')->dailyAt('03:30')->timezone('Asia/Dhaka')->withoutOverlapping(10);

// Proof that the cron line is alive, read by Settings > System health.
Schedule::call(fn () => SystemEvents::mark('scheduler', 'ran'))->everyMinute()->name('scheduler-heartbeat')->withoutOverlapping(2);

// A backup of the database and the uploaded pictures, kept on the server (see config/backup.php).
Schedule::command('backup:run')->dailyAt('02:30')->timezone('Asia/Dhaka')->withoutOverlapping(120);

// The morning note about products that are finished or running low.
Schedule::command('stock:digest')->dailyAt('09:00')->timezone('Asia/Dhaka')->withoutOverlapping(10);

Schedule::command('system:tidy')->dailyAt('03:45')->timezone('Asia/Dhaka')->withoutOverlapping(10);

// Follow every booked parcel (the fallback beside Steadfast's webhook, and the only way for Pathao). Built to be light: see CourierSync.
Schedule::command('couriers:sync')->everyFifteenMinutes()->withoutOverlapping(14);

// The morning note of courier bookings that failed or have gone quiet.
Schedule::command('couriers:digest')->dailyAt('09:30')->timezone('Asia/Dhaka')->withoutOverlapping(10);

// A Purchase that Meta or TikTok did not get because they could not be reached is sent again (10 min, 30 min, 2 hours after the failure, within 24 hours);
// a refusal (a bad token) is not. Short HTTP timeouts and a time budget, see ConversionAttempts. Also forgets visitor details kept for a send over a day ago.
Schedule::command('conversions:retry')->everyTenMinutes()->withoutOverlapping(9);

// An order email that the mail server did not take (a timeout) is sent again: 15 minutes, 1 hour and 3 hours after each failure, within 24 hours.
// Hard 10-second mail timeout (config/mail.php) and the same 40-second budget as the other tasks that send mail.
Schedule::command('emails:retry')->everyFifteenMinutes()->withoutOverlapping(14);

// The dashboard's figures from Google Analytics (every run), Meta Ads (hourly), Search Console (every six hours) and Microsoft Clarity (once a day). Does nothing
// without their keys. Short HTTP timeouts and the same 40-second budget; the page itself never waits for them.
Schedule::command('dashboard:sync')->everyFifteenMinutes()->withoutOverlapping(14);

// Google's speed test of one page of the shop, each page once a day. It can take most of a minute, so it has a minute in which nothing but the heartbeat runs.
Schedule::command('dashboard:speed')->hourlyAt(7)->withoutOverlapping(10);
