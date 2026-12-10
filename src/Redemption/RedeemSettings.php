<?php

namespace Elcreator\aVoucher\Redemption;

/** The `redeem` part of the configuration. */
final readonly class RedeemSettings
{
    public function __construct(
        public int $holdMinutes = 30,
        public int $maxCards = 3,
        public int $sessionAttempts = 5,
        public int $sessionMinutes = 15,
        public int $ipAttempts = 20,
        public int $ipMinutes = 60,
        public bool $creditOnCancel = true,
        public string $restUrl = '',
        public bool $enabled = true,
    ) {
    }

    /** @param array<string, mixed> $config the whole `cms.settings.aVoucher` section */
    public static function fromConfig(array $config): self
    {
        $redeem = (array) ($config['redeem'] ?? []);
        $session = (array) ($redeem['attempts']['session'] ?? []);
        $ip = (array) ($redeem['attempts']['ip'] ?? []);

        return new self(
            max(1, (int) ($redeem['hold_minutes'] ?? 30)),
            max(1, (int) ($redeem['max_cards'] ?? 3)),
            max(1, (int) ($session['max'] ?? 5)),
            max(1, (int) ($session['minutes'] ?? 15)),
            max(1, (int) ($ip['max'] ?? 20)),
            max(1, (int) ($ip['minutes'] ?? 60)),
            (bool) ($redeem['credit_on_cancel'] ?? true),
            trim((string) ($redeem['rest_url'] ?? '')),
            (bool) ($redeem['enabled'] ?? true),
        );
    }
}
