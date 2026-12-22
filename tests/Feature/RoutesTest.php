<?php

namespace Fazzinipierluigi\LaraccoonLayouts\Tests\Feature;

use Fazzinipierluigi\LaraccoonLayouts\Http\Controllers\DatagridLayoutController;
use Fazzinipierluigi\LaraccoonLayouts\Http\Controllers\LayoutController;
use Fazzinipierluigi\LaraccoonLayouts\Models\DatagridLayout;
use Fazzinipierluigi\LaraccoonLayouts\RaccoonLayouts;
use Fazzinipierluigi\LaraccoonLayouts\Tests\TestCase;
use Illuminate\Support\Facades\Route;
use Orchestra\Testbench\Attributes\DefineEnvironment;

class RoutesTest extends TestCase
{
    protected function withoutAutoRoutes($app): void
    {
        $app['config']->set('raccoon_layouts.register_routes', false);
    }

    public function test_routes_auto_registered_with_names(): void
    {
        $this->assertTrue(Route::has('raccoon-layouts.index'));
        $this->assertSame('/raccoon-layouts/5/copy', route('raccoon-layouts.copy', ['id' => 5], false));
        $this->assertSame(
            DatagridLayoutController::class . '@copy',
            Route::getRoutes()->getByName('raccoon-layouts.copy')->getActionName()
        );
    }

    public function test_non_numeric_id_does_not_match(): void
    {
        $this->actingAs($this->user())
            ->postJson('/raccoon-layouts/abc/copy')
            ->assertNotFound();
    }

    #[DefineEnvironment('withoutAutoRoutes')]
    public function test_register_routes_false_registers_nothing(): void
    {
        $this->assertFalse(Route::has('raccoon-layouts.index'));
        $this->actingAs($this->user())
            ->getJson('/raccoon-layouts/page/k')
            ->assertNotFound();
    }

    #[DefineEnvironment('withoutAutoRoutes')]
    public function test_routes_inside_app_group(): void
    {
        Route::middleware(['web', 'auth'])
            ->prefix('meridian')
            ->name('meridian.')
            ->group(fn () => RaccoonLayouts::routes());
        Route::getRoutes()->refreshNameLookups();
        Route::getRoutes()->refreshActionLookups();
        config(['raccoon_layouts.route_name_prefix' => 'meridian.raccoon-layouts.']);

        $this->assertSame([
            'index' => '/meridian/raccoon-layouts/page/__KEY__',
            'store' => '/meridian/raccoon-layouts/store',
            'update' => '/meridian/raccoon-layouts/__ID__',
            'destroy' => '/meridian/raccoon-layouts/__ID__',
            'default' => '/meridian/raccoon-layouts/__ID__/default',
            'copy' => '/meridian/raccoon-layouts/__ID__/copy',
        ], RaccoonLayouts::endpoints());

        $this->actingAs($this->user())
            ->getJson('/meridian/raccoon-layouts/page/k')
            ->assertOk();
    }

    #[DefineEnvironment('withoutAutoRoutes')]
    public function test_endpoints_fallback_without_named_routes(): void
    {
        $this->assertSame('/raccoon-layouts/store', RaccoonLayouts::endpoints()['store']);

        config(['raccoon_layouts.route_prefix' => '']);
        $this->assertSame('/store', RaccoonLayouts::endpoints()['store']);
    }

    public function test_is_v2_requires_exact_header(): void
    {
        $request = request()->duplicate();
        $this->assertFalse(RaccoonLayouts::isV2($request));

        $request->headers->set('X-Raccoon-Layouts', '2');
        $this->assertTrue(RaccoonLayouts::isV2($request));
    }

    public function test_legacy_get_by_page_action_still_dispatches(): void
    {
        Route::middleware(['web', 'auth'])->get('/host/layouts/{pageKey}', [LayoutController::class, 'getByPage']);

        $me = $this->user();
        $layout = DatagridLayout::create([
            'user_id' => $me->getAuthIdentifier(),
            'page_key' => 'k',
            'name' => 'Mine',
            'layout_data' => ['foo' => 1],
            'is_public' => false,
            'is_default' => false,
        ]);

        $response = $this->actingAs($me)->getJson('/host/layouts/k');

        $response->assertOk()->assertJsonCount(1)->assertJsonPath('0.id', $layout->id);
        $this->assertSame(
            $this->getJson('/raccoon-layouts/page/k')->getContent(),
            $response->getContent()
        );
    }

    public function test_legacy_layout_controller_class_still_exists(): void
    {
        $this->assertTrue(is_subclass_of(LayoutController::class, DatagridLayoutController::class));
    }
}
