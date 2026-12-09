<?php

namespace Tests\Feature;

use App\Support\Deployment\ProductionReadiness;
use Tests\TestCase;

final class HaulHubProductionReadinessTest extends TestCase
{
    public function test_missing_configuration_fails_without_disclosing_values(): void
    {
        $checks = ProductionReadiness::checks(['app' => ['key' => 'private-sentinel']], 'local');
        $this->assertCount(12, $checks);
        foreach ($checks as [$description, $passed]) {
            $this->assertFalse($passed, $description);
        }
        $this->assertStringNotContainsString('private-sentinel', json_encode($checks, JSON_THROW_ON_ERROR));
    }

    public function test_secure_candidate_configuration_does_not_remove_release_blockers(): void
    {
        $config = [
            'app' => ['env'=>'production','debug'=>false,'url'=>'https://haulhub.example.test','cipher'=>'AES-256-CBC','key'=>'base64:'.base64_encode(random_bytes(32))],
            'session' => ['driver'=>'database','table'=>'haulhub_sessions','secure'=>true,'http_only'=>true,'domain'=>null,'path'=>'/','same_site'=>'lax'],
            'database' => ['default'=>'pgsql','connections'=>['pgsql'=>['database'=>'freight_prod','username'=>'freight_runtime','sslmode'=>'verify-full']]],
            'mail' => ['default'=>'smtp','mailers'=>['smtp'=>['transport'=>'smtp']]],
            'cors' => ['allowed_origins'=>[],'allowed_origins_patterns'=>[],'supports_credentials'=>false],
            'cache' => ['default'=>'database'],
            'queue' => ['default'=>'database','connections'=>['database'=>['retry_after'=>90]]],
        ];
        foreach (ProductionReadiness::checks($config, 'production') as [$description, $passed]) {
            $this->assertTrue($passed, $description);
        }
        $this->assertNotEmpty(ProductionReadiness::blockers());
        $config['database']['connections']['pgsql']['url'] = 'postgresql://private-sentinel';
        $config['session']['secure'] = false;
        $checks = array_column(ProductionReadiness::checks($config, 'production'), 1, 0);
        $this->assertFalse($checks['PostgreSQL configured without development/test database or account']);
        $this->assertFalse($checks['Session cookies are Secure and HttpOnly']);
    }

    public function test_readiness_command_remains_blocked_and_does_not_print_secrets(): void
    {
        config(['app.key'=>'private-sentinel']);
        $this->artisan('haulhub:production-readiness')
            ->expectsOutputToContain('NOT READY FOR PRODUCTION')
            ->doesntExpectOutputToContain('private-sentinel')
            ->assertExitCode(1);
    }
}
