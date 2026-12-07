<?php

namespace Elcreator\aVoucher\Privacy;

/** The optional person a gift card is for. Personal data: stored encrypted, erasable on request. */
final readonly class Recipient
{
    public const MAX_NAME = 100;
    public const MAX_MESSAGE = 500;

    public ?string $name;
    public ?string $email;
    public ?string $message;

    public function __construct(?string $name, ?string $email, ?string $message)
    {
        $this->name = self::clean($name, self::MAX_NAME, false);
        $this->email = self::email($email);
        $this->message = self::clean($message, self::MAX_MESSAGE, true);
    }

    public function isEmpty(): bool
    {
        return $this->name === null && $this->email === null && $this->message === null;
    }

    /** A single plain address, or null: a comma or line break would add recipients in the mailer. */
    public static function email(?string $email): ?string
    {
        $email = strtolower(trim((string) $email));

        return $email !== '' && strlen($email) <= 191 && !preg_match('/[,;\s<>]/', $email) && filter_var($email, FILTER_VALIDATE_EMAIL) !== false
            ? $email
            : null;
    }

    private static function clean(?string $text, int $max, bool $multiline): ?string
    {
        $text = (string) preg_replace($multiline ? '/[^\P{C}\n]/u' : '/\p{C}/u', '', trim((string) $text));
        $text = mb_substr($text, 0, $max);

        return $text === '' ? null : $text;
    }
}
