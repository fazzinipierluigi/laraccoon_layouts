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
