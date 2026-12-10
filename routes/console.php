<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('reservations:prune-cancelled')->dailyAt('03:00');
