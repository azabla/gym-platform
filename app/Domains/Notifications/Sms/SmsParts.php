<?php

declare(strict_types=1);

namespace App\Domains\Notifications\Sms;

/**
 * How many SMS a text goes out as, which is what providers charge for: one
 * holds 160 characters of plain Latin text but only 70 in any other script,
 * such as Ge'ez, and a longer text is joined from parts a little shorter.
 */
final class SmsParts
{
    /** The alphabet phones send 160 characters of (GSM 03.38). */
    private const PLAIN = "@£\$¥èéùìòÇ\nØø\rÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ !\"#¤%&'()*+,-./0123456789:;<=>?¡ABCDEFGHIJKLMNOPQRSTUVWXYZÄÖÑÜ§¿abcdefghijklmnopqrstuvwxyzäöñüà";

    /** Also in it, but each takes the room of two. */
    private const DOUBLE = "\f^{}\\[~]|€";

    public static function of(string $text): int
    {
        $length = 0;

        foreach (mb_str_split($text) as $character) {
            if (mb_strpos(self::PLAIN, $character) !== false) {
                $length++;
            } elseif (mb_strpos(self::DOUBLE, $character) !== false) {
                $length += 2;
            } else {
                // One character of another script turns the whole text.
                return self::parts(intdiv(strlen(mb_convert_encoding($text, 'UTF-16BE', 'UTF-8')), 2), 70, 67);
            }
        }

        return self::parts($length, 160, 153);
    }

    private static function parts(int $length, int $alone, int $joined): int
    {
        return $length <= $alone ? 1 : (int) ceil($length / $joined);
    }
}
