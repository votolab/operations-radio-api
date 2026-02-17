<?php

namespace Tests\Feature;

use App\Services\OrApiTokenValidator;
use Illuminate\Support\Facades\Config;
use Mockery;
use Tests\TestCase;

class CallsEndpointTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->mockTokenValidator();
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_or_calls_require_bearer_token(): void
    {
        $response = $this->getJson('/or/v1/calls');

        $response->assertStatus(401)
            ->assertJsonFragment(['error' => 'unauthorized']);
    }

    public function test_or_calls_reject_invalid_token(): void
    {
        $this->mockTokenValidator(fn () => false);

        $response = $this->withHeaders($this->authorizedHeaders())
            ->getJson('/or/v1/calls?collection=demo');

        $response->assertStatus(401)
            ->assertJsonFragment(['error' => 'unauthorized']);
    }

    public function test_it_requires_collection_param(): void
    {
        $response = $this->withHeaders($this->authorizedHeaders())
            ->getJson('/or/v1/calls');

        $response->assertStatus(422)
            ->assertJson(['error' => 'collection is required']);
    }

    public function test_it_rejects_invalid_type_values(): void
    {
        $response = $this->withHeaders($this->authorizedHeaders())
            ->getJson('/or/v1/calls?collection=demo&type=foo,bar');

        $response->assertStatus(422)
            ->assertJson([
                'error' => 'invalid type',
                'invalid_types' => ['foo', 'bar'],
            ]);
    }

    public function test_or_worker_connection_uses_env_credentials(): void
    {
        $config = Config::get('database.connections.or_worker');

        $this->assertNotSame('root', $config['username']);
        $this->assertNotSame('laravel', $config['database']);
        $this->assertSame('ops_radio_worker_prod_readonly', $config['username']);
        $this->assertSame('ops_radio_worker_prod', $config['database']);
    }

    public function test_or_primary_connection_uses_env_credentials(): void
    {
        $config = Config::get('database.connections.or_primary');

        $this->assertNotSame('root', $config['username']);
        $this->assertNotSame('laravel', $config['database']);
        $this->assertSame('ops_radio_prod_readonly', $config['username']);
        $this->assertSame('ops_radio_prod', $config['database']);
    }

    private function mockTokenValidator(?callable $callback = null): void
    {
        $mock = Mockery::mock(OrApiTokenValidator::class);
        $mock->shouldReceive('isValid')
            ->andReturnUsing($callback ?? static fn () => true);

        $this->app->instance(OrApiTokenValidator::class, $mock);
    }

    private function authorizedHeaders(): array
    {
        return [
            'Authorization' => 'Bearer example-token',
        ];
    }
}
