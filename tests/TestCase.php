<?php

namespace Fazzinipierluigi\LaraccoonLayouts\Tests;

use Fazzinipierluigi\LaraccoonLayouts\RaccoonLayoutsServiceProvider;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Str;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [RaccoonLayoutsServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:' . base64_encode(str_repeat('a', 32)));
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]);
        $app['config']->set('raccoon_layouts.user_model', User::class);
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadLaravelMigrations();

        // Only the create-table migration: optional migrations must not auto-load.
        $this->loadMigrationsFrom(
            __DIR__ . '/../database/migrations/2024_01_01_000000_create_raccoon_layouts_table.php'
        );
    }

    protected function user(): Authenticatable
    {
        return User::forceCreate([
            'name' => 'Test User',
            'email' => Str::uuid() . '@example.com',
            'password' => 'secret',
        ]);
    }

    protected function v2(): array
    {
        return ['X-Raccoon-Layouts' => '2', 'Accept' => 'application/json'];
    }

    /**
     * Runs a node script of tests/js with one temporary file per content as arguments;
     * returns [exit code, output]. Skips the test when node is not available.
     */
    protected function runNode(string $script, string ...$contents): array
    {
        $node = (new \Symfony\Component\Process\ExecutableFinder())->find('node');
        if ($node === null) {
            $this->markTestSkipped('node is not available');
        }

        $files = [];
        foreach ($contents as $content) {
            $file = tempnam(sys_get_temp_dir(), 'rl') . '.js';
            file_put_contents($file, $content);
            $files[] = $file;
        }

        try {
            $command = escapeshellarg($node) . ' ' . escapeshellarg(__DIR__ . '/js/' . $script);
            foreach ($files as $file) {
                $command .= ' ' . escapeshellarg($file);
            }
            exec($command . ' 2>&1', $output, $code);
        } finally {
            foreach ($files as $file) {
                @unlink($file);
            }
        }

        return [$code, implode("\n", $output)];
    }
}
