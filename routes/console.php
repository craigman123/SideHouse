<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Schedule::command('bookings:expire-unconfirmed-qrph')->everyMinute();
Schedule::command('membership:expire-card-purchases')->everyMinute();


// In-app notification for logged-in users whose paid booking is starting soon
Schedule::command('bookings:send-in-app-reminders')->everyFiveMinutes();
 
// Email for guests whose paid booking is starting soon
Schedule::command('bookings:send-email-reminders')->everyFiveMinutes();

// Check for PayMongo maintenance emails and parse the maintenance window
Schedule::command('app:check-paymongo-maintenance')->everyFiveMinutes();

Schedule::command('webhook:clean')->daily();
Schedule::command('logs:prune')->daily();

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');
