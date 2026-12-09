<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('family:prune-photos')->daily()->withoutOverlapping();
