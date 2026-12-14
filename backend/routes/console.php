<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

\Illuminate\Support\Facades\Schedule::command('leadsy:lark-pull')
    ->hourly()
    ->withoutOverlapping(30)
    ->runInBackground();
\Illuminate\Support\Facades\Schedule::command('leadsy:detect-stalled-deals')->dailyAt('08:00');
\Illuminate\Support\Facades\Schedule::command('leadsy:detect-churn-risks')->dailyAt('08:30');
\Illuminate\Support\Facades\Schedule::command('leadsy:detect-csm-alerts')->dailyAt('09:00');

// Keeps AI cost conversion (USD -> tenant's active currency) accurate day to day.
// Was previously manual-only (Settings -> Currency -> "Sync Rates").
\Illuminate\Support\Facades\Schedule::command('app:sync-exchange-rates')
    ->dailyAt('00:05')
    ->timezone('Asia/Jakarta');

// Chips away at the unassessed-leads backlog without depending on the Redis
// queue worker (which has repeatedly gone silent for hours at a time — see
// ScreenUnassessedLeadsCommand's docblock). withoutOverlapping() guards
// against a slow run still executing when the next tick fires.
\Illuminate\Support\Facades\Schedule::command('leadsy:screen-unassessed --limit=10 --max-seconds=540')
    ->everyTenMinutes()
    ->withoutOverlapping(12)
    ->runInBackground();

// Executes due steps for active multi-touch omnichannel sales cadences.
\Illuminate\Support\Facades\Schedule::command('leadsy:process-cadences')
    ->everyFifteenMinutes()
    ->withoutOverlapping(10)
    ->runInBackground();

// Inspects active pipeline for SLA breaches and escalates stale deals.
\Illuminate\Support\Facades\Schedule::command('leadsy:check-sla-breaches')
    ->hourly()
    ->withoutOverlapping(10)
    ->runInBackground();

// Syncs inbound emails from IMAP mailboxes into Omnichannel Inbox.
\Illuminate\Support\Facades\Schedule::command('email:sync')
    ->everyTenMinutes()
    ->withoutOverlapping(8)
    ->runInBackground();

// Runs automated Order-to-Cash billing scheduler to issue invoices when trigger dates arrive.
\Illuminate\Support\Facades\Schedule::command('finance:run-billing-scheduler')
    ->dailyAt('00:15')
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping(15)
    ->runInBackground();



