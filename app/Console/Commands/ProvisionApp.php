<?php

namespace App\Console\Commands;

use App\Provisioning\ApplicationProvisioner;
use Illuminate\Console\Command;
use RuntimeException;

class ProvisionApp extends Command
{
    protected $signature = 'pcns:provision-app
        {--manifest= : JSON manifest path with routes, event_types, users and companies}
        {--code= : Application code (defaults to PCNS_APP_CODE)}
        {--name= : Application name (defaults to PCNS_APP_NAME)}
        {--base-url= : Public application origin (defaults to PCNS_BASE_URL)}
        {--origins= : Comma separated allowed origins (defaults to PCNS_ALLOWED_ORIGINS)}
        {--key-id= : Service key id (defaults to PCNS_KEY_ID)}
        {--secret= : Service secret, 64 hex (defaults to PCNS_SECRET)}
        {--rate-limit= : Requests per minute for the service credential}';

    protected $description = 'Create or update an application registration, credential and optional schema/catalog';

    public function handle(ApplicationProvisioner $provisioner): int
    {
        $manifest = [];
        if ($path = $this->option('manifest')) {
            if (! is_file($path)) {
                $this->error('Manifest not found: '.$path);

                return self::FAILURE;
            }
            $manifest = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
            if (! is_array($manifest)) {
                throw new RuntimeException('Manifest must be a JSON object.');
            }
        }

        $originOption = $this->option('origins');
        $originEnv = env('PCNS_ALLOWED_ORIGINS', '');
        $origins = $originOption ?: $originEnv;
        if (is_string($origins)) {
            $origins = array_values(array_filter(array_map('trim', explode(',', $origins))));
        }

        $input = $manifest;
        foreach ([
            'code' => $this->option('code') ?: env('PCNS_APP_CODE'),
            'name' => $this->option('name') ?: env('PCNS_APP_NAME'),
            'base_url' => $this->option('base-url') ?: env('PCNS_BASE_URL'),
            'key_id' => $this->option('key-id') ?: env('PCNS_KEY_ID'),
            'secret' => $this->option('secret') ?: env('PCNS_SECRET'),
        ] as $field => $value) {
            if ($value !== null && $value !== '') {
                $input[$field] = $value;
            }
        }
        if ($origins) {
            $input['allowed_origins'] = $origins;
        }
        if ($this->option('rate-limit') !== null && $this->option('rate-limit') !== '') {
            $input['rate_limit'] = (int) $this->option('rate-limit');
        } elseif (env('PCNS_RATE_LIMIT')) {
            $input['rate_limit'] = (int) env('PCNS_RATE_LIMIT');
        }
        if (empty($input['name']) && ! empty($input['code'])) {
            $input['name'] = $input['code'];
        }

        $result = $provisioner->provision($input);
        $this->info('Provisioned application '.$result['code'].' (id '.$result['id'].').');
        $this->line('Routes: '.$result['routes'].' | Event types: '.$result['event_types']
            .' | Users: '.$result['users'].' | Companies: '.count($result['companies']));

        return self::SUCCESS;
    }
}
