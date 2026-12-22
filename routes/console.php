<?php

use App\Nomeat\Files;
use Illuminate\Support\Facades\Schedule;

Schedule::call(fn (Files $files) => $files->purge())->hourly()->name('purge-files');
