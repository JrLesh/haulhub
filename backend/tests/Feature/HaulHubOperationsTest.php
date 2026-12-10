<?php

namespace Tests\Feature;

use App\Support\Documents\ClamAvClient;
use App\Support\Operations\LocalOperations;
use Tests\TestCase;

final class HaulHubOperationsTest extends TestCase
{
    public function test_signature_age_is_strict_and_uses_utc(): void
    {
        $now = strtotime('2026-12-10T10:00:00Z');
        $this->assertSame(3600, ClamAvClient::parseSignatureAge("ClamAV 1.4.3/28207/Thu Dec 10 09:00:00 2026\0", $now));
        $this->assertGreaterThan(ClamAvClient::MAX_SIGNATURE_AGE, ClamAvClient::parseSignatureAge("ClamAV 1.4.3/28200/Mon Dec  7 09:00:00 2026\0", $now));
        foreach (["ClamAV 1.4.3/28207/Thu Dec 10 09:00:00 2026", "ClamAV 1.4.3/28207/Thu Dec 10 11:00:00 2026\0", "ClamAV 1.4.3/28207/Fri Dec 10 09:00:00 2026\0", "private-sentinel\0", "PONG\0"] as $reply) {
            try { ClamAvClient::parseSignatureAge($reply, $now); $this->fail('Invalid reply accepted.'); }
            catch (\RuntimeException $e) { $this->assertStringNotContainsString('private-sentinel', $e->getMessage()); }
        }
    }

    public function test_aggregate_alerts_do_not_ignore_failures_or_old_quarantine(): void
    {
        $counts = ['quarantined_over_one_hour'=>0,'outbox_failed'=>0,'notification_deliveries_failed'=>0,'queue_failed_jobs'=>0];
        $this->assertFalse(LocalOperations::needsAttention($counts));
        foreach (array_keys($counts) as $key) {
            $this->assertTrue(LocalOperations::needsAttention(array_replace($counts, [$key=>1])));
        }
        $this->assertTrue(LocalOperations::needsAttention([]));
    }

    public function test_commands_refuse_testing_environment_even_if_enabled(): void
    {
        config(['haulhub_scanner.scheduled'=>true,'haulhub_scanner.enabled'=>true]);
        $this->artisan('haulhub:operations-status')->expectsOutputToContain('Local haulhub_dev database required')->assertExitCode(1);
        $this->artisan('haulhub:scan-cycle')->expectsOutputToContain('Opt-in local haulhub_dev')->assertExitCode(1);
    }
}
