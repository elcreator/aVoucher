<?php

namespace Elcreator\aVoucher\Codes;

/**
 * Masks aVoucher codes in free text, and only them. A code is 12 or more symbols of the generator's
 * alphabet, ungrouped or in equal groups (the last may be shorter) joined by `-` or `_` (spaces when
 * typed). Tokens are judged whole: one holding a code (a prefix such as `TEST-` included) becomes a
 * single mask instead of being cut mid-id, and a UUID never matches. Codes redeem in any case, so a
 * typed one in lower or mixed case is masked too; it needs a letter beyond a-f, so hex ids stay, and
 * when spaced or ungrouped also a digit, so plain words and CamelCase names stay.
 */
final class CodeMask
{
    public const MASK = '[code]';

    public const MIN_SYMBOLS = 12;

    /** Letters and digits joined by - or _; starts neither inside a word nor right after `word-`. */
    private const TOKEN = '/(?<![0-9A-Za-z])(?<![0-9A-Za-z][-_])[0-9A-Za-z]+(?:[-_][0-9A-Za-z]+)*/';

    /** Three or more words separated by whitespace only: a code typed in groups with spaces. */
    private const SPACED = '/(?<![0-9A-Za-z])[0-9A-Za-z]+(?:\s+[0-9A-Za-z]+){2,}(?![0-9A-Za-z])/';

    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD';

    public static function redact(string $text): string
    {
        $text = (string) preg_replace_callback(self::TOKEN, static function (array $m): string {
            $token = $m[0];

            return preg_match(self::UUID, $token) !== 1 && self::runs(preg_split('/[-_]/', $token)) !== [] ? self::MASK : $token;
        }, $text);

        return (string) preg_replace_callback(self::SPACED, static function (array $m): string {
            preg_match_all('/[0-9A-Za-z]+/', $m[0], $words, PREG_OFFSET_CAPTURE);
            $words = $words[0];
            $out = $m[0];

            // Right to left, so earlier offsets stay valid.
            foreach (array_reverse(self::runs(array_column($words, 0), true)) as [$first, $last]) {
                if ($first === $last) {
                    continue; // one word alone was a token, already handled above
                }

                $start = $words[$first][1];
                $out = substr_replace($out, self::MASK, $start, $words[$last][1] + strlen($words[$last][0]) - $start);
            }

            return $out;
        }, $text);
    }

    /**
     * Code-shaped runs of consecutive segments, longest from each start, not overlapping.
     *
     * @param list<string> $segments
     * @param bool $spaced words of prose, so a typed (not uppercase) code also needs a digit, as does one long word
     * @return list<array{0: int, 1: int}> first and last segment index
     */
    private static function runs(array $segments, bool $spaced = false): array
    {
        $runs = [];
        $count = count($segments);

        for ($i = 0; $i < $count; $i++) {
            $group = strlen($segments[$i]);
            $found = null;

            for ($j = $i; $j < $count; $j++) {
                $length = strlen($segments[$j]);

                // Equal groups; a shorter one only last, and not among words, where it would take the next short word.
                if ($j > $i && ($length > $group || strlen($segments[$j - 1]) !== $group || ($spaced && $length !== $group))) {
                    break;
                }

                if (self::isCode(implode('', array_slice($segments, $i, $j - $i + 1)), $spaced || $j === $i)) {
                    $found = $j;
                }
            }

            if ($found !== null) {
                $runs[] = [$i, $found];
                $i = $found;
            }
        }

        return $runs;
    }

    private static function isCode(string $symbols, bool $needsDigit): bool
    {
        if (strlen($symbols) < self::MIN_SYMBOLS) {
            return false;
        }

        // Exactly as generated (uppercase).
        if (preg_match('/^[2-9A-HJ-NP-Z]+$/D', $symbols) === 1) {
            return preg_match('/[A-Z]/', $symbols) === 1;
        }

        // Typed in lower or mixed case.
        return preg_match('/^[2-9a-hj-np-z]+$/iD', $symbols) === 1 && preg_match('/[g-z]/i', $symbols) === 1
            && (!$needsDigit || preg_match('/[2-9]/', $symbols) === 1);
    }
}
