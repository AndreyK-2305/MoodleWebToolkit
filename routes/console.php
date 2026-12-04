<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('executions:recover-dispatches --stale=5')
    ->everyMinute()
    ->withoutOverlapping();

Schedule::command('executions:reconcile-remote-operations --limit=100')
    ->everyMinute()
    ->withoutOverlapping(5);

Schedule::command('executions:recover-event-outbox --limit=20')
    ->everyMinute()
    ->withoutOverlapping();

Schedule::command('destinations:observe-preparations --limit=50')
    ->everyMinute()
    ->withoutOverlapping();

Schedule::command('notifications:dispatch --limit=50')
    ->everyMinute()
    ->withoutOverlapping();
