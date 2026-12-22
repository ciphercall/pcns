<?php

namespace App\Console\Commands;

use App\Provisioning\ApplicationProvisioner;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class LinkTransport extends Command
{
    protected $signature = 'pcns:local-import';

    protected $description = 'Register a local Transport manifest from stdin';

    public function handle(): int
    {
        if (
            ! app()->environment('local')
            || DB::getDatabaseName() !== 'notification_for'
            || ! in_array(DB::connection()->getConfig('host'), ['localhost', '127.0.0.1', '::1'])
        ) {
            return 1;
        }
        $input = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
        app(ApplicationProvisioner::class)->provision($this->manifest($input));
        $this->info('Transport application, event versions, users and company mappings ready.');

        return 0;
    }

    public function register(array $input): void
    {
        app(ApplicationProvisioner::class)->provision($this->manifest($input));
    }

    private function manifest(array $input): array
    {
        validator($input, [
            'key' => 'required|uuid',
            'secret' => 'required|string|size:64',
            'origin' => ['required', 'regex:#^http://(localhost|127\.0\.0\.1):[0-9]+$#D'],
            'companies' => 'required|array',
            'companies.*.id' => 'required|integer|min:1',
            'users' => 'required|array',
            'users.*.id' => 'required|integer|min:1',
            'users.*.active' => 'required|boolean',
        ])->validate();

        $origin = $input['origin'];
        $routes = [
            [
                'route_key' => 'transport.trip_settlement.view',
                'url_pattern' => '/expense-settles-index/{id}',
                'label' => 'Trip settlement',
            ],
            [
                'route_key' => 'transport.trip.view',
                'url_pattern' => '/trip-view/{id}',
                'label' => 'Trip',
            ],
        ];
        $types = [];
        foreach (['pending', 'completed', 'overdue'] as $status) {
            $types[] = [
                'event_key' => 'transport.trip.settlement_'.$status,
                'schema_version' => 1,
                'record_type' => 'trip_settlement',
                'route_key' => 'transport.trip_settlement.view',
                'default_priority' => 'high',
            ];
        }
        $types[] = [
            'event_key' => 'transport.trip.cancelled',
            'schema_version' => 1,
            'record_type' => 'trip',
            'route_key' => 'transport.trip.view',
            'default_priority' => 'high',
        ];

        return [
            'code' => 'transport',
            'name' => 'Transport',
            'base_url' => $origin,
            'allowed_origins' => array_values(array_unique([
                $origin,
                str_replace('127.0.0.1', 'localhost', $origin),
            ])),
            'key_id' => $input['key'],
            'secret' => $input['secret'],
            'users' => array_map(fn ($u) => [
                'id' => $u['id'],
                'name' => 'Transport '.$u['id'],
                'active' => $u['active'],
            ], $input['users']),
            'companies' => array_map(fn ($c) => [
                'local_company_id' => (string) $c['id'],
                'name' => 'Transport '.$c['id'],
            ], $input['companies']),
            'routes' => $routes,
            'event_types' => $types,
        ];
    }
}
