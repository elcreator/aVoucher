<?php

namespace Elcreator\aVoucher\Console;

use Elcreator\aFina\Events\Money;
use Elcreator\aVoucher\Promo\PromoRepository;
use Elcreator\aVoucher\Promo\PromoRule;
use Elcreator\aVoucher\Promo\PromoWindow;
use Illuminate\Console\Command;

/** Creates a promotion (the discount rule), optionally with a public code such as SUMMER10. */
class PromoCreateCommand extends Command
{
    protected $signature = 'avoucher:promo:create
        {name : Internal name of the promotion}
        {--code= : A public code customers type, e.g. SUMMER10 (letters A-Z and digits)}
        {--percent= : Percent off, e.g. 10 or 12.5}
        {--amount= : Fixed amount off, e.g. 5.00 (with --currency)}
        {--currency= : Currency of --amount and --min-subtotal, e.g. EUR}
        {--min-subtotal= : Minimum goods subtotal, without gift cards and shipping}
        {--skus= : Only these SKUs, comma-separated}
        {--categories= : Only products in these sCommerce category ids or their subcategories, comma-separated}
        {--max-uses= : Paid orders in total}
        {--max-uses-per-customer= : Paid orders per customer}
        {--starts= : Valid from, e.g. "2026-12-10 00:00" in the site time zone, or with an offset}
        {--ends= : Valid until (exclusive), written the same way}
        {--stackable : May be combined with other stackable codes on one order}
        {--shipping : Also discounts shipping}
        {--actor=console : Who created it (recorded in the journal)}';

    protected $description = 'Create a promo code promotion: a discount before tax, never a payment.';

    public function handle(PromoRepository $promos): int
    {
        try {
            $currency = $this->text('currency');
            $currency = $currency === null ? null : strtoupper($currency);
            $percent = $this->text('percent');
            $amount = $this->text('amount');

            if (($percent === null) === ($amount === null)) {
                throw new \InvalidArgumentException('Give either --percent or --amount.');
            }

            if ($percent !== null && !preg_match('/^\d{1,3}(\.\d{1,2})?$/', $percent)) {
                throw new \InvalidArgumentException('--percent is a number with up to 2 decimals, e.g. 12.5.');
            }

            $minimum = $this->text('min-subtotal');
            $promotion = $promos->create([
                'name' => (string) $this->argument('name'),
                'type' => $percent !== null ? PromoRule::PERCENT : PromoRule::FIXED,
                'percent_bp' => $percent === null ? null : (int) round((float) $percent * 100),
                'amount_minor' => $amount === null ? null : $this->money($amount, $currency),
                'currency' => $currency,
                'min_subtotal_minor' => $minimum === null ? null : $this->money($minimum, $currency),
                'skus' => $this->list('skus'),
                'category_ids' => array_map('intval', $this->list('categories')),
                'max_uses' => $this->text('max-uses') === null ? null : (int) $this->text('max-uses'),
                'max_uses_per_customer' => $this->text('max-uses-per-customer') === null ? null : (int) $this->text('max-uses-per-customer'),
                'starts_at' => $this->text('starts') === null ? null : PromoWindow::read((string) $this->text('starts')),
                'ends_at' => $this->text('ends') === null ? null : PromoWindow::read((string) $this->text('ends')),
                'stackable' => (bool) $this->option('stackable'),
                'include_shipping' => (bool) $this->option('shipping'),
            ], (string) $this->option('actor'));

            $code = $this->text('code');

            if ($code !== null) {
                $promos->addChosenCode((int) $promotion->id, $code, (string) $this->option('actor'));
            }
        } catch (\InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info(sprintf('[avoucher:promo:create] promotion %d "%s" (%s)%s.', $promotion->id, $promotion->name, PromoRule::fromRow($promotion)->offer(),
            $code === null ? '; add codes with avoucher:promo:generate' : ' with the code ' . strtoupper(trim($code))));

        if (($note = PromoWindow::note($this->text('starts'), $this->text('ends'))) !== null) {
            $this->line($note);
        }

        return self::SUCCESS;
    }

    private function money(string $amount, ?string $currency): int
    {
        if ($currency === null) {
            throw new \InvalidArgumentException('Amounts need --currency.');
        }

        try {
            return Money::fromDecimalString($amount, $currency)->amount_minor;
        } catch (\Throwable) {
            throw new \InvalidArgumentException("\"{$amount}\" is not an amount in {$currency}.");
        }
    }

    private function text(string $option): ?string
    {
        $value = $this->option($option);

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /** @return list<string> */
    private function list(string $option): array
    {
        return array_values(array_filter(array_map('trim', explode(',', (string) $this->text($option))), static fn ($v) => $v !== ''));
    }
}
