<?php

use Illuminate\Support\Facades\Schedule;

// Weekly billing, due Mondays at 08:00 Europe/Vilnius (see App\Billing\WeeklyRun).
// Asking every five minutes lets a missed, crashed or partly failed run catch up.
Schedule::command('invoices:generate --if-due')
    ->everyFiveMinutes()
    ->sendOutputTo('/dev/stdout');

// Report damaged records in the scheduler's log before anyone depends on them.
Schedule::command('billing:reconcile')
    ->dailyAt('03:00')
    ->timezone('Europe/Vilnius')
    ->sendOutputTo('/dev/stdout');
