<?php

use App\Nomeat\Files;
use App\Nomeat\Questions;
use Illuminate\Support\Facades\Schedule;

Schedule::call(fn (Files $files) => $files->purge())->hourly()->name('purge-files');
Schedule::call(fn (Questions $questions) => $questions->closeStale())->hourly()->name('close-stale-questions');
