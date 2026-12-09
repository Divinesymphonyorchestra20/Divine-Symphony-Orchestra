<?php

use Illuminate\Support\Facades\Schedule;

// Run `php artisan schedule:run` every minute from cron (or Task Scheduler) in production.
Schedule::command('dso:security:purge')->daily();
