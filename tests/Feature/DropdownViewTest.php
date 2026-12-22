<?php

namespace Fazzinipierluigi\LaraccoonLayouts\Tests\Feature;

use Fazzinipierluigi\LaraccoonLayouts\RaccoonLayouts;
use Fazzinipierluigi\LaraccoonLayouts\RaccoonLayoutsServiceProvider;
use Fazzinipierluigi\LaraccoonLayouts\Tests\TestCase;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;

class DropdownViewTest extends TestCase
{
    private function overridePath(): string
    {
        return resource_path('views/vendor/raccoon-layouts/dropdown.blade.php');
    }

    /**
     * An app override of the dropdown view, as published by 1.0.0-1.0.2 (legacy) or by the views tag.
     */
    private function writeOverride(string $content): void
    {
        @mkdir(dirname($this->overridePath()), 0777, true);
        file_put_contents($this->overridePath(), $content);
        RaccoonLayouts::flushViewCache();
    }

    protected function tearDown(): void
    {
        if (isset($this->app) && is_file($this->overridePath())) {
            @unlink($this->overridePath());
        }
        RaccoonLayouts::flushViewCache();

        parent::tearDown();
    }

    private function render(string $template): string
    {
        $this->actingAs($this->user());

        // deleteCachedView: a template compiled by an earlier run would keep an outdated directive output.
        return Blade::render($template, [], true);
    }

    public function test_without_key_renders_legacy_markup(): void
    {
        $html = $this->render('@raccoonLayoutsDropdown()');

        $this->assertStringContainsString('id="raccoon-layouts-select"', $html);
        $this->assertStringContainsString('e.target !== document', $html);
    }

    public function test_legacy_document_listeners_ignore_instance_events(): void
    {
        $html = $this->render("@raccoonLayoutsDropdown(['class' => 'x'])");

        preg_match_all(
            "#document\\.addEventListener\\('raccoon-layouts:[a-z-]+',\\s*function\\s*\\(([a-z]*)\\)\\s*\\{\\s*([^\\n]*)#",
            $html,
            $matches,
            PREG_SET_ORDER
        );

        $this->assertCount(8, $matches);
        foreach ($matches as $match) {
            $this->assertSame('e', $match[1], $match[0]);
            $this->assertStringStartsWith('if (e.target !== document) return;', $match[2], $match[0]);
        }
    }

    public function test_with_key_renders_hooks_without_ids(): void
    {
        $html = $this->render("@raccoonLayoutsDropdown(['key' => 'clienti.esposizioni', 'grid' => 'gridA'])");

        $this->assertStringContainsString('data-raccoon-layouts-key="clienti.esposizioni"', $html);
        $this->assertStringContainsString('data-raccoon-layouts-grid="gridA"', $html);
        foreach (['select', 'menu-trigger', 'menu', 'item-save', 'item-save-as', 'item-rename', 'item-copy',
            'item-set-default', 'item-toggle-public', 'item-delete'] as $hook) {
            $this->assertStringContainsString('data-rl="' . $hook . '"', $html);
        }
        $this->assertStringNotContainsString('id="raccoon-layouts-', $html);
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringContainsString('Save as...', $html);
    }

    public function test_with_key_renders_texts_in_the_configured_locale(): void
    {
        config(['raccoon_layouts.locale' => 'it']);

        $html = $this->render("@raccoonLayoutsDropdown(['key' => 'k'])");

        $this->assertStringContainsString('Salva come...', $html);
    }

    public function test_with_key_renders_optional_id_and_class(): void
    {
        $html = $this->render("@raccoonLayoutsDropdown(['key' => 'k', 'id' => 'box', 'class' => 'extra'])");

        $this->assertStringContainsString('id="box"', $html);
        $this->assertStringContainsString('class="raccoon-layouts__wrapper extra"', $html);
        $this->assertStringNotContainsString('data-raccoon-layouts-grid', $html);
    }

    public function test_two_dropdowns_have_no_duplicate_ids(): void
    {
        $html = $this->render("@raccoonLayoutsDropdown(['key' => 'a']) @raccoonLayoutsDropdown(['key' => 'b'])");

        preg_match_all('/\sid="([^"]*)"/', $html, $matches);
        $this->assertSame(count($matches[1]), count(array_unique($matches[1])));
        $this->assertSame(2, substr_count($html, 'data-raccoon-layouts-key='));
    }

    public function test_key_is_escaped(): void
    {
        $html = $this->render("@raccoonLayoutsDropdown(['key' => 'a\"b', 'grid' => 'g\"x'])");

        $this->assertStringContainsString('data-raccoon-layouts-key="a&quot;b"', $html);
        $this->assertStringContainsString('data-raccoon-layouts-grid="g&quot;x"', $html);
    }

