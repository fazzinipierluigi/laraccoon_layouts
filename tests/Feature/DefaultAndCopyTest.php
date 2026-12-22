<?php

namespace Fazzinipierluigi\LaraccoonLayouts\Tests\Feature;

use Fazzinipierluigi\LaraccoonLayouts\Models\DatagridLayout;
use Fazzinipierluigi\LaraccoonLayouts\Tests\TestCase;
use Illuminate\Contracts\Auth\Authenticatable;

class DefaultAndCopyTest extends TestCase
{
    private function layout(Authenticatable $owner, array $attributes = []): DatagridLayout
    {
        return DatagridLayout::create(array_merge([
            'user_id' => $owner->getAuthIdentifier(),
            'page_key' => 'page',
            'name' => 'X',
            'layout_data' => ['columns' => [['id' => 'a']]],
            'is_public' => false,
            'is_default' => false,
        ], $attributes));
    }

    private function defaults(Authenticatable $owner, string $pageKey = 'page'): array
    {
        return DatagridLayout::where('user_id', $owner->getAuthIdentifier())
            ->where('page_key', $pageKey)
            ->where('is_default', true)
            ->pluck('id')
            ->all();
    }

    private function copyName(int $id): string
    {
        return $this->postJson("/raccoon-layouts/{$id}/copy", [], $this->v2())
            ->assertCreated()
            ->json('name');
    }

    public function test_set_default_leaves_single_default(): void
    {
        $me = $this->user();
        $other = $this->user();
        $layouts = [$this->layout($me), $this->layout($me), $this->layout($me)];
        $otherKey = $this->layout($me, ['page_key' => 'other', 'is_default' => true]);
        $otherUser = $this->layout($other, ['is_default' => true]);

        $this->actingAs($me);
        foreach ($layouts as $layout) {
            $this->postJson("/raccoon-layouts/{$layout->id}/default")
                ->assertOk()
                ->assertJsonPath('id', $layout->id)
                ->assertJsonPath('is_default', true);

            $this->assertSame([$layout->id], $this->defaults($me));
        }

        $this->assertSame([$otherKey->id], $this->defaults($me, 'other'));
        $this->assertSame([$otherUser->id], $this->defaults($other));
    }

    public function test_set_default_on_current_default_is_idempotent(): void
    {
        $me = $this->user();
        $layout = $this->layout($me, ['is_default' => true]);

        $this->actingAs($me)
            ->postJson("/raccoon-layouts/{$layout->id}/default")
            ->assertOk()
            ->assertJsonPath('is_default', true);

        $this->assertSame([$layout->id], $this->defaults($me));
    }

    public function test_v2_copy_generates_unique_names(): void
    {
        config(['raccoon_layouts.locale' => 'it']);
        $me = $this->user();
        $layout = $this->layout($me);
        // Names taken by another user or under another key do not count.
        $this->layout($this->user(), ['name' => 'Copia di X']);
        $this->layout($me, ['name' => 'Copia di X', 'page_key' => 'other']);

        $this->actingAs($me);
        $this->assertSame('Copia di X', $this->copyName($layout->id));
        $this->assertSame('Copia di X (2)', $this->copyName($layout->id));
        $this->assertSame('Copia di X (3)', $this->copyName($layout->id));
    }

    public function test_v2_copy_english_default(): void
    {
        $me = $this->user();
        $layout = $this->layout($me);

        $this->actingAs($me);
        $this->assertSame('Copy of X', $this->copyName($layout->id));
    }

    public function test_v2_copy_of_long_name_stays_within_column_limit(): void
    {
        $me = $this->user();
        $layout = $this->layout($me, ['name' => str_repeat('è', 255)]);

        $this->actingAs($me);
        $first = $this->copyName($layout->id);
        $second = $this->copyName($layout->id);

        $this->assertSame(255, mb_strlen($first));
        $this->assertSame(255, mb_strlen($second));
        $this->assertStringEndsWith(' (2)', $second);
    }
}
