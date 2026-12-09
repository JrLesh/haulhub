<?php

namespace App\Console\Commands;

use App\Support\Deployment\PrivilegedProvisioning;
use App\Support\Deployment\ProductionReadiness;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use DomainException;
use Throwable;

final class HaulHubProvisionProductionRole extends Command
{
    protected $signature = 'haulhub:production-provision {email} {role : administrator or financial_reviewer} {--database= : Exact intended production database name} {--reference= : Approved external change ticket}';
    protected $description = 'Interactive production CLI grant to an existing verified account; never converts existing memberships';

    public function handle(PrivilegedProvisioning $provisioning): int
    {
        if (!app()->environment('production') || $this->option('no-interaction') || !$this->input->isInteractive()) {
            $this->error('Interactive production operator session required.');
            return self::FAILURE;
        }
        $email = strtolower(trim((string) $this->argument('email')));
        $role = (string) $this->argument('role');
        $reference = (string) $this->option('reference');
        $database = (string) $this->option('database');
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || preg_match('/(?:@|\.)(?:example\.(?:com|net|org)|example|test|invalid|localhost)\z/i', $email)
            || !in_array($role,['administrator','financial_reviewer'],true)
            || !preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]{2,79}\z/D',$reference)
            || !preg_match('/\A[a-zA-Z_][a-zA-Z0-9_]{0,62}\z/D',$database)
            || in_array(strtolower($database),['haulhub_dev','haulhub_test','postgres','template0','template1'],true)) {
            $this->error('A real account, supported role, explicit production database and approved change reference are required.');
            return self::FAILURE;
        }
        $config = [];
        foreach (['app','session','database','mail','cors','cache','queue'] as $section) $config[$section] = config($section, []);
        foreach (ProductionReadiness::checks($config, app()->environment()) as [$description,$passed]) {
            if (!$passed) { $this->error('Provisioning blocked: '.$description); return self::FAILURE; }
        }
        if (config('auth.providers.users.model') !== \App\Models\HaulHubUser::class) {
            $this->error('HaulHub identity provider must be configured.'); return self::FAILURE;
        }
        try {
            if (DB::connection()->getDriverName() !== 'pgsql' || DB::connection()->getDatabaseName() !== $database
                || DB::selectOne('SELECT current_database() AS name')->name !== $database) {
                $this->error('Configured and actual database must match the explicitly selected production database.'); return self::FAILURE;
            }
            if (!$this->confirm('Grant '.$role.' to '.$email.' in '.$database.' under change '.$reference.'?', false)
                || $this->ask('Type the exact target email to confirm') !== $email) return self::FAILURE;
            $membership = $provisioning->grant($email,$role,$reference);
        } catch (DomainException $e) {
            $this->error($e->getMessage()); return self::FAILURE;
        } catch (Throwable) {
            // Never display SQL, connection credentials, or raw exception details.
            $this->error('Provisioning failed. No successful grant confirmed; inspect restricted operational records before retrying.'); return self::FAILURE;
        }
        $this->info('Production role granted. Membership UUID: '.$membership);
        return self::SUCCESS;
    }
}
