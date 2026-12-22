<?php

namespace Fazzinipierluigi\LaraccoonLayouts\Tests\Feature;

use Fazzinipierluigi\LaraccoonLayouts\RaccoonLayouts;
use Fazzinipierluigi\LaraccoonLayouts\Tests\TestCase;

class TranslationsTest extends TestCase
{
    public function test_default_locale_is_en(): void
    {
        app()->setLocale('it');

        $this->assertSame('en', RaccoonLayouts::locale());
        $this->assertSame('Save', RaccoonLayouts::messages()['save']);
    }

    public function test_null_locale_uses_app_locale(): void
    {
        config(['raccoon_layouts.locale' => null]);
        app()->setLocale('it');

        $this->assertSame('it', RaccoonLayouts::locale());
        $this->assertSame('Salva', RaccoonLayouts::messages()['save']);
    }

    public function test_unknown_locale_falls_back_to_en(): void
    {
        config(['raccoon_layouts.locale' => null]);
        app()->setLocale('pt');

        $this->assertSame('en', RaccoonLayouts::locale());
        $this->assertSame('Save', RaccoonLayouts::messages()['save']);
        $this->assertSame('Save', RaccoonLayouts::messages('pt')['save']);
    }

    /**
     * An app-provided locale with only some lines gets the English text for the others.
     */
    public function test_partial_app_locale_is_completed_with_en(): void
    {
        $dir = lang_path('vendor/raccoon-layouts/pt');
        $created = [];
        for ($d = $dir; ! is_dir($d); $d = dirname($d)) {
            $created[] = $d;
        }
        if ($created !== []) {
            mkdir($dir, 0777, true);
        }
        file_put_contents($dir . '/raccoon-layouts.php', "<?php return ['save' => 'Guardar'];");

        try {
            config(['raccoon_layouts.locale' => null]);
            app()->setLocale('pt');

            $this->assertSame('pt', RaccoonLayouts::locale());
            $messages = RaccoonLayouts::messages();
            $this->assertSame('Guardar', $messages['save']);
            $this->assertSame(RaccoonLayouts::messages('en')['copyPrefix'], $messages['copyPrefix']);
            $this->assertSame(array_keys(RaccoonLayouts::messages('en')), array_keys($messages));
        } finally {
            unlink($dir . '/raccoon-layouts.php');
            foreach ($created as $d) {
                rmdir($d);
            }
        }
    }

    public function test_all_locales_have_same_keys(): void
    {
        $all = RaccoonLayouts::allMessages();

        $this->assertSame(['en', 'it', 'es', 'fr', 'de'], array_keys($all));
        foreach ($all as $locale => $messages) {
            $this->assertSame(array_keys($all['en']), array_keys($messages), $locale);
        }
        $this->assertSame('Copia di ', $all['it']['copyPrefix']);
        $this->assertSame('Errore durante l\'eliminazione: ', $all['it']['errDelete']);
    }
}
