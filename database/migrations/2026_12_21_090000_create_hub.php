<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('applications', function (Blueprint $t) {
            $t->id();
            $t->string('code', 48)->unique();
            $t->string('name');
            $t->string('base_url');
            $t->jsonb('allowed_origins');
            $t->integer('rate_limit')->default(120);
            $t->boolean('active')->default(true);
            $t->timestampsTz();
        });
        Schema::create('application_credentials', function (Blueprint $t) {
            $t->id();
            $t->foreignId('application_id')->constrained();
            $t->string('key_id')->unique();
            $t->text('secret');
            $t->timestampTz('expires_at')->nullable();
            $t->timestampTz('revoked_at')->nullable();
            $t->timestampsTz();
        });
        foreach (['global_companies', 'global_users'] as $table) {
            Schema::create($table, function (Blueprint $t) {
                if ($t->getTable() === 'global_users') {
                    $t->unsignedBigInteger('id')->primary();
                } else {
                    $t->id();
                }$t->string('name');
                $t->boolean('active')->default(true);
                $t->timestampsTz();
            });
        }
        Schema::create('application_company_mappings', function (Blueprint $t) {
            $t->id();
            $t->foreignId('application_id')->constrained();
            $t->string('local_company_id', 64);
            $t->foreignId('company_id')->constrained('global_companies');
            $t->unique(['application_id', 'local_company_id'], 'local_company_unique');
        });
        Schema::create('application_event_types', function (Blueprint $t) {
            $t->id();
            $t->foreignId('application_id')->constrained();
            $t->string('event_key');
            $t->integer('schema_version');
            $t->jsonb('schema_json');
            $t->string('default_priority')->default('normal');
            $t->boolean('mandatory')->default(false);
            $t->boolean('active')->default(true);
            $t->unique(['application_id', 'event_key', 'schema_version'], 'event_version_unique');
        });
        Schema::create('application_routes', function (Blueprint $t) {
            $t->id();
            $t->foreignId('application_id')->constrained();
            $t->string('route_key');
            $t->string('url_pattern');
            $t->string('label');
            $t->boolean('active')->default(true);
            $t->unique(['application_id', 'route_key']);
        });
        Schema::create('notification_events', function (Blueprint $t) {
            $t->id();
            $t->foreignId('application_id')->constrained();
            $t->uuid('event_uuid');
            $t->foreignId('event_type_id')->constrained('application_event_types');
            $t->integer('schema_version');
            $t->string('actor_ref', 64)->nullable();
            $t->foreignId('company_id')->constrained('global_companies');
            $t->string('record_ref');
            $t->jsonb('payload_json');
            $t->char('digest', 64);
            $t->uuid('request_id');
            $t->timestampTz('occurred_at');
            $t->timestampTz('received_at');
            $t->string('state')->default('pending');
            $t->integer('attempts')->default(0);
            $t->timestampTz('next_attempt_at')->nullable();
            $t->string('last_error')->nullable();
            $t->unique(['application_id', 'event_uuid']);
            $t->index(['state', 'next_attempt_at']);
        });
        Schema::create('notifications', function (Blueprint $t) {
            $t->id();
            $t->foreignId('event_id')->constrained('notification_events');
            $t->foreignId('user_id')->constrained('global_users');
            $t->foreignId('company_id')->constrained('global_companies');
            $t->jsonb('title');
            $t->jsonb('body');
            $t->string('priority');
            $t->string('route_key');
            $t->string('record_id');
            $t->timestampTz('read_at')->nullable();
            $t->timestampTz('created_at');
            $t->unique(['event_id', 'user_id']);
        });
        DB::statement('CREATE INDEX inbox_recent ON notifications (user_id, created_at DESC, id DESC)');
        DB::statement(
            'CREATE INDEX inbox_unread ON notifications (user_id, company_id, id) '
            .'WHERE read_at IS NULL',
        );
        Schema::create('notification_deliveries', function (Blueprint $t) {
            $t->id();
            $t->foreignId('notification_id')->constrained();
            $t->string('channel');
            $t->string('status');
            $t->integer('attempts')->default(0);
            $t->timestampTz('next_attempt_at')->nullable();
            $t->string('provider_ref')->nullable();
            $t->string('last_error')->nullable();
            $t->timestampTz('sent_at')->nullable();
            $t->unique(['notification_id', 'channel']);
            $t->index(['status', 'next_attempt_at']);
        });
        Schema::create('notification_preferences', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained('global_users');
            $t->foreignId('event_type_id')->constrained('application_event_types');
            $t->string('channel');
            $t->boolean('enabled')->default(true);
            $t->jsonb('quiet_hours')->nullable();
            $t->unique(['user_id', 'event_type_id', 'channel'], 'user_preference_unique');
        });
        Schema::create('notification_audit_logs', function (Blueprint $t) {
            $t->id();
            $t->string('actor');
            $t->string('action');
            $t->string('entity');
            $t->jsonb('diff')->nullable();
            $t->uuid('request_id');
            $t->timestampTz('created_at');
        });
        Schema::create('event_processing_attempts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('event_id')->constrained('notification_events');
            $t->integer('attempt_no');
            $t->string('outcome');
            $t->string('error_code')->nullable();
            $t->uuid('request_id');
            $t->timestampTz('created_at');
            $t->unique(['event_id', 'attempt_no']);
        });
    }

    public function down(): void
    {
        $tables = [
            'event_processing_attempts',
            'notification_audit_logs',
            'notification_preferences',
            'notification_deliveries',
            'notifications',
            'notification_events',
            'application_routes',
            'application_event_types',
            'application_company_mappings',
            'global_users',
            'global_companies',
            'application_credentials',
            'applications',
        ];

        foreach ($tables as $table) {
            Schema::dropIfExists($table);
        }
    }
};
