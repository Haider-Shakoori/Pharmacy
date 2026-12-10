<?php

namespace App\Support;

use InvalidArgumentException;

final class WhatsAppNumber
{
    public static function normalize(string $input): string
    {
        $input = trim($input);
        if (! preg_match('/^\+?[0-9\s().-]+$/', $input)) {
            throw new InvalidArgumentException('Invalid WhatsApp number characters.');
        }
        $digits = preg_replace('/\D/', '', $input);
        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        }
        if (preg_match('/^07[0-9]{8}$/', $digits)) {
            $digits = '93'.substr($digits, 1);
        } elseif (preg_match('/^7[0-9]{8}$/', $digits)) {
            $digits = '93'.$digits;
        }
        if (! preg_match('/^[1-9][0-9]{7,14}$/', $digits) || preg_match('/^93(?!7[0-9]{8}$)/', $digits)) {
            throw new InvalidArgumentException('Invalid or ambiguous WhatsApp number.');
        }

        return $digits;
    }
}
