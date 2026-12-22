<?php

namespace Fazzinipierluigi\LaraccoonLayouts;

use Fazzinipierluigi\LaraccoonLayouts\Http\Controllers\DatagridLayoutController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;

class RaccoonLayouts
{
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
     * The package texts for the given locale (default: the configured one).
     *
     * @return array<string, string>
     */
    public static function messages(?string $locale = null): array
    {
        return self::lines($locale ?? self::locale()) ?? self::lines('en');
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
}
