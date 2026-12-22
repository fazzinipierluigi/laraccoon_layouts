<?php

namespace Fazzinipierluigi\LaraccoonLayouts\Tests\Feature;

use Fazzinipierluigi\LaraccoonLayouts\Models\DatagridLayout;
use Fazzinipierluigi\LaraccoonLayouts\Tests\TestCase;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Legacy requests skip the name check: once the optional unique indexes exist,
 * the database rejects duplicates and the client must get a 422, not a 500.
 */
class UniqueViolationTest extends TestCase
{
    private Authenticatable $me;

    protected function setUp(): void
    {
        parent::setUp();

        $this->me = $this->user();
        $this->actingAs($this->me);
    }

    private function migrate(): void
    {
        (require __DIR__ . '/../../database/migrations/optional/2024_06_01_000000_add_unique_indexes_to_datagrid_layouts.php')->up();
    }

    private function layout(string $name, array $attributes = []): DatagridLayout
    {
        return DatagridLayout::create(array_merge([
            'user_id' => $this->me->getAuthIdentifier(),
            'page_key' => 'page',
            'name' => $name,
            'layout_data' => ['foo' => 1],
            'is_public' => false,
            'is_default' => false,
        ], $attributes));
    }

    private function assertUniqueError($response): void
    {
        $message = trans('validation.unique', ['attribute' => 'name']);

        $response->assertStatus(422)
            ->assertExactJson(['message' => $message, 'errors' => ['name' => [$message]]]);
    }

    public function test_legacy_duplicate_store_is_a_422(): void
    {
        $this->migrate();
        $payload = ['name' => 'Same', 'page_key' => 'page', 'layout_data' => ['foo' => 1]];

        $this->postJson('/raccoon-layouts/store', $payload)->assertCreated();
        $this->assertUniqueError($this->postJson('/raccoon-layouts/store', $payload));

        $this->assertSame(1, DatagridLayout::where('name', 'Same')->count());
    }

    public function test_legacy_rename_to_duplicate_is_a_422(): void
    {
        $this->migrate();
        $this->layout('A');
        $b = $this->layout('B');

        $this->assertUniqueError($this->putJson("/raccoon-layouts/{$b->id}", ['name' => 'A']));

        $this->assertSame('B', $b->refresh()->name);
    }

    public function test_legacy_copy_twice_gets_a_suffix(): void
    {
        $this->migrate();
        $layout = $this->layout('X');

        $this->postJson("/raccoon-layouts/{$layout->id}/copy")->assertCreated()->assertJsonPath('name', 'Copia di X');
        $this->postJson("/raccoon-layouts/{$layout->id}/copy")->assertCreated()->assertJsonPath('name', 'Copia di X (2)');
    }

    public function test_without_the_migration_legacy_duplicates_are_allowed(): void
    {
        $payload = ['name' => 'Same', 'page_key' => 'page', 'layout_data' => ['foo' => 1]];
        $this->postJson('/raccoon-layouts/store', $payload)->assertCreated();
        $this->postJson('/raccoon-layouts/store', $payload)->assertCreated();

        $b = $this->layout('B');
        $this->putJson("/raccoon-layouts/{$b->id}", ['name' => 'Same'])->assertOk();

        $layout = $this->layout('X');
        $this->postJson("/raccoon-layouts/{$layout->id}/copy")->assertCreated()->assertJsonPath('name', 'Copia di X');
        $this->postJson("/raccoon-layouts/{$layout->id}/copy")->assertCreated()->assertJsonPath('name', 'Copia di X');

        $this->assertSame(3, DatagridLayout::where('name', 'Same')->count());
    }
}
