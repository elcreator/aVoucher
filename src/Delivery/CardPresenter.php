<?php

namespace Elcreator\aVoucher\Delivery;

use Carbon\Carbon;
use Elcreator\aFina\Events\Money;
use Elcreator\aVoucher\Codes\CodeRepository;
use Elcreator\aVoucher\Codes\CodeVault;

/** Turns stored card rows into view data: the full code for the buyer, the last 4 for managers. */
final class CardPresenter
{
    public function __construct(private CodeRepository $codes)
    {
    }

    /**
     * @param list<object> $rows GiftCardRepository rows
     * @return list<array{code: string, amount_minor: int, balance_minor: int, currency: string, amount_text: string, balance_text: string, status: string, expires_at: ?string, test: bool}>
     */
    public function forBuyer(array $rows): array
    {
        return array_map(fn (object $row) => [
            'code' => $this->codes->reveal($row),
            ...self::common($row),
        ], array_values($rows));
    }

    /**
     * @param list<object> $rows GiftCardRepository rows
     * @return list<array{uuid: string, code: string, last4: string, order: string, mailed: bool, environment: string}>
     */
    public function forManager(array $rows): array
    {
        return array_map(static fn (object $row) => [
            'uuid' => (string) $row->uuid,
            'code' => CodeVault::mask((string) $row->code_last4),
            'last4' => (string) $row->code_last4,
            'order' => $row->order_source . ':' . $row->order_local_id,
            'mailed' => $row->mailed_at !== null,
            'environment' => (string) $row->environment,
            ...self::common($row),
        ], array_values($rows));
    }

    /** @return array<string, mixed> */
    private static function common(object $row): array
    {
        $currency = (string) $row->currency;

        return [
            'amount_minor' => (int) $row->amount_minor,
            'balance_minor' => (int) $row->balance_minor,
            'currency' => $currency,
            'amount_text' => self::money((int) $row->amount_minor, $currency),
            'balance_text' => self::money((int) $row->balance_minor, $currency),
            'status' => (string) $row->status,
            'expires_at' => $row->expires_at === null ? null : Carbon::parse($row->expires_at)->toDateString(),
            'test' => $row->environment !== CodeRepository::LIVE,
        ];
    }

    private static function money(int $minor, string $currency): string
    {
        return (new Money($minor, $currency))->toDecimalString() . ' ' . $currency;
    }
}
