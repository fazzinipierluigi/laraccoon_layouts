<?php

namespace Fazzinipierluigi\LaraccoonLayouts\Tests\Feature;

use Fazzinipierluigi\LaraccoonLayouts\RaccoonLayoutsServiceProvider;
use Fazzinipierluigi\LaraccoonLayouts\Tests\TestCase;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\ServiceProvider;

class DropdownViewTest extends TestCase
{
    private function render(string $template): string
    {
        $this->actingAs($this->user());

        return Blade::render($template);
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
