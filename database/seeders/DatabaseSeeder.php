<?php

namespace Database\Seeders;

use App\Hub;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('local', 'testing')) {
            throw new \RuntimeException('Local pilot only.');
        }
        DB::transaction(function () {
            if (DB::table('applications')->where('code', 'transport')->exists()) {
                return;
            }
            $url = 'http://127.0.0.1:5173';
            $app = DB::table('applications')->insertGetId([
                'code' => 'transport',
                'name' => 'Transport',
                'base_url' => $url,
                'allowed_origins' => json_encode([$url]),
                'created_at' => now(),
            ]);
            $company = DB::table('global_companies')->insertGetId(['name' => 'Pilot Company']);
            DB::table('application_company_mappings')->insert([
                'application_id' => $app,
                'local_company_id' => '3',
                'company_id' => $company,
            ]);
            foreach ([53, 61] as $id) {
                DB::table('global_users')->insert(['id' => $id, 'name' => 'Pilot '.$id]);
            }
            $route = 'transport.trip_settlement.view';
            DB::table('application_event_types')->insert([
                'application_id' => $app,
                'event_key' => 'transport.trip.settlement_pending',
                'schema_version' => 1,
                'schema_json' => json_encode([
                    'record_type' => 'trip_settlement',
                    'route_key' => $route,
                ]),
                'default_priority' => 'high',
            ]);
            DB::table('application_routes')->insert([
                'application_id' => $app,
                'route_key' => $route,
                'url_pattern' => '/expense-settles-index/{id}',
                'label' => 'Trip settlement',
            ]);
            $tripRoute = 'transport.trip.view';
            DB::table('application_event_types')->insert([
                'application_id' => $app,
                'event_key' => 'transport.trip.cancelled',
                'schema_version' => 1,
                'schema_json' => json_encode([
                    'record_type' => 'trip',
                    'route_key' => $tripRoute,
                ]),
                'default_priority' => 'high',
            ]);
            DB::table('application_routes')->insert([
                'application_id' => $app,
                'route_key' => $tripRoute,
                'url_pattern' => '/trip-view/{id}',
                'label' => 'Trip',
            ]);
            $key = Hub::key($app);
            $this->command?->info('Save these local credentials now. They are shown once.');
            $this->command?->line(json_encode($key));
        });
    }
}
