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
}
