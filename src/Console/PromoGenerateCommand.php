<?php

namespace Elcreator\aVoucher\Console;

use Elcreator\aVoucher\Promo\PromoRepository;
use Illuminate\Console\Command;

/**
 * Generates single-use codes of a promotion into a file the operator chooses. The codes are
 * never printed or logged; the file must not exist yet and is opened before any code is made.
 */
class PromoGenerateCommand extends Command
{
    protected $signature = 'avoucher:promo:generate
        {promotion : Promotion id}
        {count : How many single-use codes}
        {--output= : File to write the codes to, one per line; it must not exist}
        {--actor=console : Who generated them (recorded in the journal)}';

    protected $description = 'Generate single-use promo codes of a promotion into a file.';

    public function handle(PromoRepository $promos): int
    {
        $path = trim((string) $this->option('output'));
        $promotion = $promos->find((int) $this->argument('promotion'));

        if ($path === '') {
            $this->error('Name the file with --output; the codes are never printed.');

            return self::FAILURE;
        }

        if ($promotion === null) {
            $this->error('No such promotion.');

            return self::FAILURE;
        }

        // 'x' fails when the file exists, so codes are never appended to or mixed with an old file.
        $out = file_exists($path) ? false : @fopen($path, 'x');

        if ($out === false) {
            $this->error('The file exists already or cannot be created: ' . $path);

            return self::FAILURE;
        }

        @chmod($path, 0600);

        try {
            $result = $promos->generate((int) $promotion->id, (int) $this->argument('count'), $out, (string) $this->option('actor'));
        } catch (\InvalidArgumentException $e) {
            fclose($out);
            @unlink($path);
            $this->error($e->getMessage());

            return self::FAILURE;
        } finally {
            if (is_resource($out)) {
                fclose($out);
            }
        }

        $this->info(sprintf('[avoucher:promo:generate] wrote %d single-use code(s) of promotion %d to %s (batch %s). Keep the file safe and delete it after use.',
            $result['count'], $promotion->id, $path, $result['batch']));

        return self::SUCCESS;
    }
}