    public function test_publish_tag_contains_only_new_view(): void
    {
        $paths = ServiceProvider::pathsToPublish(RaccoonLayoutsServiceProvider::class, 'raccoon-layouts-views');

        $this->assertCount(1, $paths);
        $source = array_key_first($paths);
        $this->assertStringEndsWith('dropdown.blade.php', str_replace('\\', '/', $source));
        $this->assertStringNotContainsString('legacy', $source);
        $this->assertFileExists($source);
        $this->assertStringEndsWith('views/vendor/raccoon-layouts/dropdown.blade.php', str_replace('\\', '/', $paths[$source]));
    }

    /**
     * Views compiled by 1.0.x call the dropdown view directly, without "key": no recompilation after an upgrade.
     */
    public function test_new_view_without_key_renders_the_legacy_markup(): void
    {
        $this->actingAs($this->user());

        foreach ([[], ['class' => 'x']] as $params) {
            $html = view('raccoon-layouts::dropdown', ['params' => $params])->render();

            $this->assertStringContainsString('id="raccoon-layouts-select"', $html);
            $this->assertStringNotContainsString('data-rl=', $html);
        }
        $this->assertStringContainsString('raccoon-layouts__wrapper x', $html);
        $this->assertStringContainsString('id="raccoon-layouts-select"', view('raccoon-layouts::dropdown')->render());
    }

    public function test_old_compiled_directive_output_still_renders(): void
    {
        $this->actingAs($this->user());

        // Literal 1.0.x compiled output of the dropdown directive, without and with arguments.
        $html = Blade::render(
            "<?php echo view('raccoon-layouts::dropdown', ['params' => []])->render(); ?>"
            . "<?php echo view('raccoon-layouts::dropdown', ['params' => ['class' => 'old']])->render(); ?>",
            [],
            true
        );

        $this->assertSame(2, substr_count($html, 'id="raccoon-layouts-select"'));
        $this->assertStringContainsString('raccoon-layouts__wrapper old', $html);
    }

    public function test_keyless_uses_a_legacy_app_override(): void
    {
        $this->writeOverride('<div id="raccoon-layouts-select">LEGACY OVERRIDE {{ $params[\'class\'] ?? \'\' }}</div>');

        $html = $this->render("@raccoonLayoutsDropdown(['class' => 'mine'])");

        $this->assertStringContainsString('LEGACY OVERRIDE mine', $html);
    }

    public function test_keyed_with_legacy_override_renders_package_view_and_warns_once(): void
    {
        $this->writeOverride('<div id="raccoon-layouts-select">LEGACY OVERRIDE</div>');
        Log::spy();

        $html = $this->render("@raccoonLayoutsDropdown(['key' => 'a']) @raccoonLayoutsDropdown(['key' => 'b'])");

        $this->assertStringNotContainsString('LEGACY OVERRIDE', $html);
        $this->assertStringContainsString('data-raccoon-layouts-key="a"', $html);
        $this->assertStringContainsString('data-rl="item-toggle-public"', $html);
        Log::shouldHaveReceived('warning')
            ->once()
            ->withArgs(fn ($message) => str_contains($message, 'vendor:publish --tag=raccoon-layouts-views --force')
                && str_contains($message, 'Back up'));
    }

    public function test_keyed_uses_a_data_rl_app_override(): void
    {
        $this->writeOverride('<div class="tabler" data-raccoon-layouts-key="{{ $params[\'key\'] }}"><select data-rl="select"></select>TABLER</div>');

        $html = $this->render("@raccoonLayoutsDropdown(['key' => 'k'])");

        $this->assertStringContainsString('TABLER', $html);
        $this->assertStringContainsString('data-raccoon-layouts-key="k"', $html);
    }

    public function test_keyless_ignores_a_data_rl_app_override(): void
    {
        $this->writeOverride('<div data-rl="select">TABLER</div>');

        $html = $this->render('@raccoonLayoutsDropdown()');

        $this->assertStringNotContainsString('TABLER', $html);
        $this->assertStringContainsString('id="raccoon-layouts-select"', $html);
    }

    /**
     * Rendered pages run in a fake browser (tests/js/view-smoke.mjs): data-rl binding,
     * auto-attach, and a legacy dropdown next to an attached instance.
     */
    public function test_view_behaviour_in_fake_browser(): void
    {
        $multi = $this->render(
            "@raccoonLayoutsScripts\n"
            . "@raccoonLayoutsDropdown(['key' => 'a', 'grid' => 'gridA'])\n"
            . "@raccoonLayoutsDropdown(['key' => 'b', 'grid' => 'gridB'])\n"
            . "@raccoonLayoutsDropdown(['key' => 'm', 'id' => 'manual'])\n"
            . "@raccoonLayoutsDropdown(['key' => 'z', 'grid' => 'missingGrid'])"
        );
        $mixed = $this->render(
            "@raccoonLayoutsScripts\n"
            . "@raccoonLayoutsDropdown()\n"
            . "@raccoonLayoutsDropdown(['key' => 'n', 'grid' => 'gridN'])"
        );

        [$code, $output] = $this->runNode('view-smoke.mjs', $multi, $mixed);

        $this->assertSame(0, $code, $output);
    }
}
