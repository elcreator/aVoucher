<?php

namespace Elcreator\aVoucher\SCommerce;

use Illuminate\Support\Facades\DB;
use Seiger\sCommerce\Models\sPaymentMethod;

/**
 * Adds the `giftcard` row to `s_payment_methods`, which is where sCheckout loads methods from.
 * Idempotent: a repeated call returns the row and never changes what the admin set.
 */
final class PaymentMethodInstaller
{
    private const TABLE = 'avoucher_method_marks';

    /** Legacy marker in the row's `settings` (the sCommerce manager can erase it); still honoured, never written. */
    private const MARK = 'avoucher_auto_off';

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
        return DB::transaction(function (): bool {
            $row = $this->raw(true);

            if ($row === null) {
                return false;
            }

            DB::table('s_payment_methods')->where('id', $row->id)->update(['active' => false]);
            $this->forget($row); // an admin's choice: sync() never switches it back on

            return true;
        });
    }

    /**
     * Keeps the row in step with `redeem.enabled`: sCommerce lists methods from the active rows and
     * does not ask the method class. Off switches an active row off and remembers that we did;
     * on switches it back only then. Returns whether the row changed.
     */
    public function sync(bool $redeemEnabled): bool
    {
        // One transaction on the locked row: the marker and the row's flag never diverge.
        return DB::transaction(fn (): bool => $this->syncLocked($redeemEnabled));
    }

    private function syncLocked(bool $redeemEnabled): bool
    {
        $row = $this->raw(true);

        if ($row === null) {
            return false;
        }

        $settings = self::settings($row->settings ?? null);
        $marked = $this->marked($row->id) || !empty($settings[self::MARK]);

        if (!$redeemEnabled && $row->active) {
            $update = ['active' => false];
            DB::table(self::TABLE)->insertOrIgnore(['payment_method_id' => $row->id, 'created_at' => now()]);
        } elseif ($redeemEnabled && $marked) {
            $update = ['active' => true];
            unset($settings[self::MARK]); // a mark written by an earlier version
            if (isset($row->settings) && array_key_exists(self::MARK, self::settings($row->settings))) {
                $update['settings'] = self::encode($settings);
            }
            DB::table(self::TABLE)->where('payment_method_id', $row->id)->delete();
        } else {
            return false;
        }

        DB::table('s_payment_methods')->where('id', $row->id)->update($update);

        return true;
    }

    private function marked(int|string $id): bool
    {
        return DB::table(self::TABLE)->where('payment_method_id', $id)->exists();
    }

    private function forget(object $row): void
    {
        DB::table(self::TABLE)->where('payment_method_id', $row->id)->delete();
        $settings = self::settings($row->settings ?? null);

        if (isset($settings[self::MARK])) {
            unset($settings[self::MARK]);
            DB::table('s_payment_methods')->where('id', $row->id)->update(['settings' => self::encode($settings)]);
        }
    }

    private function raw(bool $lock = false): ?object
    {
        $query = DB::table('s_payment_methods')->where('name', GiftCardCheckout::NAME)->where('identifier', '');

        return ($lock ? $query->lockForUpdate() : $query)->first();
    }

    /** @return array<string, mixed> */
    private static function settings(mixed $raw): array
    {
        $settings = is_string($raw) ? json_decode($raw, true) : $raw;

        return is_array($settings) ? $settings : [];
    }

    private static function encode(array $settings): string
    {
        return json_encode($settings === [] ? new \stdClass() : $settings, JSON_THROW_ON_ERROR);
    }
}
