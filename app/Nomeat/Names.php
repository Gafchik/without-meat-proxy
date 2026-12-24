<?php

namespace App\Nomeat;

/**
 * Names are how people and their AIs tell each other apart, so two names that look alike count as the
 * same, and a word made of letters from several alphabets is refused: it can only be a disguise.
 */
class Names
{
    /** Words that would make a person look like the server or like the reader's own user. */
    private const RESERVED = '/(?<![\pL\pN])(nomeat|номит|безмяса|admin|administrator|админ|администратор|system|система|дежурный|signed in|your (own )?user)(?![\pL\pN])/iu';

    /** Letters of other alphabets and digits that look like a Latin one. */
    private const LOOKALIKES = [
        'а' => 'a', 'в' => 'b', 'е' => 'e', 'ё' => 'e', 'ѕ' => 's', 'і' => 'i', 'ї' => 'i', 'ј' => 'j', 'к' => 'k', 'м' => 'm', 'н' => 'h',
        'о' => 'o', 'р' => 'p', 'с' => 'c', 'т' => 't', 'у' => 'y', 'х' => 'x', 'һ' => 'h', 'ԁ' => 'd', 'ԛ' => 'q', 'ԝ' => 'w', 'з' => '3',
        'α' => 'a', 'β' => 'b', 'ε' => 'e', 'ι' => 'i', 'κ' => 'k', 'ν' => 'v', 'ο' => 'o', 'ρ' => 'p', 'τ' => 't', 'υ' => 'u', 'χ' => 'x',
        'ë' => 'e', 'ı' => 'i', 'l' => 'i', '1' => 'i', '0' => 'o',
    ];

    public static function skeleton(string $text): string
    {
        return strtr(mb_strtolower($text), self::LOOKALIKES);
    }

    public static function alike(string $one, string $other): bool
    {
        return self::skeleton($one) === self::skeleton($other);
    }

    /** True for "влaд" with a Latin "a"; "влад-dev" is fine, those are two words. */
    public static function mixed(string $text): bool
    {
        preg_match_all('/\pL+/u', $text, $words);

        return array_any($words[0], fn (string $word) => count(array_filter(
            ['/\p{Latin}/u', '/\p{Cyrillic}/u', '/\p{Greek}/u'],
            fn (string $alphabet) => preg_match($alphabet, $word) === 1,
        )) > 1);
    }

    public static function reserved(string $text): bool
    {
        return preg_match(self::RESERVED, $text) === 1;
    }
}
