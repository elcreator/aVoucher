<?php

namespace Elcreator\aVoucher\SCommerce;

use Illuminate\Console\Command;

/** Adds the "Gift card" sCommerce payment method; repeating it changes nothing. */
class InstallPaymentMethodCommand extends Command
{
    protected $signature = 'avoucher:giftcards:payment-method
        {--inactive : Create the row switched off}
        {--disable : Switch the existing row off (use together with AVOUCHER_REDEEM=false)}
        {--position= : List position; default after the last method}
        {--title= : English title; default "Gift card"}';

    protected $description = 'Add the gift card payment method to sCommerce (idempotent).';

    public function handle(PaymentMethodInstaller $installer): int
    {
        if ($this->option('disable')) {
            $this->info($installer->deactivate() ? '[avoucher:giftcards:payment-method] giftcard deactivated.' : '[avoucher:giftcards:payment-method] no giftcard row.');

            return self::SUCCESS;
        }

        $options = ['active' => !$this->option('inactive')];

        if ($this->option('position') !== null) {
            $options['position'] = (int) $this->option('position');
        }

        if (is_string($this->option('title')) && trim($this->option('title')) !== '') {
            $options['title'] = ['en' => trim($this->option('title'))];
        }

        $row = $installer->install($options);
        $this->info(sprintf('[avoucher:giftcards:payment-method] %s %s (id %d, %s).', $row['created'] ? 'created' : 'exists', $row['key'], $row['id'], $row['active'] ? 'active' : 'inactive'));

        return self::SUCCESS;
    }
}
