<?php

namespace Fazzinipierluigi\LaraccoonLayouts\Tests\Feature;

use Fazzinipierluigi\LaraccoonLayouts\Models\DatagridLayout;
use Fazzinipierluigi\LaraccoonLayouts\RaccoonLayoutsServiceProvider;
use Fazzinipierluigi\LaraccoonLayouts\Tests\TestCase;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;

class UniqueIndexesMigrationTest extends TestCase
{
    private int $userId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->userId = $this->user()->getAuthIdentifier();
    }

    /**
     * Re-running the 1.0.x install steps (vendor:publish --tag=raccoon-layouts-migrations) must not bring the optional migration.
     */
    public function test_migrations_tag_publishes_only_the_create_migration(): void
    {
        $paths = ServiceProvider::pathsToPublish(RaccoonLayoutsServiceProvider::class, 'raccoon-layouts-migrations');

        $this->assertCount(1, $paths);
        $source = array_key_first($paths);
        $this->assertFileExists($source);
        $this->assertSame('2024_01_01_000000_create_raccoon_layouts_table.php', basename($source));
        $this->assertSame(
            str_replace('\\', '/', database_path('migrations/2024_01_01_000000_create_raccoon_layouts_table.php')),
            str_replace('\\', '/', $paths[$source])
        );
    }

    public function test_unique_indexes_tag_publishes_only_the_optional_migration(): void
    {
        $paths = ServiceProvider::pathsToPublish(RaccoonLayoutsServiceProvider::class, 'raccoon-layouts-unique-indexes');

        $this->assertCount(1, $paths);
        $source = array_key_first($paths);
        $this->assertFileExists($source);
        $this->assertSame('2024_06_01_000000_add_unique_indexes_to_datagrid_layouts.php', basename($source));
        $this->assertStringContainsString('/database/migrations/optional/', str_replace('\\', '/', $source));
        $this->assertSame(
            str_replace('\\', '/', database_path('migrations/2024_06_01_000000_add_unique_indexes_to_datagrid_layouts.php')),
            str_replace('\\', '/', $paths[$source])
        );
    }

    public function test_migration_dedups_and_adds_indexes(): void
    {
        $first = $this->insert('A');
        $second = $this->insert('A');
        $taken = $this->insert('A (2)');
        $third = $this->insert('A');
        $otherKey = $this->insert('A', ['page_key' => 'other']);

        $newest = $this->insert('D1', ['is_default' => true, 'updated_at' => '2026-02-01 00:00:00']);
        $older = $this->insert('D2', ['is_default' => true, 'updated_at' => '2026-01-01 00:00:00']);
        $undated = $this->insert('D3', ['is_default' => true, 'updated_at' => null]);

        $this->migration()->up();

        $this->assertSame('A', $this->value($first, 'name'));
        $this->assertSame('A (3)', $this->value($second, 'name'));
        $this->assertSame('A (2)', $this->value($taken, 'name'));
        $this->assertSame('A (4)', $this->value($third, 'name'));
        $this->assertSame('A', $this->value($otherKey, 'name'));

        $this->assertSame(
            [$newest],
            DB::table('datagrid_layouts')->where('is_default', true)->pluck('id')->map(fn ($id) => (int) $id)->all()
        );
        $this->assertSame('2026-01-01 00:00:00', $this->value($older, 'updated_at'));
        $this->assertNull($this->value($undated, 'updated_at'));

        $this->assertRejected(fn () => $this->insert('A'));
        $this->assertRejected(fn () => $this->insert('E', ['is_default' => true]));

        // Non default rows of the same key never collide, nor do defaults of other keys.
        $this->insert('F');
        $this->insert('G');
        $this->insert('H', ['page_key' => 'other', 'is_default' => true]);

        $this->assertArrayNotHasKey('default_marker', DatagridLayout::findOrFail($newest)->toArray());
    }

    public function test_default_dedup_breaks_ties_by_id(): void
    {
        $this->insert('one', ['is_default' => true]);
        $last = $this->insert('two', ['is_default' => true]);

        $this->migration()->up();

        $this->assertEquals([$last], DB::table('datagrid_layouts')->where('is_default', true)->pluck('id')->all());
    }

    public function test_renamed_duplicates_fit_the_name_column(): void
    {
        $long = str_repeat('é', 255);
        $this->insert($long);
        $second = $this->insert($long);

        $this->migration()->up();

        $this->assertSame(str_repeat('é', 251) . ' (2)', $this->value($second, 'name'));
    }

    public function test_set_default_works_with_the_unique_indexes(): void
    {
        $old = $this->insert('one', ['is_default' => true]);
        $new = $this->insert('two');
        $this->migration()->up();

        $this->actingAs(\Illuminate\Foundation\Auth\User::findOrFail($this->userId))
            ->postJson(route('raccoon-layouts.default', $new))
            ->assertOk()
            ->assertJsonMissingPath('default_marker');

        $this->assertFalse((bool) $this->value($old, 'is_default'));
        $this->assertTrue((bool) $this->value($new, 'is_default'));
    }

    public function test_migration_down(): void
    {
        $migration = $this->migration();
        $migration->up();
        $migration->down();

        $this->assertFalse(Schema::hasColumn('datagrid_layouts', 'default_marker'));

        $this->insert('A', ['is_default' => true]);
        $this->insert('A', ['is_default' => true]);
        $this->assertSame(2, DB::table('datagrid_layouts')->count());
    }

    public function test_migration_can_be_run_again_and_down_without_up(): void
    {
        $migration = $this->migration();
        $migration->down();
        $migration->up();
        $migration->up();

        $this->insert('A');
        $this->assertRejected(fn () => $this->insert('A'));
    }

    private function migration(): object
    {
        return require __DIR__ . '/../../database/migrations/optional/2024_06_01_000000_add_unique_indexes_to_datagrid_layouts.php';
    }

    private function insert(string $name, array $attributes = []): int
    {
        return DB::table('datagrid_layouts')->insertGetId(array_merge([
            'user_id' => $this->userId,
            'page_key' => 'key',
            'name' => $name,
            'layout_data' => '{}',
            'is_public' => false,
            'is_default' => false,
            'created_at' => '2026-01-01 00:00:00',
            'updated_at' => '2026-01-01 00:00:00',
        ], $attributes));
    }

    private function value(int $id, string $column): mixed
    {
        return DB::table('datagrid_layouts')->where('id', $id)->value($column);
    }

    private function assertRejected(callable $insert): void
    {
        try {
            $insert();
        } catch (QueryException) {
            $this->addToAssertionCount(1);

            return;
        }

        $this->fail('The duplicate row was accepted.');
    }
}
