<?php

namespace Elcreator\aVoucher\Console;

use Elcreator\aVoucher\Delivery\AfinaMails;
use Elcreator\aVoucher\Privacy\RecipientData;
use Illuminate\Console\Command;

/** Erases the gift card recipient data held for an email. The cards stay valid. Without --force it only counts. */
class RecipientEraseCommand extends Command
{
    protected $signature = 'avoucher:recipient:erase
        {email : The recipient\'s email}
        {--actor= : Who requested the erasure}
        {--reason= : Why (recorded in the journal)}
        {--force : Erase; without it nothing changes}';

    protected $description = 'Erase the personal data of a gift card recipient.';

    public function handle(RecipientData $data): int
    {
        $email = (string) $this->argument('email');

        if (!$this->option('force')) {
            $this->line('Cards with data for this recipient: ' . count($data->export($email)));
            $this->warn('Nothing erased. Repeat with --force, --actor and --reason to erase.');

            return self::FAILURE;
        }

        try {
            $this->info('Erased the recipient data of ' . $data->erase($email, (string) $this->option('actor'), (string) $this->option('reason')) . ' card(s).');
        } catch (\InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        // Also with no card left: a repeated run finishes what an earlier one could not.
        try {
            $records = AfinaMails::find()?->forget($email) ?? 0;
        } catch (\Throwable $e) {
            $this->error('The address is NOT removed from the e-mail log of aFina (' . class_basename($e)
                . '); the recipient data of the cards is erased. Fix the cause, such as an unreadable erasure pepper, and run this command again.');

            return self::FAILURE;
        }

        if ($records > 0) {
            $this->info("Removed the address from {$records} record(s) of aFina's e-mail log.");
        }

        return self::SUCCESS;
    }
}
