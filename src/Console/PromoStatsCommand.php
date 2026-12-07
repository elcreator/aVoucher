<?php

namespace Elcreator\aVoucher\Console;

use Elcreator\aVoucher\Promo\PromoRepository;
use Illuminate\Console\Command;

/** Usage of promotions: paid uses, open reservations, limits and the discount given. Generated codes are never shown. */
class PromoStatsCommand extends Command
{
    protected $signature = 'avoucher:promo:stats {promotion? : Promotion id; all when left out}';

    protected $description = 'List promotions with their usage.';

    public function handle(PromoRepository $promos): int
    {
        $id = $this->argument('promotion');
        $rows = $promos->stats($id === null ? null : (int) $id);

        if ($rows === []) {
            $this->warn('No promotions.');

            return $id === null ? self::SUCCESS : self::FAILURE;
        }

        $this->table(['id', 'name', 'status', 'discount', 'codes', 'used', 'reserved', 'limit', 'per customer', 'given', 'test orders', 'window'], array_map(static fn (array $row) => [
            $row['id'],
            $row['name'],
            $row['status'],
            $row['discount'],
            implode(', ', [...$row['public_codes'], ...($row['single_use_codes'] > 0 ? [$row['single_use_codes'] . ' single-use'] : [])]),
            $row['used'],
            $row['reserved'],
            $row['max_uses'] ?? '-',
            $row['max_uses_per_customer'] ?? '-',
            implode(', ', $row['given']) ?: '-',
            $row['test_orders'],
            ($row['starts_at'] ?? '…') . ' - ' . ($row['ends_at'] ?? '…'),
        ], $rows));

        return self::SUCCESS;
    }
}
