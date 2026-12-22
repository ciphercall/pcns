<?php

use App\Jobs\ProcessEvent;
use App\Reverb;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Artisan::command('pcns:recover', function () {
    $rows = DB::table('notification_events')->whereIn('state', ['pending', 'retry'])
        ->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))
        ->orderBy('id')->limit(100)->get(['id', 'payload_json']);
    foreach ($rows as $row) {
        ProcessEvent::enqueue($row->id, json_decode($row->payload_json, true)['notification']['priority']);
    }
    $this->info('Requeued '.$rows->count().' events.');
});
Artisan::command('pcns:signals', fn () => app(Reverb::class)->flush());
Schedule::command('pcns:recover')->everyMinute()->withoutOverlapping(5);
Schedule::command('pcns:signals')->everySecond()->withoutOverlapping(10);
