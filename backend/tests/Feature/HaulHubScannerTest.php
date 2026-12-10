<?php

namespace Tests\Feature;

use App\Support\Documents\ClamAvClient;
use Tests\TestCase;

final class HaulHubScannerTest extends TestCase
{
    public function test_only_exact_supported_replies_are_accepted(): void
    {
        $this->assertSame('clean',ClamAvClient::parseReply("stream: OK\0"));
        $this->assertSame('rejected',ClamAvClient::parseReply("stream: Eicar-Signature FOUND\0"));
        foreach (["stream: OK", "stream: OK\0extra", "stream: size limit ERROR\0", "PONG\0", '', "other: OK\0"] as $reply) {
            try { ClamAvClient::parseReply($reply); $this->fail('Unrecognised reply accepted.'); }
            catch (\RuntimeException $e) { $this->assertNotEmpty($e->getMessage()); }
        }
    }

    public function test_cli_refuses_testing_environment_even_if_enabled(): void
    {
        config(['haulhub_scanner.enabled'=>true,'haulhub_scanner.host'=>'127.0.0.1']);
        $this->artisan('haulhub:scan-documents',['--self-test'=>true])->assertExitCode(1);
    }
}
