<?php

namespace App\Console\Commands;

use App\Support\Deployment\ProductionReadiness;
use Illuminate\Console\Command;

final class HaulHubProductionReadiness extends Command
{
    protected $signature = 'haulhub:production-readiness';
    protected $description = 'Read-only production configuration report (not a deployment approval)';

    public function handle(): int
    {
        $config = [];
        foreach (['app', 'session', 'database', 'mail', 'cors', 'cache', 'queue'] as $section) {
            $config[$section] = config($section, []);
        }
        $this->table(['Configuration check', 'Result'], array_map(
            static fn (array $check): array => [$check[0], $check[1] ? 'PASS' : 'BLOCKED'],
            ProductionReadiness::checks($config, app()->environment())
        ));
        foreach (ProductionReadiness::blockers() as $blocker) {
            $this->warn('BLOCKED: '.$blocker);
        }
        $this->warn('External evidence required: dependency audits, TLS, database grants, backup restoration, persistent private storage and operational monitoring.');
        $this->error('NOT READY FOR PRODUCTION. No changes made.');
        return self::FAILURE;
    }
}
