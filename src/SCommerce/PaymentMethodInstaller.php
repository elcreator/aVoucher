<?php

namespace Elcreator\aVoucher\SCommerce;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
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

    private bool $hasMarks = false; // only a found table is cached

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
        // Boot path: decide without a lock or a transaction, and only lock when something must change.
        if ($this->plan($redeemEnabled, $this->raw()) === null) {
            return false;
        }

        // One transaction on the locked row: the marker and the row's flag never diverge.
        return DB::transaction(fn (): bool => $this->syncLocked($redeemEnabled));
    }

    private function syncLocked(bool $redeemEnabled): bool
    {
        $row = $this->raw(true);

        if ($row === null || ($plan = $this->plan($redeemEnabled, $row)) === null) {
            return false;
        }

        $update = $plan['update'];
        $settings = self::settings($row->settings ?? null);

        if ($plan['mark']) {
            DB::table(self::TABLE)->where('payment_method_id', $row->id)->delete();
            DB::table(self::TABLE)->insert([
                'payment_method_id' => $row->id,
                'created_at' => now(),
                'row_updated_at' => $row->updated_at ?? null,
            ]);
        } elseif ($plan['unmark']) {
            DB::table(self::TABLE)->where('payment_method_id', $row->id)->delete();
        }

        if ($plan['unmark'] && array_key_exists(self::MARK, $settings)) {
            unset($settings[self::MARK]); // a mark written by an earlier version
            $update['settings'] = self::encode($settings);
        }

        if ($update !== []) {
            DB::table('s_payment_methods')->where('id', $row->id)->update($update);
        }

        return $plan['update'] !== [];
    }

    /**
     * What a sync must do for this row, or null for nothing. A marker whose recorded `updated_at` no longer matches
     * the row means an administrator saved the row after we switched it off: that is their decision, so it is dropped.
     *
     * @return array{update: array<string, mixed>, mark: bool, unmark: bool}|null
     */
    private function plan(bool $redeemEnabled, ?object $row): ?array
    {
        if ($row === null) {
            return null;
        }

        $hasMarks = $this->hasMarks();
        $mark = $hasMarks ? DB::table(self::TABLE)->where('payment_method_id', $row->id)->first() : null;
        $legacy = !empty(self::settings($row->settings ?? null)[self::MARK]);
        $saved = $mark !== null && (string) ($mark->row_updated_at ?? '') !== (string) ($row->updated_at ?? '');
        $ours = ($mark !== null && !$saved) || $legacy;

        if (!$redeemEnabled && $row->active) {
            if (!$hasMarks) {
                return null; // cannot remember that we switched it off: leave the row until the migration ran
            }

            return ['update' => ['active' => false], 'mark' => true, 'unmark' => false];
        }

        if ($redeemEnabled && $ours) {
            return ['update' => ['active' => true], 'mark' => false, 'unmark' => true];
        }

        if ($saved) {
            return ['update' => [], 'mark' => false, 'unmark' => true];
        }

        return null;
    }

    /** The marker table exists once the package migration ran; `--disable` must work before that. */
    private function hasMarks(): bool
    {
        return $this->hasMarks || ($this->hasMarks = Schema::hasTable(self::TABLE));
    }

    private function forget(object $row): void
    {
        if ($this->hasMarks()) {
            DB::table(self::TABLE)->where('payment_method_id', $row->id)->delete();
        }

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
