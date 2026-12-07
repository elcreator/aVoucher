<?php

namespace Elcreator\aVoucher\Privacy;

use Carbon\Carbon;
use Elcreator\aFina\Security\Crypt;
use Elcreator\aVoucher\Codes\Journal;
use Elcreator\aVoucher\Codes\Keys;
use Illuminate\Support\Facades\DB;

/**
 * Recipient personal data of gift cards: encrypted per card, found by a keyed index of the
 * email, exported and erased on request. The aFina subject API covers only kernel tables, so
 * the package answers for its own. The buyer's email is never stored: it is read from the order.
 */
final class RecipientData
{
    /** @param Keys|\Closure(): Keys $keys */
    public function __construct(private Crypt $crypt, private Keys|\Closure $keys, private Journal $journal)
    {
    }

    public function store(int $codeId, Recipient $recipient): void
    {
        DB::table('avoucher_recipients')->insertOrIgnore([
            'code_id' => $codeId,
            'email_index' => $recipient->email === null ? null : $this->index($recipient->email),
            'name_cipher' => $this->seal($recipient->name, $codeId, 'name'),
            'email_cipher' => $this->seal($recipient->email, $codeId, 'email'),
            'message_cipher' => $this->seal($recipient->message, $codeId, 'message'),
            'created_at' => Carbon::now(),
        ]);
    }

    public function forCode(int $codeId): ?Recipient
    {
        $row = DB::table('avoucher_recipients')->where('code_id', $codeId)->first();

        return $row === null ? null : new Recipient(
            $this->open($row->name_cipher, $codeId, 'name'),
            $this->open($row->email_cipher, $codeId, 'email'),
            $this->open($row->message_cipher, $codeId, 'message'),
        );
    }

    /**
     * Everything held about the recipient with this email. Personal data: hand it only to them.
     *
     * @return list<array{code_last4: string, name: ?string, email: ?string, message: ?string}>
     */
    public function export(string $email): array
    {
        $out = [];

        foreach ($this->rows($email) as $row) {
            $recipient = $this->forCode((int) $row->code_id);
            $out[] = [
                'code_last4' => (string) DB::table('avoucher_codes')->where('id', $row->code_id)->value('code_last4'),
                'name' => $recipient?->name,
                'email' => $recipient?->email,
                'message' => $recipient?->message,
            ];
        }

        return $out;
    }

    /** How many cards hold data for the recipient with this email; nothing is decrypted. */
    public function count(string $email): int
    {
        $email = Recipient::email($email);

        return $email === null ? 0 : DB::table('avoucher_recipients')->where('email_index', $this->index($email))->count();
    }

    /**
     * Deletes the recipient data; the cards stay valid. Returns the number of cards affected.
     *
     * @param string|null $erasureId the id of a wider erasure this one belongs to (aFina's), kept in the journal
     */
    public function erase(string $email, string $actor, string $reason, ?string $erasureId = null): int
    {
        if (trim($actor) === '' || trim($reason) === '') {
            throw new \InvalidArgumentException('Erasure needs an actor and a reason.');
        }

        $count = 0;

        foreach ($this->rows($email) as $row) {
            $count += DB::table('avoucher_recipients')->where('code_id', $row->code_id)->delete();
            $this->journal->record((int) $row->code_id, 'recipient_erased', $actor, ['reason' => mb_substr($reason, 0, 191)]
                + ($erasureId === null || $erasureId === '' ? [] : ['erasure_id' => mb_substr($erasureId, 0, 64)]));
        }

        return $count;
    }

    /** @return list<object> */
    private function rows(string $email): array
    {
        $email = Recipient::email($email);

        return $email === null ? [] : DB::table('avoucher_recipients')->where('email_index', $this->index($email))->get()->all();
    }

    private function index(string $email): string
    {
        $keys = $this->keys instanceof \Closure ? ($this->keys = ($this->keys)()) : $this->keys;

        return hash_hmac('sha256', strtolower(trim($email)), $keys->recipients());
    }

    private function seal(?string $value, int $codeId, string $field): ?string
    {
        return $value === null ? null : $this->crypt->encrypt($value, "avoucher/recipient/{$codeId}/{$field}");
    }

    private function open(?string $cipher, int $codeId, string $field): ?string
    {
        return $cipher === null ? null : $this->crypt->decrypt($cipher, "avoucher/recipient/{$codeId}/{$field}");
    }
}
