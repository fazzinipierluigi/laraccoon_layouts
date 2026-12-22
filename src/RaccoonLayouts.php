<?php

namespace Fazzinipierluigi\LaraccoonLayouts;

use Fazzinipierluigi\LaraccoonLayouts\Http\Controllers\DatagridLayoutController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;

class RaccoonLayouts
{
    /** @var array<string, bool> Whether the app override of the dropdown view is a legacy one, by path. */
    private static array $legacyOverride = [];

    private static bool $warnedLegacyOverride = false;

    /**
     * Register the package routes, without any middleware, inside the current route group.
     *
     * @param array{prefix?: string} $options
     */
    public static function routes(array $options = []): void
    {
        Route::prefix($options['prefix'] ?? 'raccoon-layouts')
            ->name('raccoon-layouts.')
            ->group(function () {
                $controller = DatagridLayoutController::class;

                Route::get('/page/{page_key}', [$controller, 'index'])->name('index');
                Route::post('/store', [$controller, 'store'])->name('store');
                Route::put('/{id}', [$controller, 'update'])->whereNumber('id')->name('update');
                Route::delete('/{id}', [$controller, 'destroy'])->whereNumber('id')->name('destroy');
                Route::post('/{id}/default', [$controller, 'setDefault'])->whereNumber('id')->name('default');
                Route::post('/{id}/copy', [$controller, 'copy'])->whereNumber('id')->name('copy');
            });
    }

    /**
     * Root-relative endpoint URLs, with __KEY__ and __ID__ as placeholders.
     *
     * @return array<string, string>
     */
    public static function endpoints(): array
    {
        $endpoints = [
            'index' => [['page_key' => '__KEY__'], 'page/__KEY__'],
            'store' => [[], 'store'],
            'update' => [['id' => '__ID__'], '__ID__'],
            'destroy' => [['id' => '__ID__'], '__ID__'],
            'default' => [['id' => '__ID__'], '__ID__/default'],
            'copy' => [['id' => '__ID__'], '__ID__/copy'],
        ];

        $namePrefix = config('raccoon_layouts.route_name_prefix');
        $base = rtrim('/' . trim(config('raccoon_layouts.route_prefix'), '/'), '/');

        $urls = [];
        foreach ($endpoints as $name => [$parameters, $path]) {
            $urls[$name] = Route::has($namePrefix . $name)
                ? route($namePrefix . $name, $parameters, false)
                : $base . '/' . $path;
        }

        return $urls;
    }

    /**
     * The configured locale (null: the application locale), or 'en' when it has no translations.
     */
    public static function locale(): string
    {
        $locale = config('raccoon_layouts.locale') ?? app()->getLocale();

        return self::lines($locale) === null ? 'en' : $locale;
    }

    /**
     * The package texts for the given locale (default: the configured one), English for the missing lines.
     *
     * @return array<string, string>
     */
    public static function messages(?string $locale = null): array
    {
        $en = self::lines('en') ?? [];

        // Apps may provide a locale (lang/vendor/raccoon-layouts) with only some of the lines.
        return array_replace($en, self::lines($locale ?? self::locale()) ?? []);
    }

    /**
     * The texts of every bundled locale, for the legacy script which can switch language client side.
     *
     * @return array<string, array<string, string>>
     */
    public static function allMessages(): array
    {
        $messages = [];
        foreach (['en', 'it', 'es', 'fr', 'de'] as $locale) {
            $messages[$locale] = self::messages($locale);
        }

        return $messages;
    }

    /**
     * Translation lines of a locale, without Laravel's fallback locale; null when missing.
     */
    private static function lines(string $locale): ?array
    {
        $lines = app('translator')->get('raccoon-layouts::raccoon-layouts', [], $locale, false);

        return is_array($lines) ? $lines : null;
    }

    /**
     * Whether the current user may make a layout public.
     */
    public static function canPublish(): bool
    {
        $ability = config('raccoon_layouts.publish_gate');

        return $ability === null || Gate::allows($ability);
    }

    /**
     * Whether the request comes from a v2 client.
     */
    public static function isV2(Request $request): bool
    {
        return $request->header('X-Raccoon-Layouts') === '2';
    }

    /**
     * Renders the dropdown directive: without "key" the legacy markup, with "key" the view bound by attach().
     *
     * Versions 1.0.0-1.0.2 published every view to resources/views/vendor/raccoon-layouts/. An override of
     * dropdown.blade.php without data-rl hooks is that legacy markup: it keeps serving keyless dropdowns,
     * and keyed dropdowns fall back to the package view (with a one-time warning).
     */
    public static function renderDropdown(array $params): string
    {
        $override = resource_path('views/vendor/raccoon-layouts/dropdown.blade.php');
        $legacyOverride = self::isLegacyOverride($override);

        if (empty($params['key'])) {
            return $legacyOverride
                ? view()->file($override, ['params' => $params])->render()
                : view('raccoon-layouts::legacy.dropdown', ['params' => $params])->render();
        }

        if ($legacyOverride) {
            if (! self::$warnedLegacyOverride) {
                self::$warnedLegacyOverride = true;
                Log::warning('[raccoon-layouts] ' . $override . ' is a legacy (1.0.x) copy of the dropdown view, '
                    . 'without data-rl hooks: keyed dropdowns use the package view. Back up your customized file, then run '
                    . '"php artisan vendor:publish --tag=raccoon-layouts-views --force" (or delete the file).');
            }

            return view()->file(__DIR__ . '/../resources/views/dropdown.blade.php', ['params' => $params])->render();
        }

        return view('raccoon-layouts::dropdown', ['params' => $params])->render();
    }

    /**
     * Forgets the cached override check and the warning (tests, long-running workers after a deploy).
     */
    public static function flushViewCache(): void
    {
        self::$legacyOverride = [];
        self::$warnedLegacyOverride = false;
    }

    private static function isLegacyOverride(string $path): bool
    {
        if (! array_key_exists($path, self::$legacyOverride)) {
            self::$legacyOverride[$path] = is_file($path)
                && ! str_contains((string) file_get_contents($path), 'data-rl=');
        }

        return self::$legacyOverride[$path];
    }
}
