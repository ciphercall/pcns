<?php

namespace App\Provisioning;

use App\Hub;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use RuntimeException;

final class ApplicationProvisioner
{
    private function allowedSchemes(): string
    {
        return (app()->environment('local', 'testing') || config('pcns.allow_http_origins'))
            ? 'http,https'
            : 'https';
    }

    public function provision(array $input): array
    {
        $code = (string) ($input['code'] ?? '');
        $key = preg_quote($code, '/');
        $schemes = $this->allowedSchemes();
        $routeKey = ['required', 'distinct', 'string', 'max:160', 'regex:/^'.$key.'\.[a-z0-9_.-]+$/D'];

        $v = Validator::make($input, [
            'code' => ['required', 'regex:/^[a-z][a-z0-9_-]{1,47}$/D'],
            'name' => 'required|string|max:160',
            'base_url' => ['required', 'url:'.$schemes, 'max:255'],
            'allowed_origins' => 'required|array|list|min:1|max:20',
            'allowed_origins.*' => ['required', 'url:'.$schemes, 'max:255'],
            'rate_limit' => 'sometimes|integer|min:1|max:60000',
            'key_id' => 'required|uuid',
            'secret' => 'required|string|size:64',
            'routes' => 'sometimes|array|list|max:200',
            'routes.*.route_key' => $routeKey,
            'routes.*.label' => 'required|string|max:150',
            'routes.*.active' => 'sometimes|boolean',
            'routes.*.url_pattern' => [
                'required',
                'string',
                'max:255',
                'regex:#^/(?:[A-Za-z0-9_-]+/)*\{id\}(?:/[A-Za-z0-9_-]+)*$#D',
            ],
            'event_types' => 'sometimes|array|list|max:500',
            'event_types.*.event_key' => $routeKey,
            'event_types.*.schema_version' => 'required|integer|min:1|max:32767',
            'event_types.*.record_type' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{1,64}$/D'],
            'event_types.*.route_key' => $routeKey,
            'event_types.*.default_priority' => 'required|in:critical,high,normal,low',
            'event_types.*.mandatory' => 'sometimes|boolean',
            'users' => 'sometimes|array|list|max:100000',
            'users.*.id' => 'required|integer|min:1',
            'users.*.name' => 'sometimes|nullable|string|max:150',
            'users.*.active' => 'sometimes|boolean',
            'companies' => 'sometimes|array|list|max:5000',
            'companies.*.local_company_id' => ['required', 'string', 'max:64', 'regex:/^[a-zA-Z0-9_-]{1,64}$/D'],
            'companies.*.company_id' => 'sometimes|integer|min:1',
            'companies.*.name' => 'sometimes|nullable|string|max:150',
        ])->validate();

        $v['routes'] = $v['routes'] ?? [];
        $v['event_types'] = $v['event_types'] ?? [];
        $v['users'] = $v['users'] ?? [];
        $v['companies'] = $v['companies'] ?? [];

        return DB::transaction(function () use ($v) {
            $app = DB::table('applications')->where('code', $v['code'])->first();
            $meta = [
                'name' => $v['name'],
                'base_url' => $v['base_url'],
                'allowed_origins' => json_encode(array_values(array_unique($v['allowed_origins']))),
                'updated_at' => now(),
            ];
            if (isset($v['rate_limit'])) {
                $meta['rate_limit'] = $v['rate_limit'];
            }
            if ($app) {
                $id = $app->id;
                DB::table('applications')->where('id', $id)->update($meta);
            } else {
                $id = DB::table('applications')->insertGetId($meta + [
                    'code' => $v['code'],
                    'rate_limit' => $v['rate_limit'] ?? 120,
                    'active' => true,
                    'created_at' => now(),
                ]);
            }

            $credential = DB::table('application_credentials')->where('key_id', $v['key_id'])->first();
            if (! $credential) {
                DB::table('application_credentials')->insert([
                    'application_id' => $id,
                    'key_id' => $v['key_id'],
                    'secret' => encrypt($v['secret']),
                    'created_at' => now(),
                ]);
            } elseif (
                $credential->application_id != $id
                || $credential->revoked_at
                || ! hash_equals(decrypt($credential->secret), $v['secret'])
            ) {
                throw new RuntimeException('Credential conflict');
            }

            foreach ($v['routes'] as $route) {
                DB::table('application_routes')->updateOrInsert(
                    ['application_id' => $id, 'route_key' => $route['route_key']],
                    [
                        'url_pattern' => $route['url_pattern'],
                        'label' => $route['label'],
                        'active' => $route['active'] ?? true,
                    ],
                );
            }

            $typeCount = 0;
            foreach ($v['event_types'] as $type) {
                $schema = json_encode([
                    'record_type' => $type['record_type'],
                    'route_key' => $type['route_key'],
                ]);
                $existing = DB::table('application_event_types')->where([
                    'application_id' => $id,
                    'event_key' => $type['event_key'],
                    'schema_version' => $type['schema_version'],
                ])->first();
                if ($existing) {
                    if ($existing->schema_json !== $schema) {
                        throw new RuntimeException('Event version schema conflict: '.$type['event_key']);
                    }
                    DB::table('application_event_types')->where('id', $existing->id)->update([
                        'default_priority' => $type['default_priority'],
                        'mandatory' => $type['mandatory'] ?? false,
                    ]);
                } else {
                    DB::table('application_event_types')->insert([
                        'application_id' => $id,
                        'event_key' => $type['event_key'],
                        'schema_version' => $type['schema_version'],
                        'schema_json' => $schema,
                        'default_priority' => $type['default_priority'],
                        'mandatory' => $type['mandatory'] ?? false,
                    ]);
                    $typeCount++;
                }
            }

            $userCount = 0;
            foreach ($v['users'] as $user) {
                $existing = DB::table('global_users')->where('id', $user['id'])->first();
                if ($existing) {
                    $update = ['updated_at' => now()];
                    if (array_key_exists('active', $user)) {
                        $update['active'] = $user['active'];
                    }
                    if (! empty($user['name'])) {
                        $update['name'] = $user['name'];
                    }
                    DB::table('global_users')->where('id', $user['id'])->update($update);
                } else {
                    DB::table('global_users')->insert([
                        'id' => $user['id'],
                        'name' => ! empty($user['name']) ? $user['name'] : $v['code'].' '.$user['id'],
                        'active' => $user['active'] ?? true,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                    $userCount++;
                }
            }

            $mappings = [];
            foreach ($v['companies'] as $company) {
                $local = (string) $company['local_company_id'];
                $scope = ['application_id' => $id, 'local_company_id' => $local];
                $mapping = DB::table('application_company_mappings')->where($scope)->first();
                if ($mapping) {
                    $mappings[] = [
                        'local_company_id' => $local,
                        'company_id' => $mapping->company_id,
                    ];

                    continue;
                }
                $companyId = $company['company_id'] ?? null;
                if ($companyId !== null) {
                    if (! DB::table('global_companies')->where('id', $companyId)->exists()) {
                        throw new RuntimeException('Unknown global company '.$companyId);
                    }
                } else {
                    $companyId = DB::table('global_companies')->insertGetId([
                        'name' => ! empty($company['name']) ? $company['name'] : $v['code'].' '.$local,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
                DB::table('application_company_mappings')->insert($scope + ['company_id' => $companyId]);
                $mappings[] = ['local_company_id' => $local, 'company_id' => $companyId];
            }

            Hub::audit('application.provisioned', $v['code'], [
                'routes' => count($v['routes']),
                'event_types' => count($v['event_types']),
                'new_event_types' => $typeCount,
                'users' => count($v['users']),
                'new_users' => $userCount,
                'companies' => count($v['companies']),
            ]);

            return [
                'id' => $id,
                'code' => $v['code'],
                'routes' => count($v['routes']),
                'event_types' => count($v['event_types']),
                'users' => count($v['users']),
                'companies' => $mappings,
            ];
        });
    }
}
