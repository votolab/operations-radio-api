<?php

namespace Tests\Feature;

use App\Services\OrApiTokenValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\TestCase;

class CallsEndpointTest extends TestCase
{
    use RefreshDatabase;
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
        $this->mockTokenValidator(static fn (string $token): ?object => null);

        $response = $this->withHeaders($this->authorizedHeaders())
            ->getJson('/or/v1/calls?collection=demo');

        $response->assertStatus(401)
            ->assertJsonFragment(['error' => 'unauthorized']);
    }

    public function test_activity_log_records_denied_requests(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.25'])
            ->withHeaders([
                'User-Agent' => 'phpunit-denied-agent',
            ])
            ->getJson('/or/v1/calls');

        $this->assertDatabaseHas('activity_logs', [
            'endpoint' => 'GET /or/v1/calls',
            'status' => 'denied',
            'email' => null,
            'name' => null,
            'ip_address' => '192.0.2.25',
            'user_agent' => 'phpunit-denied-agent',
        ]);
    }

    public function test_activity_log_records_invalid_requests_with_user_context(): void
    {
        $this->withHeaders(array_merge($this->authorizedHeaders(), [
            'X-Forwarded-For' => '203.0.113.10, 10.0.0.1',
            'User-Agent' => 'phpunit-invalid-agent',
        ]))
            ->withServerVariables(['REMOTE_ADDR' => '192.0.2.10'])
            ->getJson('/or/v1/calls');

        $this->assertDatabaseHas('activity_logs', [
            'endpoint' => 'GET /or/v1/calls',
            'status' => 'invalid',
            'email' => 'api@example.com',
            'name' => 'Api User',
            'ip_address' => '203.0.113.10',
            'user_agent' => 'phpunit-invalid-agent',
        ]);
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

    public function test_call_audio_requires_bearer_token(): void
    {
        $response = $this->get('/or/v1/calls/123/audio');

        $response->assertStatus(401)
            ->assertJsonFragment(['error' => 'unauthorized']);
    }

    public function test_call_audio_rejects_non_numeric_ids(): void
    {
        $response = $this->withHeaders($this->authorizedHeaders())
            ->getJson('/or/v1/calls/abc/audio');

        $response->assertStatus(404)
            ->assertJson(['error' => 'not found']);
    }

    public function test_call_audio_returns_not_found_when_audio_row_missing(): void
    {
        [$mediaRoot, $originalMediaRoot] = $this->useTemporaryMediaRoot();

        try {
            $callId = 4321;
            $this->mockAudioLookup($callId, null);

            $response = $this->withHeaders($this->authorizedHeaders())
                ->getJson("/or/v1/calls/{$callId}/audio");

            $response->assertStatus(404)
                ->assertJson(['error' => 'not found']);
        } finally {
            $this->restoreMediaRoot($originalMediaRoot);
            $this->deleteDirectory($mediaRoot);
        }
    }

    public function test_call_audio_streams_file_when_present(): void
    {
        [$mediaRoot, $originalMediaRoot] = $this->useTemporaryMediaRoot();

        try {
            $callId = 6789;
            $relativePath = 'channels/sfd/audio-6789.wav';
            $this->createMediaFile($mediaRoot, $relativePath, 'fake-audio');

            $this->mockAudioLookup($callId, (object) [
                'id' => $callId,
                'storage_path' => $relativePath,
            ]);

            $response = $this->withHeaders($this->authorizedHeaders())
                ->get("/or/v1/calls/{$callId}/audio");

            $response->assertOk();
            $disposition = $response->headers->get('content-disposition');
            $this->assertNotNull($disposition);
            $this->assertStringContainsString('audio-6789.wav', $disposition);
        } finally {
            $this->restoreMediaRoot($originalMediaRoot);
            $this->deleteDirectory($mediaRoot);
        }
    }

    private function mockAudioLookup(int $callId, ?object $result): void
    {
        DB::shouldReceive('reconnect')
            ->with('or_worker')
            ->andReturnNull();

        $connectionMock = Mockery::mock();
        $builderMock = Mockery::mock();

        DB::shouldReceive('connection')
            ->with('or_worker')
            ->andReturn($connectionMock);

        $connectionMock->shouldReceive('table')
            ->with('audio')
            ->andReturn($builderMock);

        $builderMock->shouldReceive('select')
            ->with(['id', 'storage_path'])
            ->andReturn($builderMock);

        $builderMock->shouldReceive('whereNull')
            ->with('archived_at')
            ->andReturn($builderMock);

        $builderMock->shouldReceive('where')
            ->with('id', $callId)
            ->andReturn($builderMock);

        $builderMock->shouldReceive('first')
            ->andReturn($result);
    }

    private function useTemporaryMediaRoot(): array
    {
        $mediaRoot = storage_path('framework/testing-media/'.uniqid('media_', true));

        if (! is_dir($mediaRoot) && ! mkdir($mediaRoot, 0777, true) && ! is_dir($mediaRoot)) {
            $this->fail('Unable to create temporary media root.');
        }

        $original = config('media.root');
        config(['media.root' => $mediaRoot]);

        return [$mediaRoot, $original];
    }

    private function restoreMediaRoot(?string $original): void
    {
        config(['media.root' => $original]);
    }

    private function createMediaFile(string $mediaRoot, string $relativePath, string $contents): string
    {
        $absolutePath = rtrim($mediaRoot, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.ltrim($relativePath, DIRECTORY_SEPARATOR);
        $directory = dirname($absolutePath);

        if (! is_dir($directory) && ! mkdir($directory, 0777, true) && ! is_dir($directory)) {
            $this->fail('Unable to create directory for audio fixture.');
        }

        file_put_contents($absolutePath, $contents);

        return $absolutePath;
    }

    private function deleteDirectory(string $directory): void
    {
        if (! is_dir($directory)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($iterator as $item) {
            if ($item->isDir()) {
                rmdir($item->getPathname());
            } else {
                unlink($item->getPathname());
            }
        }

        rmdir($directory);
    }

    /**
     * @param (callable(string $token): ?object)|null $resolver
     */
    private function mockTokenValidator(?callable $resolver = null): void
    {
        $resolver ??= static fn (string $token): ?object => (object) [
            'user_id' => 1,
            'email' => 'api@example.com',
            'name' => 'Api User',
        ];

        $mock = Mockery::mock(OrApiTokenValidator::class);
        $mock->shouldReceive('resolveUser')
            ->andReturnUsing(static fn (string $token) => $resolver($token));

        $mock->shouldReceive('isValid')
            ->andReturnUsing(static fn (string $token) => $resolver($token) !== null);

        $this->app->instance(OrApiTokenValidator::class, $mock);
    }

    private function authorizedHeaders(): array
    {
        return [
            'Authorization' => 'Bearer example-token',
        ];
    }
}
