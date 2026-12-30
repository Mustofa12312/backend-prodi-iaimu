<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('iums:daily')->dailyAt('06:00')->withoutOverlapping();
Schedule::command('iums:event-reminders')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('iums:backup')->dailyAt('01:00')->withoutOverlapping();
Schedule::command('queue:prune-failed --hours=720')->weekly();
