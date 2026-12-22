<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

class InstallLocal extends Command
{
    protected $signature = 'pcns:install {--pilot : Seed the local Transport example}';

    protected $description = 'Create or initialize the dedicated local notification_for database';

    public function handle(): int
    {
        $config = config('database.connections.pgsql');
        if (
            ! app()->environment('local')
            || config('database.default') !== 'pgsql'
            || $config['url']
            || ! in_array($config['host'], ['127.0.0.1', 'localhost', '::1'], true)
            || $config['database'] !== 'notification_for'
            || ! config('app.key')
        ) {
            $this->error(
                'Requires local PostgreSQL, DB_DATABASE=notification_for, '
                .'no DB_URL and a configured APP_KEY.',
            );

            return self::FAILURE;
        }
        try {
            config([
                'database.connections.maintenance' => array_replace($config, ['database' => 'postgres']),
            ]);
            $server = DB::connection('maintenance');
            if (! $server->selectOne("select 1 from pg_database where datname = 'notification_for'")) {
                $server->unprepared('CREATE DATABASE notification_for');
                $this->info('Created notification_for.');
            }
            DB::disconnect('maintenance');
            if (DB::scalar('select current_database()') !== 'notification_for') {
                return self::FAILURE;
            }
        } catch (Throwable) {
            $this->error(
                'Cannot connect or create notification_for. '
                .'Check local PostgreSQL, .env credentials and CREATEDB privileges. '
                .'If already created, use php artisan migrate --seed.',
            );

            return self::FAILURE;
        }
        if (
            ! Schema::hasTable('notification_events')
            && DB::scalar("select count(*) from information_schema.tables where table_schema='public'") > 0
        ) {
            $this->error('Unrecognized nonempty schema. Nothing was migrated.');

            return self::FAILURE;
        }

        return $this->call('migrate', ['--seed' => $this->option('pilot')]);
    }
}
