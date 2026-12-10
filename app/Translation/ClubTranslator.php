<?php

namespace App\Translation;

use App\Support\ClubText;
use Illuminate\Translation\Translator;

/**
 * Translator, który do każdego tekstu ze znacznikiem dokłada nazwy klubu i gry (App\Support\ClubText):
 * „Mecz :club_gen” daje „Mecz Lecha” albo, w innej instalacji, „Mecz Legii”. Znaczniki podane w __() mają pierwszeństwo.
 */
class ClubTranslator extends Translator
{
    /**
     * @param  string  $line
     * @param  array<string, mixed>  $replace
     * @return string
     */
    protected function makeReplacements($line, array $replace)
    {
        if (str_contains((string) $line, ':')) {
            $replace += ClubText::replacements();
        }

        return parent::makeReplacements($line, $replace);
    }
}
