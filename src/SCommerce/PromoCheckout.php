<?php

namespace Elcreator\aVoucher\SCommerce;

use Elcreator\aFina\Events\CurrencyTable;
use Elcreator\aFina\Events\Money;
use Elcreator\aVoucher\Codes\CodeRepository;
use Elcreator\aVoucher\Promo\AppliedPromo;
use Elcreator\aVoucher\Promo\Basket;
use Elcreator\aVoucher\Promo\BasketLine;
use Elcreator\aVoucher\Promo\DiscountCalculator;
use Elcreator\aVoucher\Promo\PromoRedeemer;
use Elcreator\aVoucher\Promo\PromoRefused;
use Elcreator\aVoucher\Promo\PromoRepository;
use Elcreator\aVoucher\Promo\PromoUsage;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Psr\Log\LoggerInterface;

/**
 * Promo codes on sCommerce orders.
 *
 * sCommerce has no hook that lowers an order's amount before its taxes are resolved (see
 * docs/promo-codes.md). This applies the discount in `sCommerce.BeforeOrderCreate`, the last hook before the
 * order is saved: it lowers `cost` (so payment requests and schedules use the discounted amount),
 * records the per-line split in `meta.avoucher.promo`, sets `totals.discount_gross`, and takes
 * the tax part of the discount off the tax data a tax listener supplied. A code that no longer
 * applies stops the order with a message instead of charging the full price.
 *
 * The order events then bind the uses to the order and count them once it is paid.
 */
final class PromoCheckout
{
    public const ORDER_SOURCE = 'scommerce';
    public const META_KEY = 'avoucher';

    /** sOrder::PAYMENT_STATUS_PAID and sOrder::ORDER_STATUS_CANCELED, when the model does not define them. */
    private const PAID = 3;
    private const CANCELED = 9;

