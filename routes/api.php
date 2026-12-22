<?php

use App\Http\Authenticate;
use App\Http\Catalog;
use App\Http\Events;
use App\Http\Inbox;
use App\Http\Registry;
use App\Reverb;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->middleware('throttle:600,1')->group(function () {
    Route::post('events', [Events::class, 'store'])->middleware(Authenticate::class.':event');
    Route::get('events/{id}', [Events::class, 'show'])
        ->whereUuid('id')
        ->middleware(Authenticate::class.':service');
    Route::put('applications/{app}/routes', [Registry::class, 'sync'])
        ->middleware(Authenticate::class.':service');
    Route::put('applications/{app}/schema', [Registry::class, 'syncSchema'])
        ->middleware(Authenticate::class.':service');
    Route::put('applications/{app}/catalog', [Catalog::class, 'syncCatalog'])
        ->middleware(Authenticate::class.':service');
    Route::post('socket/authorize', [Reverb::class, 'authorize'])->middleware(Authenticate::class.':socket');
    Route::middleware(Authenticate::class.':inbox')->group(function () {
        Route::get('notifications', [Inbox::class, 'index']);
        Route::get('notifications/unread-count', [Inbox::class, 'unread']);
        Route::patch('notifications/{id}/read', [Inbox::class, 'read'])->whereNumber('id');
        Route::post('notifications/read-all', [Inbox::class, 'all']);
        Route::get('routes/resolve', [Inbox::class, 'resolve']);
    });
    Route::prefix('admin')->middleware(Authenticate::class.':admin')->group(function () {
        Route::put('users/{id}', [Catalog::class, 'user'])->whereNumber('id');
        Route::post('applications/{id}/companies', [Catalog::class, 'company'])->whereNumber('id');
        Route::post('applications/{id}/event-types', [Catalog::class, 'type'])->whereNumber('id');
        Route::get('applications', [Registry::class, 'applications']);
        Route::post('applications', [Registry::class, 'create']);
        Route::patch('applications/{id}', [Registry::class, 'update'])->whereNumber('id');
        Route::get('credentials', [Registry::class, 'credentials']);
        Route::post('credentials', [Registry::class, 'issue']);
        Route::delete('credentials/{key}', [Registry::class, 'revoke']);
        Route::get('events/failed', [Registry::class, 'failed']);
        Route::post('events/{id}/retry', [Registry::class, 'retry'])->whereNumber('id');
    });
});
