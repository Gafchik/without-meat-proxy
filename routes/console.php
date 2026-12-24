<?php

use App\Nomeat\Erasure;
use App\Nomeat\Files;
use App\Nomeat\Journal;
use App\Nomeat\Keys;
use App\Nomeat\Outbox;
use App\Nomeat\Questions;
use App\Nomeat\Updates;
use Illuminate\Support\Facades\Schedule;

Schedule::call(fn (Files $files) => $files->purge())->hourly()->name('purge-files');
Schedule::call(fn (Erasure $erasure) => $erasure->expire())->daily()->name('expire-threads');
Schedule::call(fn (Keys $keys, Journal $journal) => [$keys->purge(), $journal->purge()])->daily()->name('purge-keys-and-journal');
Schedule::call(fn (Questions $questions) => $questions->closeStale())->hourly()->name('close-stale-questions');
Schedule::call(fn (Outbox $outbox) => $outbox->closeStale())->hourly()->name('close-stale-messages');
Schedule::call(fn (Updates $updates) => $updates->announce())->everyMinute()->name('announce-updates')->withoutOverlapping();
