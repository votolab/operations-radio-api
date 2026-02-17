<?php

namespace Tests\Unit;

use App\Http\Controllers\CallController;
use ReflectionClass;
use Tests\TestCase;

class MediaRootResolutionTest extends TestCase
{
    public function test_resolve_media_root_reads_config_value(): void
    {
        $testRoot = storage_path('framework/testing-media/media-root-config');

        if (! is_dir($testRoot) && ! mkdir($testRoot, 0777, true) && ! is_dir($testRoot)) {
            $this->fail('Unable to create test media root directory.');
        }

        $this->withMediaRootConfig($testRoot, function () use ($testRoot) {
            $this->assertSame(realpath($testRoot), $this->invokeResolveMediaRoot());
        });
    }

    public function test_resolve_media_root_returns_null_when_config_empty(): void
    {
        $this->withMediaRootConfig(null, function () {
            $this->assertNull($this->invokeResolveMediaRoot());
        });
    }

    private function withMediaRootConfig(?string $value, callable $callback): void
    {
        $original = config('media.root');

        config(['media.root' => $value]);

        try {
            $callback();
        } finally {
            config(['media.root' => $original]);
        }
    }

    private function invokeResolveMediaRoot(): ?string
    {
        $controller = new CallController();
        $reflection = new ReflectionClass($controller);
        $method = $reflection->getMethod('resolveMediaRoot');
        $method->setAccessible(true);

        return $method->invoke($controller);
    }
}
