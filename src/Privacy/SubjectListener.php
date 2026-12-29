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
        $found = $data->count($email);

        if ($found === 0) {
            return null;
        }

        $answer = ['package' => self::PACKAGE, 'locations' => [self::LOCATION], 'found' => $found];
        // Anything but an explicit false is a dry run: an erase never happens by omission.
        $dryRun = ($payload['dry_run'] ?? true) !== false;

        if ($action === 'export' && !$dryRun) {
            $answer['exported'] = array_map(static fn (array $row) => array_diff_key($row, ['code_last4' => true]), $data->export($email));
        }

        if ($action === 'erase' && !$dryRun) {
            $erasureId = $payload['erasure_id'] ?? null;
            // Without an actor and a reason this throws; aFina then lists the package as failed.
            $answer['erased'] = $data->erase($email, is_string($payload['actor'] ?? null) ? $payload['actor'] : '',
                is_string($payload['reason'] ?? null) ? $payload['reason'] : '', is_scalar($erasureId) ? (string) $erasureId : null);

            // aFina's erasure, which gives its id, has removed the address from its log before asking. For
            // another caller a failure here throws: the erasure is not done then.
            if ((!is_scalar($erasureId) || (string) $erasureId === '') && $this->mails !== null) {
                ($this->mails)()?->forget($email);
            }
        }

        return $answer;
    }

    /** aFina's owner switch for sharing export and erase; off without a kernel that has it. */
    public static function sharing(): bool
    {
        return class_exists(SharedSubject::class) && SharedSubject::enabled();
    }
}
