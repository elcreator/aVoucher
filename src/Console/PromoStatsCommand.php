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
            ($row['starts_at'] ?? '…') . ' - ' . ($row['ends_at'] ?? '…') . ($row['starts_at'] === null && $row['ends_at'] === null ? '' : ' ' . $row['day_zone']),
        ], $rows));

        foreach ($rows as $row) {
            if ($row['unclear'] !== []) {
                $this->warn(sprintf('Promotion %d: the time of %s happened twice in %s as the clocks went back; read as %s. Check it.',
                    $row['id'], implode(' and ', $row['unclear']), $row['day_zone'],
                    implode(' and ', array_map(static fn (string $name) => $name . ' ' . $row[$name . '_at'], $row['unclear']))));
            }
        }

        return self::SUCCESS;
    }
}
