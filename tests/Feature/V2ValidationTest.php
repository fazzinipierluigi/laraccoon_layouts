<?php

namespace Fazzinipierluigi\LaraccoonLayouts\Tests\Feature;

use Fazzinipierluigi\LaraccoonLayouts\Models\DatagridLayout;
use Fazzinipierluigi\LaraccoonLayouts\Tests\TestCase;
use Fazzinipierluigi\LaraccoonLayouts\Validation\LayoutDataRules;
use Illuminate\Testing\TestResponse;

class V2ValidationTest extends TestCase
{
    private const LAYOUT = ['columns' => [['id' => 'a']]];

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs($this->user());
    }

    private function store(array $payload = []): TestResponse
    {
        return $this->postJson('/raccoon-layouts/store', array_merge([
            'name' => 'Mine',
            'page_key' => 'page',
            'layout_data' => self::LAYOUT,
        ], $payload), $this->v2());
    }

    public function test_store_rejects_bad_structure(): void
    {
        $this->store(['layout_data' => ['columns' => [['hidden' => true]]]])
            ->assertStatus(422)
            ->assertJsonValidationErrors('layout_data.columns.0.id');

        $this->store(['layout_data' => self::LAYOUT + ['sort' => [['columnId' => 'a', 'dir' => 'up']]]])
            ->assertStatus(422)
            ->assertJsonValidationErrors('layout_data.sort.0.dir');

        $this->store(['layout_data' => ['columns' => ['a']]])
            ->assertStatus(422)
            ->assertJsonValidationErrors('layout_data.columns.0');

        $this->assertSame(0, DatagridLayout::count());
    }

    public function test_store_keeps_every_known_key(): void
    {
        $data = [
            'columns' => [['id' => 'a', 'hidden' => true, 'width' => 120.5, 'pinned' => 'left'], ['id' => 'b', 'pinned' => null]],
            'sort' => [['columnId' => 'a', 'dir' => 'DESC']],
            'filters' => [
                ['columnId' => 'a', 'value' => ['x', 'y'], 'sign' => 'in'],
                ['columnId' => 'b', 'value' => null, 'sign' => '!=='],
            ],
            'pagination' => ['page' => 2, 'pageSize' => 50],
            'rowGroups' => [],
        ];

        $this->store(['layout_data' => $data])->assertCreated();

        $this->assertSame($data, DatagridLayout::sole()->layout_data);
    }

    public function test_store_rejects_oversized_layout(): void
    {
        config(['raccoon_layouts.max_layout_bytes' => 100]);

        $this->store(['layout_data' => ['columns' => array_fill(0, 10, ['id' => 'column-name'])]])
            ->assertStatus(422)
            ->assertJsonValidationErrors('layout_data');
    }

    public function test_store_discards_unknown_keys(): void
    {
        $this->store(['layout_data' => ['columns' => [['id' => 'a', 'x' => 1]], 'evil' => 1]])
            ->assertCreated();

        $this->assertSame(self::LAYOUT, DatagridLayout::sole()->layout_data);
    }

    public function test_update_validates_and_discards_unknown_keys(): void
    {
        $id = $this->store()->json('id');

        $this->putJson("/raccoon-layouts/{$id}", ['layout_data' => ['evil' => 1]], $this->v2())
            ->assertStatus(422)
            ->assertJsonValidationErrors('layout_data.columns');

        $this->putJson("/raccoon-layouts/{$id}", ['layout_data' => ['columns' => [['id' => 'b', 'x' => 1]]]], $this->v2())
            ->assertOk();

        $this->assertSame(['columns' => [['id' => 'b']]], DatagridLayout::sole()->layout_data);
    }

    public function test_name_unique_per_user_and_key(): void
    {
        $id = $this->store()->assertCreated()->json('id');

        $this->store()->assertStatus(422)->assertJsonValidationErrors('name');
        $this->store(['name' => '  Mine  '])->assertStatus(422)->assertJsonValidationErrors('name');
        $this->store(['page_key' => 'other'])->assertCreated();

        $this->putJson("/raccoon-layouts/{$id}", ['name' => 'Mine'], $this->v2())->assertOk();

        $second = $this->store(['name' => 'Second'])->assertCreated()->json('id');
        $this->putJson("/raccoon-layouts/{$second}", ['name' => 'Mine'], $this->v2())
            ->assertStatus(422)
            ->assertJsonValidationErrors('name');

        $this->actingAs($this->user());
        $this->store()->assertCreated();
    }

    /**
     * Before Laravel 10, Rule::unique()->where() read string values "NULL", "NOT_NULL" and "!x" as operators.
     */
    public function test_name_unique_with_operator_like_key(): void
    {
        $this->store(['page_key' => 'NULL'])->assertCreated();
        $this->store(['page_key' => 'NULL'])->assertStatus(422)->assertJsonValidationErrors('name');
        $this->store(['page_key' => 'NOT_NULL'])->assertCreated();
    }

    public function test_lists_must_be_lists(): void
    {
        $this->store(['layout_data' => ['columns' => ['x' => ['id' => 'a']]]])
            ->assertStatus(422)
            ->assertJsonValidationErrors('layout_data.columns');

        foreach (['sort' => ['columnId' => 'a', 'dir' => 'ASC'], 'filters' => ['columnId' => 'a', 'sign' => '='], 'rowGroups' => 'a'] as $key => $item) {
            $this->store(['layout_data' => self::LAYOUT + [$key => ['x' => $item]]])
                ->assertStatus(422)
                ->assertJsonValidationErrors("layout_data.{$key}");
        }

        $this->assertSame(0, DatagridLayout::count());
    }

    public function test_key_regex(): void
    {
        $this->store(['page_key' => 'a b'])->assertStatus(422)->assertJsonValidationErrors('page_key');
        // Not through the store body: the TrimStrings middleware would drop the newline.
        $this->assertDoesNotMatchRegularExpression(LayoutDataRules::KEY_REGEX, "k\n");
        $this->getJson('/raccoon-layouts/page/k%0A', $this->v2())
            ->assertStatus(422)
            ->assertJsonValidationErrors('page_key');
        $this->store(['page_key' => 'clienti.esposizioni'])->assertCreated();

        $this->getJson('/raccoon-layouts/page/a%20b', $this->v2())
            ->assertStatus(422)
            ->assertJsonValidationErrors('page_key');
    }

    public function test_index_v2_shape(): void
    {
        $this->store()->assertCreated()->assertJsonPath('is_owner', true);

        $this->getJson('/raccoon-layouts/page/page', $this->v2())
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Mine')
            ->assertJsonPath('data.0.is_owner', true)
            ->assertJsonPath('meta', ['can_publish' => true]);
    }

    public function test_is_owner_false_for_other_users_public_layout(): void
    {
        $this->store(['is_public' => true])->assertCreated();

        $this->actingAs($this->user());

        $this->getJson('/raccoon-layouts/page/page', $this->v2())->assertJsonPath('data.0.is_owner', false);
        $this->getJson('/raccoon-layouts/page/page')->assertJsonPath('0.is_owner', false);
    }

    public function test_non_owner_update_is_not_found_before_validation(): void
    {
        $id = $this->store(['is_public' => true])->json('id');

        $this->actingAs($this->user());

        $this->putJson("/raccoon-layouts/{$id}", ['name' => ''], $this->v2())->assertNotFound();
        $this->flushHeaders()->putJson("/raccoon-layouts/{$id}", ['layout_data' => 'x'])->assertNotFound();
    }

    public function test_legacy_requests_unchanged(): void
    {
        $payload = ['name' => 'Same', 'page_key' => 'a b/c', 'layout_data' => ['foo' => 1]];

        $id = $this->postJson('/raccoon-layouts/store', $payload)->assertCreated()->json('id');
        $this->postJson('/raccoon-layouts/store', $payload)->assertCreated();
        $this->putJson("/raccoon-layouts/{$id}", ['layout_data' => ['bar' => 2]])->assertOk();

        $this->assertSame(['bar' => 2], DatagridLayout::findOrFail($id)->layout_data);
    }
}
