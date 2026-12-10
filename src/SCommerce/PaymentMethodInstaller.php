<?php

namespace Elcreator\aVoucher\SCommerce;

use Seiger\sCommerce\Models\sPaymentMethod;

/**
 * Adds the `giftcard` row to `s_payment_methods`, which is where sCheckout loads methods from.
 * Idempotent: a repeated call returns the row and never changes what the admin set.
 */
final class PaymentMethodInstaller
{
    /**
     * @param array{active?: bool, position?: int, title?: array<string, string>} $options used only when the row is created
     * @return array{created: bool, id: int, key: string, active: bool}
     */
    public function install(array $options = []): array
    {
        $row = sPaymentMethod::query()->where('name', GiftCardCheckout::NAME)->where('identifier', '')->first();
        $created = $row === null;

        if ($created) {
            $row = new sPaymentMethod();
            $row->fill([
                'name' => GiftCardCheckout::NAME,
                'class' => GiftCardPaymentMethod::class,
                'identifier' => '',
                'active' => (bool) ($options['active'] ?? true),
                'position' => (int) ($options['position'] ?? ((int) sPaymentMethod::query()->max('position') + 1)),
                'title' => json_encode($options['title'] ?? ['en' => 'Gift card'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'description' => json_encode(['en' => ''], JSON_THROW_ON_ERROR),
            ]);
            $row->save();
        }

        return ['created' => $created, 'id' => (int) $row->getKey(), 'key' => GiftCardCheckout::NAME, 'active' => (bool) $row->active];
    }

    /** Switches the row off so sCommerce stops loading the method; false when there is no row. */
    public function deactivate(): bool
    {
        $row = sPaymentMethod::query()->where('name', GiftCardCheckout::NAME)->where('identifier', '')->first();

        if ($row === null) {
            return false;
        }

        $row->active = false;
        $row->save();

        return true;
    }
}
