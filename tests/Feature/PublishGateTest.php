<?php

namespace Fazzinipierluigi\LaraccoonLayouts\Tests\Feature;

use Fazzinipierluigi\LaraccoonLayouts\Models\DatagridLayout;
use Fazzinipierluigi\LaraccoonLayouts\Tests\TestCase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Testing\TestResponse;

class PublishGateTest extends TestCase
{
    private const LAYOUT = ['columns' => [['id' => 'a']]];

    private $allowedId = null;

    private $owner;

    protected function setUp(): void
    {
        parent::setUp();

        Gate::define('publish-layouts', fn ($u) => $u->id === $this->allowedId);
        config(['raccoon_layouts.publish_gate' => 'publish-layouts']);

        $this->owner = $this->user();
        $this->actingAs($this->owner);
    }

    private function store(array $payload = []): TestResponse
    {
        return $this->postJson('/raccoon-layouts/store', array_merge([
            'name' => 'Mine',
            'page_key' => 'page',
            'layout_data' => self::LAYOUT,
        ], $payload), $this->v2());
    }

    private function layout(bool $isPublic): DatagridLayout
    {
        return DatagridLayout::create([
            'user_id' => $this->owner->id,
            'page_key' => 'page',
            'name' => 'Existing',
            'layout_data' => self::LAYOUT,
            'is_public' => $isPublic,
            'is_default' => false,
        ]);
    }

    public function test_store_public_forbidden_without_permission(): void
    {
        $this->store(['is_public' => true])->assertForbidden();
        $this->assertSame(0, DatagridLayout::count());

        $this->store(['is_public' => false])->assertCreated();
    }

    public function test_legacy_requests_are_gated_too(): void
    {
        $payload = ['name' => 'Legacy', 'page_key' => 'page', 'layout_data' => ['foo' => 1], 'is_public' => 1];

        $this->postJson('/raccoon-layouts/store', $payload)->assertForbidden();

        $layout = $this->layout(false);
        $this->putJson("/raccoon-layouts/{$layout->id}", ['is_public' => '1'])->assertForbidden();

        $this->assertFalse($layout->fresh()->is_public);
    }

    public function test_update_private_to_public_forbidden(): void
    {
        $layout = $this->layout(false);

        $this->putJson("/raccoon-layouts/{$layout->id}", ['name' => 'Changed', 'is_public' => true], $this->v2())
            ->assertForbidden();
        $this->assertFalse($layout->fresh()->is_public);
        $this->assertSame('Existing', $layout->fresh()->name);

        $this->allowedId = $this->owner->id;

        $this->putJson("/raccoon-layouts/{$layout->id}", ['is_public' => true], $this->v2())->assertOk();
        $this->assertTrue($layout->fresh()->is_public);
    }

    public function test_owner_without_permission_can_manage_already_public_layout(): void
    {
        $id = $this->layout(true)->id;

        $this->putJson("/raccoon-layouts/{$id}", ['name' => 'Renamed', 'is_public' => true], $this->v2())->assertOk();
        $this->putJson("/raccoon-layouts/{$id}", ['layout_data' => ['columns' => [['id' => 'b']]]], $this->v2())->assertOk();
        $this->putJson("/raccoon-layouts/{$id}", ['is_public' => false], $this->v2())->assertOk();
        $this->deleteJson("/raccoon-layouts/{$id}", [], $this->v2())->assertOk();

        $this->assertSame(0, DatagridLayout::count());
    }

    public function test_null_gate_allows_everyone(): void
    {
        config(['raccoon_layouts.publish_gate' => null]);

        $this->store(['is_public' => true])->assertCreated();
        $this->getJson('/raccoon-layouts/page/page', $this->v2())->assertJsonPath('meta.can_publish', true);
    }

    public function test_index_meta_can_publish(): void
    {
        $this->getJson('/raccoon-layouts/page/page', $this->v2())->assertJsonPath('meta.can_publish', false);

        $this->allowedId = $this->owner->id;

        $this->getJson('/raccoon-layouts/page/page', $this->v2())->assertJsonPath('meta.can_publish', true);
    }
}
