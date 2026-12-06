<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('invites:prune')->daily();
