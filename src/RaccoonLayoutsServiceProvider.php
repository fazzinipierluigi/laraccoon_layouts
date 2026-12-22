<?php

namespace Fazzinipierluigi\LaraccoonLayouts;

use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class RaccoonLayoutsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/raccoon_layouts.php', 'raccoon_layouts');
    }

    public function boot(): void
    {
        $this->loadViewsFrom(__DIR__ . '/../resources/views', 'raccoon-layouts');
        $this->loadTranslationsFrom(__DIR__ . '/../lang', 'raccoon-layouts');

        $this->registerRoutes();
        $this->registerDirectives();
        $this->registerPublishes();
    }

    private function registerRoutes(): void
    {
        if (! config('raccoon_layouts.register_routes')) {
            return;
        }

        Route::middleware(config('raccoon_layouts.middleware'))
            ->prefix(config('raccoon_layouts.route_prefix'))
            ->group(fn () => RaccoonLayouts::routes(['prefix' => '']));
    }

    private function registerDirectives(): void
    {
        Blade::directive('raccoonLayoutsScripts', function () {
            return "<?php echo view('raccoon-layouts::scripts')->render(); ?>";
        });

        Blade::directive('raccoonLayoutsDropdown', function ($expression) {
            $expression = $expression ?: '[]';

            // Legacy markup without "key", the view bound by attach() with "key" (see RaccoonLayouts::renderDropdown).
            return "<?php echo \\Fazzinipierluigi\\LaraccoonLayouts\\RaccoonLayouts::renderDropdown({$expression}); ?>";
        });
    }

    private function registerPublishes(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__ . '/../config/raccoon_layouts.php' => config_path('raccoon_layouts.php'),
            ], 'raccoon-layouts-config');

            // Same file as 1.0.x: re-running the install steps must not bring anything else.
            $create = '2024_01_01_000000_create_raccoon_layouts_table.php';
            $this->publishes([
                __DIR__ . '/../database/migrations/' . $create => database_path('migrations/' . $create),
            ], 'raccoon-layouts-migrations');

            // Opt-in only: it renames duplicate layouts and clears extra defaults.
            $uniqueIndexes = '2024_06_01_000000_add_unique_indexes_to_datagrid_layouts.php';
            $this->publishes([
                __DIR__ . '/../database/migrations/optional/' . $uniqueIndexes => database_path('migrations/' . $uniqueIndexes),
            ], 'raccoon-layouts-unique-indexes');

            $this->publishes([
                __DIR__ . '/../lang' => lang_path('vendor/raccoon-layouts'),
            ], 'raccoon-layouts-lang');

            // Only the new view: the legacy markup is not published.
            $this->publishes([
                __DIR__ . '/../resources/views/dropdown.blade.php' => resource_path('views/vendor/raccoon-layouts/dropdown.blade.php'),
            ], 'raccoon-layouts-views');
        }
    }
}
