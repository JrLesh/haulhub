<?php

namespace Tests\Feature;

use App\Domain\System\DatabaseHealth;
use Mockery\MockInterface;
use Tests\TestCase;

class HaulHubFoundationTest extends TestCase
{
    public function test_health_does_not_require_database(): void
    {
        $this->mock(DatabaseHealth::class, fn (MockInterface $mock) => $mock->shouldNotReceive('isReady'));
        $response = $this->getJson('/api/v1/health')->assertOk()->assertJsonPath('data.status', 'ok')->assertJsonPath('data.api_version', 'v1');
        $this->assertSame($response->json('meta.request_id'), $response->headers->get('X-Request-ID'));
        $this->assertNotEmpty($response->json('meta.request_id'));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $response->assertHeader('X-Content-Type-Options','nosniff')->assertHeader('Referrer-Policy','no-referrer');
    }

    public function test_readiness_success(): void
    {
        $this->mock(DatabaseHealth::class, fn (MockInterface $mock) => $mock->shouldReceive('isReady')->once()->andReturn(true));
        $this->getJson('/api/v1/ready')->assertOk()->assertJsonPath('data.checks.database', 'ok');
    }

    public function test_readiness_failure_is_sanitised(): void
    {
        $this->mock(DatabaseHealth::class, fn (MockInterface $mock) => $mock->shouldReceive('isReady')->once()->andReturn(false));
        $this->getJson('/api/v1/ready')->assertStatus(503)->assertJsonPath('error.code', 'DATABASE_UNAVAILABLE')->assertJsonMissingPath('exception')->assertJsonMissingPath('trace');
    }

    public function test_unknown_api_route_returns_json_even_without_accept_header(): void
    {
        $this->get('/api/v1/does-not-exist')->assertNotFound()->assertJsonPath('error.code', 'NOT_FOUND')->assertJsonMissingPath('trace')->assertHeader('X-Content-Type-Options','nosniff')->assertHeader('Referrer-Policy','no-referrer');
    }

    public function test_wrong_http_method_preserves_allow_header(): void
    {
        $this->postJson('/api/v1/health')->assertStatus(405)->assertJsonPath('error.code', 'METHOD_NOT_ALLOWED')->assertHeader('Allow');
    }

    public function test_request_ids_are_unique_and_not_client_controlled(): void
    {
        $first = $this->getJson('/api/v1/health', ['X-Request-ID' => 'untrusted'])->assertOk()->json('meta.request_id');
        $second = $this->getJson('/api/v1/health')->assertOk()->json('meta.request_id');
        $this->assertNotSame('untrusted', $first);
        $this->assertNotSame($first, $second);
    }
}
