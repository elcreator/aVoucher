<?php

namespace Elcreator\aVoucher\Codes;

/**
 * Random codes from random_bytes over a 32-symbol alphabet without look-alikes (no 0/O, 1/I),
 * shown in groups: `7KQM-X2HD-9RTB-WP4C`. 16 symbols carry 80 bits.
 */
final class CodeGenerator
{
    public const ALPHABET = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';
    public const MIN_LENGTH = 12;
    public const MAX_LENGTH = 32;

    public function __construct(private int $length = 16, private int $group = 4)
    {
        if ($length < self::MIN_LENGTH || $length > self::MAX_LENGTH) {
            throw new \InvalidArgumentException('A code is 12 to 32 characters long.');
        }

        if ($group < 0) {
            throw new \InvalidArgumentException('The group size is 0 (no groups) or more.');
        }
    }

    /** @param string $prefix a visible marker such as `TEST`, part of the code */
    public function generate(string $prefix = ''): string
    {
        $chars = '';

        // 256 is a multiple of 32, so masking each byte keeps every symbol equally likely.
        foreach (str_split(random_bytes($this->length)) as $byte) {
            $chars .= self::ALPHABET[ord($byte) & 31];
        }

        $grouped = $this->group > 0 ? implode('-', str_split($chars, $this->group)) : $chars;

        return $prefix === '' ? $grouped : $prefix . '-' . $grouped;
    }

    /**
     * A code a person chose (a public promo code): letters A-Z and digits, optionally separated by
     * spaces, hyphens or underscores, 4 to 32 characters once normalised. Anything else is refused
     * rather than silently dropped, so `ÉTÉ10` never becomes `T10`.
     */
    public static function normaliseChosen(string $code): string
    {
        $code = trim($code);

        if (!preg_match('/^[0-9A-Za-z][0-9A-Za-z _-]*$/', $code)) {
            throw new \InvalidArgumentException('A chosen code uses only the letters A-Z and digits (spaces, - and _ are ignored).');
        }

        $normal = self::normalise($code);

        if (strlen($normal) < 4 || strlen($normal) > self::MAX_LENGTH) {
            throw new \InvalidArgumentException('A chosen code is 4 to 32 letters and digits long.');
        }

        return $normal;
    }

    /** What the customer typed, as stored: uppercase, separators and spaces dropped. */
    public static function normalise(string $code): string
    {
        return (string) preg_replace('/[^0-9A-Z]/', '', strtoupper($code));
    }
}
