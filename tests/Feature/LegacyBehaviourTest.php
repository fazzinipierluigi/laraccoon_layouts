<?php

namespace Fazzinipierluigi\LaraccoonLayouts\Tests\Feature;

use Fazzinipierluigi\LaraccoonLayouts\Models\DatagridLayout;
use Fazzinipierluigi\LaraccoonLayouts\Tests\TestCase;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Characterization tests: they freeze the observable behaviour of 1.0.x.
 */
class LegacyBehaviourTest extends TestCase
{
    private function layout(Authenticatable $owner, array $attributes = []): DatagridLayout
    {
        return DatagridLayout::create(array_merge([
            'user_id' => $owner->getAuthIdentifier(),
            'page_key' => 'page',
            'name' => 'X',
            'layout_data' => ['foo' => 1],
            'is_public' => false,
            'is_default' => false,
        ], $attributes));
    }

    public function test_index_returns_own_and_public_layouts_as_bare_array(): void
    {
        $me = $this->user();
        $other = $this->user();
        $mine = $this->layout($me, ['name' => 'A mine']);
        $public = $this->layout($other, ['name' => 'B public', 'is_public' => true]);
        $this->layout($other, ['name' => 'C private']);

        $response = $this->actingAs($me)->getJson('/raccoon-layouts/page/page');

        $response->assertOk()->assertJsonCount(2);
        $this->assertTrue(array_is_list($response->json()));
        $this->assertSame([$mine->id, $public->id], array_column($response->json(), 'id'));
        $response->assertJsonStructure([
            '*' => ['id', 'user_id', 'name', 'layout_data', 'is_public', 'is_default'],
        ]);
    }

    public function test_store_accepts_any_array_and_duplicate_names(): void
    {
        $payload = ['name' => 'Same', 'page_key' => 'a b/c', 'layout_data' => ['foo' => 1]];

        $this->actingAs($this->user());
        $this->postJson('/raccoon-layouts/store', $payload)->assertCreated();
        $this->postJson('/raccoon-layouts/store', $payload)->assertCreated();

        $layouts = DatagridLayout::where('name', 'Same')->get();
        $this->assertCount(2, $layouts);
        foreach ($layouts as $layout) {
            $this->assertSame(['foo' => 1], $layout->layout_data);
            $this->assertSame('a b/c', $layout->page_key);
        }
    }

    public function test_only_owner_can_update_delete_set_default(): void
    {
        $owner = $this->user();
        $layout = $this->layout($owner, ['is_public' => true]);

        $this->actingAs($this->user());
        $this->putJson("/raccoon-layouts/{$layout->id}", ['name' => 'Hacked'])->assertNotFound();
        $this->deleteJson("/raccoon-layouts/{$layout->id}")->assertNotFound();
        $this->postJson("/raccoon-layouts/{$layout->id}/default")->assertNotFound();

        $layout->refresh();
        $this->assertSame('X', $layout->name);
        $this->assertFalse($layout->is_default);
    }

    public function test_copy_uses_italian_prefix(): void
    {
        $layout = $this->layout($this->user(), ['is_public' => true]);

        $this->actingAs($this->user())
            ->postJson("/raccoon-layouts/{$layout->id}/copy")
            ->assertCreated()
            ->assertJsonPath('name', 'Copia di X')
            ->assertJsonPath('is_public', false);
    }

    public function test_set_default_unsets_others(): void
    {
        $me = $this->user();
        $first = $this->layout($me, ['is_default' => true]);
        $second = $this->layout($me);

        $this->actingAs($me)
            ->postJson("/raccoon-layouts/{$second->id}/default")
            ->assertOk();

        $this->assertFalse($first->refresh()->is_default);
        $this->assertTrue($second->refresh()->is_default);
    }

    public function test_owner_can_update_layout(): void
    {
        $owner = $this->user();
        $layout = $this->layout($owner);

        $this->actingAs($owner)
            ->putJson("/raccoon-layouts/{$layout->id}", ['name' => 'Renamed'])
            ->assertOk()
            ->assertJsonPath('id', $layout->id)
            ->assertJsonPath('name', 'Renamed');

        $this->assertSame('Renamed', $layout->refresh()->name);
    }

    public function test_owner_can_delete_layout(): void
    {
        $owner = $this->user();
        $layout = $this->layout($owner);

        $response = $this->actingAs($owner)->deleteJson("/raccoon-layouts/{$layout->id}");

        $response->assertOk();
        $this->assertSame('{"message":"Deleted"}', $response->getContent());
        $this->assertNull(DatagridLayout::find($layout->id));
    }
}