    /** @param class-string<Model> $orderModel */
    public function __construct(
        private string $orderModel,
        private PromoRedeemer $redeemer,
        private PromoUsage $usage,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * `sCommerce.BeforeOrderCreate`. Throws PromoRefused (an InvalidArgumentException, which
     * checkout and quick orders answer with its message) when a code no longer applies.
     *
     * @param array{order: Model, data?: array, source?: string} $payload
     */
    public function beforeCreate(array $payload): void
    {
        $order = $payload['order'] ?? null;
        $promos = $order instanceof Model ? $this->redeemer->active() : [];

        if ($promos === []) {
            return;
        }

        // The uses are bound to the order through meta; without the column they could never be counted.
        if (method_exists($order, 'hasOptionalColumn') && !$order->hasOptionalColumn('meta')) {
            $this->logger->error('aVoucher cannot apply promo codes: the sCommerce order meta column is missing; run the sCommerce migrations.');

            throw self::refused(PromoRedeemer::INVALID);
        }

        $basket =$this->basketFromOrder($order, self::needsCategories($promos));
        $user = is_array($order->getAttribute('user_info')) ? $order->getAttribute('user_info') : [];
        $customerKey = $this->redeemer->customerKey((int) $order->getAttribute('user_id'), is_string($user['email'] ?? null) ? $user['email'] : null);
        $sessionHash = $this->redeemer->sessionHash();
        $minutes = $this->redeemer->settings()->holdMinutes;
        $codes = [];
        $lines = [];
        $shipping = 0;

        foreach ($this->redeemer->price($basket, $promos) as ['promo' => $promo, 'discount' => $discount]) {
            // The code itself may have been voided or have expired since it was entered.
            $code = DB::table('avoucher_codes')->where('id', $promo->use->code_id)->first();

            if (!PromoRepository::running($promo->promotion) || $code === null || !CodeRepository::usable($code)) {
                throw self::refused(PromoRedeemer::INVALID);
            }

            if (!$discount->ok()) {
                throw self::refused((string) $discount->refusal);
            }

            try {
                $use = $this->usage->confirm((string) $promo->use->uuid, $sessionHash, $customerKey, $discount->totalMinor(), $basket->currency, $minutes,
                    (string) $order->getAttribute('identifier'));
            } catch (PromoRefused $e) {
                throw self::refused($e->errorCode);
            }

            if ($use->uuid !== $promo->use->uuid) {
                // The reservation had expired and was taken again under a new id.
                $this->redeemer->session()->forgetPromos([(string) $promo->use->uuid]);
                $this->redeemer->session()->addPromo((string) $use->uuid);
            }

            foreach ($discount->lines as $key => $minor) {
                $lines[(string) $key] = ($lines[(string) $key] ?? 0) + $minor;
            }

            $shipping += $discount->shippingMinor;
            $codes[] = [
                'use' => (string) $use->uuid,
                'promotion' => (string) $promo->promotion->uuid,
                'name' => (string) $promo->promotion->name,
                'code' => $promo->label,
                'offer' => $promo->rule()->offer(),
                'discount' => self::decimal($discount->totalMinor(), $basket->currency),
            ];
        }

        $this->write($order, $basket, $codes, $lines, $shipping);
    }

    /**
     * `sCommerce.OrderCreated` and `sCommerce.OrderPaymentStatusChanged`, or with `$cancelled`
     * `sCommerce.OrderCancelled` and `sCommerce.OrderDeleted`: binds the order's uses to it,
     * counts them once it is paid, gives them back when it is cancelled. Idempotent; never throws.
     */
    public function onOrderEvent(array $payload, bool $cancelled = false): void
    {
        $orderId = (string) ($payload['orderId'] ?? '');

        if ($orderId === '') {
            return;
        }

        try {
            $order = $payload['order'] ?? null;
            $uses = $order instanceof Model ? self::metaUses($order) : [];
            $environment = ($payload['environment'] ?? CodeRepository::LIVE) === CodeRepository::TEST ? CodeRepository::TEST : CodeRepository::LIVE;

            foreach ($uses as $uuid) {
                $this->usage->attach($uuid, self::ORDER_SOURCE, $orderId, $environment);
            }

            if ($uses !== []) {
                $this->redeemer->session()->forgetPromos($uses);
            }

            if ($cancelled) {
                $this->usage->cancelOrder(self::ORDER_SOURCE, $orderId);
            } elseif ((int) ($payload['paymentStatus'] ?? -1) === $this->paidStatus()) {
                $this->usage->useOrder(self::ORDER_SOURCE, $orderId);
            }
        } catch (\Throwable $e) {
            $this->logger->warning('aVoucher could not update the promo code uses of a sCommerce order.', ['order' => $orderId, 'exception' => $e::class]);
        }
    }

    /**
     * Catches up with order events that were missed (they are not durable): uses of paid orders
     * are counted, those of cancelled or deleted orders given back.
     *
     * @return array{used: int, cancelled: int}
     */
    public function reconcile(): array
    {
        $result = ['used' => 0, 'cancelled' => 0];
        $after = 0;

        // Orders saved with a discount whose OrderCreated never arrived: bind their uses first.
        while (($unbound = $this->usage->unboundOrders(200, $after)) !== []) {
            foreach ($unbound as $row) {
                $after = $row['id'];
                $order = $this->orders()->where('identifier', $row['order_ref'])->first();

                if ($order !== null) {
                    $this->usage->attach($row['uuid'], self::ORDER_SOURCE, (string) $order->getKey(), GiftCardCheckout::environment($order));
                }
            }
        }

        $after = 0;

        while (($open = $this->usage->openOrders(200, $after)) !== []) {
            foreach ($open as $row) {
                $after = $row['id'];

                if ($row['source'] !== self::ORDER_SOURCE) {
                    continue;
                }

                $order = $this->orders()->whereKey($row['local_id'])->first();

                if ($order === null || $order->getAttribute('deleted_at') !== null || (int) $order->getAttribute('status') === $this->canceledStatus()) {
                    $result['cancelled'] += $this->usage->cancelOrder(self::ORDER_SOURCE, $row['local_id']);
                } elseif ((int) $order->getAttribute('payment_status') === $this->paidStatus()) {
                    $result['used'] += $this->usage->useOrder(self::ORDER_SOURCE, $row['local_id']);
                }
            }
        }

        return $result;
    }

    /** Orders including soft-deleted ones. */
    private function orders(): \Illuminate\Database\Eloquent\Builder
    {
        $query = (new $this->orderModel())->newQuery();

        return method_exists($query, 'withTrashed') ? $query->withTrashed() : $query;
    }

    /** The current cart as a basket (no shipping yet), for the code field; null without a cart. */
    public function basketFromCart(): ?Basket
    {
        $cart = 'Seiger\sCommerce\Facades\sCart';
        $shop = 'Seiger\sCommerce\Facades\sCommerce';

        if (!class_exists($cart) || !class_exists($shop)) {
            return null;
        }

        $mini = $cart::getMiniCart();
        $items = is_array($mini['items'] ?? null) ? $mini['items'] : [];

        return $items === [] ? null : $this->basket(array_values($items), strtoupper((string) $shop::currentCurrency()), 0, null, self::needsCategories($this->redeemer->active()));
    }

    public function basketFromOrder(Model $order, bool $categories = true): Basket
    {
        $products = $order->getAttribute('products');
        $delivery = $order->getAttribute('delivery_info');
        $totals = $order->getAttribute('totals');
        $currency = strtoupper((string) $order->getAttribute('currency'));
        $shipping = is_array($delivery) && is_numeric($delivery['cost'] ?? null) ? self::minor((float) $delivery['cost'], $currency) : 0;
        $shippingRate = is_array($totals) && is_numeric($totals['shipping_tax_rate'] ?? null) ? (float) $totals['shipping_tax_rate'] : null;

        return $this->basket(is_array($products) ? array_values($products) : [], $currency, $shipping, $shippingRate, $categories);
    }

    /** @param list<mixed> $items order or cart lines */
    private function basket(array $items, string $currency, int $shipping, ?float $shippingRate, bool $categories): Basket
    {
        $productIds = [];

        foreach ($items as $item) {
            if (is_array($item)) {
                $productIds[] = (int) ($item['product_id'] ?? $item['id'] ?? 0);
            }
        }

        $categoryMap = $categories ? $this->categories($productIds) : [];
        $lines = [];
        $seen = [];

        foreach ($items as $index => $item) {
            if (!is_array($item)) {
                continue;
            }

            $productId = (int) ($item['product_id'] ?? $item['id'] ?? 0);
            $key = is_string($item['line_key'] ?? null) && $item['line_key'] !== '' ? $item['line_key'] : $productId . ':' . (int) ($item['option_id'] ?? 0);
            // A manager may add the same product twice; the index keeps such lines apart.
            $key = isset($seen[$key]) ? $key . '#' . $index : $key;
            $seen[$key] = true;
            $skus = array_values(array_unique(array_filter(array_map(static fn ($sku) => strtoupper(trim((string) $sku)), [$item['sku'] ?? '', $item['product_sku'] ?? '']), static fn ($sku) => $sku !== '')));

            $lines[] = new BasketLine(
                $key,
                $skus,
                max(0, self::minor(self::lineSum($item), $currency)),
                $this->redeemer->settings()->isGiftCard($skus),
                $categoryMap[$productId] ?? [],
                is_numeric($item['tax_rate'] ?? null) ? (float) $item['tax_rate'] : null,
                !array_key_exists('prices_include_tax', $item) || (bool) $item['prices_include_tax'],
            );
        }

        return new Basket($currency, $lines, $shipping, $shippingRate);
    }

    /**
     * Lowers the order: `cost`, the per-line split in `meta.avoucher.promo`, `totals.discount_gross`
     * and, where a tax listener supplied line rates, the tax part of the discount.
     *
     * @param list<array<string, string>> $codes
     * @param array<string, int> $lines
     */
    private function write(Model $order, Basket $basket, array $codes, array $lines, int $shipping): void
    {
        $currency = $basket->currency;
        $total = array_sum($lines) + $shipping;
        $before = self::minor((float) $order->getAttribute('cost'), $currency);
        $after = max(0, $before - $total);
        $byKey = [];

        foreach ($basket->lines as $line) {
            $byKey[$line->key] = $line;
        }

        $split = [];
        $taxKnown = true;
        $taxMinor = 0;

        foreach ($lines as $key => $minor) {
            $line = $byKey[$key] ?? null;
            $part = $line === null ? null : DiscountCalculator::split($minor, $line->taxRate, $line->pricesIncludeTax);
            $taxKnown = $taxKnown && $part !== null;
            $taxMinor += $part['tax'] ?? 0;
            $split[$key] = ['discount' => self::decimal($minor, $currency)] + ($part === null ? [] : [
                'discount_net' => self::decimal($part['net'], $currency),
                'tax_rate' => $line->taxRate,
            ]);
        }

        if ($shipping > 0) {
            $part = DiscountCalculator::split($shipping, $basket->shippingTaxRate);
            $taxKnown = $taxKnown && $part !== null;
            $taxMinor += $part['tax'] ?? 0;
        }

        $order->setAttribute('cost', (float) self::decimal($after, $currency));

        $meta = $order->getAttribute('meta');
        $meta = is_array($meta) ? $meta : (is_string($meta) && $meta !== '' ? (array) json_decode($meta, true) : []);
        $meta[self::META_KEY]['promo'] = [
            'uses' => array_column($codes, 'use'),
            'codes' => $codes,
            'lines' => $split,
            'shipping' => self::decimal($shipping, $currency),
            'total' => self::decimal($total, $currency),
            'cost_before' => self::decimal($before, $currency),
            'currency' => $currency,
            'tax_adjusted' => false,
        ];

        $totals = $order->getAttribute('totals');
        $hasTotals = !method_exists($order, 'hasOptionalColumn') || $order->hasOptionalColumn('totals');

        if ($hasTotals) {
            $totals = is_array($totals) ? $totals : [];
            $totals['discount_gross'] = round((float) ($totals['discount_gross'] ?? 0) + $total / (10 ** self::exponent($currency)), 4);

            if (array_key_exists('grand_total', $totals)) {
                $totals['grand_total'] = (float) self::decimal($after, $currency);
            }

            if (array_key_exists('tax_total', $totals)) {
                if ($taxKnown) {
                    $totals['tax_total'] = round((float) $totals['tax_total'] - $taxMinor / (10 ** self::exponent($currency)), 4);
                    $order->setAttribute('products', $this->lowerLineTaxes($order->getAttribute('products'), $basket, $lines, $currency));
                    $meta[self::META_KEY]['promo']['tax_adjusted'] = true;
                } else {
                    $this->logger->warning('aVoucher lowered a sCommerce order by a promo code but could not take the tax part off its tax data: a discounted line has no tax rate.');
                }
            }

            $order->setAttribute('totals', $totals);
        }

        $order->setAttribute('meta', $meta);
    }

    /** Lowers `tax_amount` of the discounted lines by the tax part of their discount. */
    private function lowerLineTaxes(mixed $products, Basket $basket, array $lines, string $currency): mixed
    {
        if (!is_array($products)) {
            return $products;
        }

        $index = 0;

        foreach ($products as $position => $product) {
            if (!is_array($product)) {
                continue;
            }

            $line = $basket->lines[$index] ?? null;
            $index++;
            $minor = $line === null ? 0 : ($lines[$line->key] ?? 0);
            $part = $minor > 0 ? DiscountCalculator::split($minor, $line->taxRate, $line->pricesIncludeTax) : null;

            if ($part !== null && is_numeric($product['tax_amount'] ?? null)) {
                $products[$position]['tax_amount'] = round((float) $product['tax_amount'] - $part['tax'] / (10 ** self::exponent($currency)), 4);
            }
        }

        return $products;
    }

    /**
     * Category ids of products, including the parent categories (EVO resources).
     *
     * @param list<int> $productIds
     * @return array<int, list<int>>
     */
    private function categories(array $productIds): array
    {
        $productIds = array_values(array_unique(array_filter($productIds)));

        if ($productIds === [] || !Schema::hasTable('s_product_category')) {
            return [];
        }

        $map = [];

        foreach (DB::table('s_product_category')->whereIn('product', $productIds)->get(['product', 'category']) as $row) {
            $map[(int) $row->product][] = (int) $row->category;
        }

        $parents = [];

        if (Schema::hasTable('site_content')) {
            $level = array_values(array_unique(array_merge([], ...array_values($map))));

            for ($depth = 0; $depth < 10 && $level !== []; $depth++) {
                $next = [];

                foreach (DB::table('site_content')->whereIn('id', $level)->where('parent', '>', 0)->get(['id', 'parent']) as $row) {
                    $parents[(int) $row->id] = (int) $row->parent;
                    $next[] = (int) $row->parent;
                }

                $level = array_values(array_diff(array_unique($next), array_keys($parents)));
            }
        }

        foreach ($map as $product => $ids) {
            $all = $ids;

            foreach ($ids as $id) {
                for ($depth = 0, $at = $id; $depth < 10 && isset($parents[$at]); $depth++) {
                    $at = $parents[$at];
                    $all[] = $at;
                }
            }

            $map[$product] = array_values(array_unique($all));
        }

        return $map;
    }

    /** @param list<AppliedPromo> $promos */
    private static function needsCategories(array $promos): bool
    {
        foreach ($promos as $promo) {
            if ($promo->rule()->categoryIds !== []) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    private static function metaUses(Model $order): array
    {
        $meta = $order->getAttribute('meta');
        $meta = is_string($meta) ? json_decode($meta, true) : $meta;
        $uses = is_array($meta) ? ($meta[self::META_KEY]['promo']['uses'] ?? []) : [];

        return is_array($uses) ? array_values(array_filter($uses, 'is_string')) : [];
    }

    /** The line total without deposit: `sumAsFloat`, else price times quantity (measured lines by sCommerce's own rule). */
    private static function lineSum(array $item): float
    {
        if (is_numeric($item['sumAsFloat'] ?? null)) {
            return (float) $item['sumAsFloat'];
        }

        $price = 0.0;

        foreach (['priceNumber', 'priceAsFloat', 'price'] as $key) {
            if (is_numeric($item[$key] ?? null)) {
                $price = (float) $item[$key];
                break;
            }
        }

        $measured = 'Seiger\sCommerce\Services\MeasuredQuantity';

        return class_exists($measured) ? (float) $measured::lineSum($item, $price) : $price * (int) ($item['quantity'] ?? 1);
    }

    private static function refused(string $code): PromoRefused
    {
        return new PromoRefused($code, true);
    }

    private function paidStatus(): int
    {
        return defined($this->orderModel . '::PAYMENT_STATUS_PAID') ? (int) constant($this->orderModel . '::PAYMENT_STATUS_PAID') : self::PAID;
    }

    private function canceledStatus(): int
    {
        return defined($this->orderModel . '::ORDER_STATUS_CANCELED') ? (int) constant($this->orderModel . '::ORDER_STATUS_CANCELED') : self::CANCELED;
    }

    private static function exponent(string $currency): int
    {
        return CurrencyTable::exponent($currency) ?? 2;
    }

    private static function minor(float $amount, string $currency): int
    {
        return (int) round($amount * 10 ** self::exponent($currency));
    }

    private static function decimal(int $minor, string $currency): string
    {
        return CurrencyTable::exponent($currency) === null ? number_format($minor / 100, 2, '.', '') : (new Money($minor, $currency))->toDecimalString();
    }
}
