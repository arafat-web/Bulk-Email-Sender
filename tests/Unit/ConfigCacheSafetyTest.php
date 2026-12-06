<?php

namespace Tests\Unit;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

class ConfigCacheSafetyTest extends TestCase
{
    public function test_app_directory_contains_no_direct_env_calls(): void
    {
        $appDir = base_path('app');
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($appDir));
        $violations = [];

        foreach ($iterator as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $contents = file_get_contents($file->getPathname());
            if (preg_match('/\benv\s*\(/', $contents)) {
                $violations[] = str_replace(base_path().DIRECTORY_SEPARATOR, '', $file->getPathname());
            }
        }

        $this->assertSame([], $violations, 'Direct env() calls break when php artisan config:cache is enabled: '.implode(', ', $violations));
    }
}
