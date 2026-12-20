<?php
declare(strict_types=1);

use Fyre\Scheduling\Frequency;
use Fyre\Scheduling\Schedule;

/** @var Schedule $schedule */
$schedule->command('db:lock:purge', Frequency::dailyAt(2), 'Australia/Brisbane');
