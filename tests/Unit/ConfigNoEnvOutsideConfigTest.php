<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

class ConfigNoEnvOutsideConfigTest extends TestCase
{
    public function test_no_env_calls_exist_in_app_directory(): void
    {
        $appDir = dirname(__DIR__, 2).DIRECTORY_SEPARATOR.'app';
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($appDir));
        $violations = [];

        foreach ($iterator as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $contents = file_get_contents($file->getPathname());
            if ($contents !== false && preg_match('/(?<![a-zA-Z0-9_>])env\s*\(/', $contents) === 1) {
                $violations[] = str_replace($appDir.DIRECTORY_SEPARATOR, 'app/', $file->getPathname());
            }
        }

        $this->assertSame([], $violations, 'Direct env() calls break config:cache: '.implode(', ', $violations));
    }
}
