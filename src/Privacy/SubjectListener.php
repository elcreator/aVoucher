<?php

namespace Elcreator\aVoucher\Privacy;

use Elcreator\aFina\Privacy\SharedSubject;

/**
 * aVoucher's answer to `evo.SubjectData {action, subject: {email, user_id, external_ids}, dry_run}`,
 * which aFina's `afina:subject:*` commands fire: only the gift card recipient data held under the
 * subject's email, as `{package, locations, found, exported?, erased?}`, or null when there is
 * none. Export and erase are answered only while the owner switched on aFina's
 * `privacy.shared_subject`, whoever fires the event. The export leaves out the cards' last 4
 * characters: no part of a code goes through an event.
 */
final class SubjectListener
{
    public const PACKAGE = 'aVoucher';
    public const LOCATION = 'avoucher_recipients';

    /**
     * @param \Closure(): RecipientData $data resolved only when a subject with an email is asked about
     * @param (\Closure(): ?\Elcreator\aFina\BuyerMail\PackageMails)|null $mails aFina's e-mail log
     */
    public function __construct(private \Closure $data, private ?\Closure $mails = null)
    {
    }

    /** @return array{package: string, locations: list<string>, found: int, exported?: list<array<string, mixed>>, erased?: int}|null */
    public function __invoke(mixed $payload = null): ?array
    {
        $action = is_array($payload) ? ($payload['action'] ?? null) : null;
        $subject = is_array($payload) && is_array($payload['subject'] ?? null) ? $payload['subject'] : [];
        $email = is_string($subject['email'] ?? null) ? Recipient::email($subject['email']) : null;

        if (!in_array($action, ['find', 'export', 'erase'], true) || $email === null || ($action !== 'find' && !self::sharing())) {
            return null;
        }

        $data = ($this->data)();
        // Anything but an explicit false is a dry run: an erase never happens by omission.
        $dryRun = ($payload['dry_run'] ?? true) !== false;
        $actor = is_string($payload['actor'] ?? null) ? $payload['actor'] : '';
        $reason = is_string($payload['reason'] ?? null) ? $payload['reason'] : '';
        $erases = $action === 'erase' && !$dryRun;

        // Before anything is erased, and also with nothing left to erase: whoever asks, a failure here throws, and
        // repeating the erasure finishes what an earlier one could not.
        if ($erases && trim($actor) !== '' && trim($reason) !== '') {
            $this->forget($email);
        }

        $found = $data->count($email);

        if ($found === 0) {
            return null;
        }

        $answer = ['package' => self::PACKAGE, 'locations' => [self::LOCATION], 'found' => $found];

        if ($action === 'export' && !$dryRun) {
            $answer['exported'] = array_map(static fn (array $row) => array_diff_key($row, ['code_last4' => true]), $data->export($email));
        }

        if ($erases) {
            $erasureId = $payload['erasure_id'] ?? null;
            // Without an actor and a reason this throws; aFina then lists the package as failed.
            $answer['erased'] = $data->erase($email, $actor, $reason, is_scalar($erasureId) ? (string) $erasureId : null);
            // Again for an e-mail that was going out meanwhile.
            $this->forget($email);
        }

        return $answer;
    }

    /** Removes the address from aFina's log of e-mails. */
    private function forget(string $email): void
    {
        $this->mails === null || ($this->mails)()?->forget($email);
    }

    /** aFina's owner switch for sharing export and erase; off without a kernel that has it. */
    public static function sharing(): bool
    {
        return class_exists(SharedSubject::class) && SharedSubject::enabled();
    }
}
