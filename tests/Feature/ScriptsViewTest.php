<?php

namespace Fazzinipierluigi\LaraccoonLayouts\Tests\Feature;

use Fazzinipierluigi\LaraccoonLayouts\RaccoonLayouts;
use Fazzinipierluigi\LaraccoonLayouts\Tests\TestCase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;
use Orchestra\Testbench\Attributes\DefineEnvironment;

class ScriptsViewTest extends TestCase
{
    protected function withoutAutoRoutes($app): void
    {
        $app['config']->set('raccoon_layouts.register_routes', false);
    }

    private function render(string $template = '@raccoonLayoutsScripts'): string
    {
        $this->actingAs($this->user());

        return Blade::render($template);
    }

    /**
     * The JavaScript inside the <script> tags of the rendered HTML.
     */
    private function scripts(string $html): string
    {
        preg_match_all('#<script>(.*?)</script>#s', $html, $matches);

        return implode("\n;\n", $matches[1]);
    }

    private function node(): ?string
    {
        $finder = new \Symfony\Component\Process\ExecutableFinder();

        return $finder->find('node');
    }

    /**
     * Runs a node script of tests/js on the rendered JavaScript; returns [exit code, output].
     */
    private function runNode(string $script, string $js): array
    {
        $node = $this->node();
        if ($node === null) {
            $this->markTestSkipped('node is not available');
        }

        $file = tempnam(sys_get_temp_dir(), 'rl') . '.js';
        file_put_contents($file, $js);

        try {
            $command = escapeshellarg($node) . ' '
                . escapeshellarg(__DIR__ . '/../js/' . $script) . ' '
                . escapeshellarg($file) . ' 2>&1';
            exec($command, $output, $code);
        } finally {
            @unlink($file);
        }

        return [$code, implode("\n", $output)];
    }

    public function test_script_contains_guard_and_endpoints(): void
    {
        $html = $this->render();

        $this->assertStringContainsString('__v2', $html);
        $this->assertStringContainsString('X-Raccoon-Layouts', $html);
        $this->assertStringContainsString('\/raccoon-layouts\/page\/__KEY__', $html);
    }

    #[DefineEnvironment('withoutAutoRoutes')]
    public function test_script_uses_group_endpoints(): void
    {
        Route::middleware(['web', 'auth'])
            ->prefix('meridian')
            ->name('meridian.')
            ->group(fn () => RaccoonLayouts::routes());
        Route::getRoutes()->refreshNameLookups();
        Route::getRoutes()->refreshActionLookups();
        config(['raccoon_layouts.route_name_prefix' => 'meridian.raccoon-layouts.']);

        $html = $this->render();

        $this->assertStringContainsString('\/meridian\/raccoon-layouts\/__ID__\/copy', $html);
    }

    public function test_script_messages_follow_locale(): void
    {
        config(['raccoon_layouts.locale' => null]);
        app()->setLocale('it');

        $html = $this->render();

        $this->assertMatchesRegularExpression('/var MESSAGES = \{[^\n]*"Salva come\.\.\."/', $html);
    }

    public function test_script_messages_default_to_en(): void
    {
        app()->setLocale('it');

        $html = $this->render();

        $this->assertMatchesRegularExpression('/var MESSAGES = \{[^\n]*"Save as\.\.\."/', $html);
        $this->assertMatchesRegularExpression('/var LEGACY_LOCALE = "en";/', $html);
    }

    public function test_script_renders_twice_without_error(): void
    {
        $html = $this->render('@raccoonLayoutsScripts @raccoonLayoutsScripts');

        $this->assertSame(2, substr_count($html, 'window.RaccoonLayouts && window.RaccoonLayouts.__v2'));
    }

    public function test_script_prefixes_the_base_url(): void
    {
        $request = Request::create('http://localhost/sub/clients', 'GET', [], [], [], [
            'SCRIPT_FILENAME' => '/var/www/sub/index.php',
            'SCRIPT_NAME' => '/sub/index.php',
        ]);
        $this->app->instance('request', $request);
        $this->assertSame('/sub', $request->getBaseUrl());

        $html = $this->render();

        $this->assertStringContainsString('"index":"\/sub\/raccoon-layouts\/page\/__KEY__"', $html);
    }

    public function test_rendered_js_is_valid(): void
    {
        [$code, $output] = $this->runNode('check-scripts.mjs', $this->scripts($this->render()));

        $this->assertSame(0, $code, $output);
    }

    public function test_rendered_js_behaviour(): void
    {
        [$code, $output] = $this->runNode('smoke.mjs', $this->scripts($this->render()));

        $this->assertSame(0, $code, $output);
    }
}
