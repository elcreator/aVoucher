<?php

namespace Elcreator\aVoucher\Promo;

/** The `promo` part of the configuration, plus the gift card SKUs that are never discounted. */
final readonly class PromoSettings
{
    /** @param list<string> $giftCardSkus uppercase */
    public function __construct(
        public int $holdMinutes = 30,
        public int $maxCodes = 3,
        public int $generateMax = 10000,
        public array $giftCardSkus = [],
        public string $issuer = 'shop',
    ) {
    }

    /** @param array<string, mixed> $config the whole `cms.settings.aVoucher` section */
    public static function fromConfig(array $config): self
    {
        $promo = (array) ($config['promo'] ?? []);
        $skus = array_map(static fn ($sku) => strtoupper(trim((string) $sku)), (array) ($config['gift_cards']['skus'] ?? []));

        return new self(
            max(1, (int) ($promo['hold_minutes'] ?? 30)),
            max(1, (int) ($promo['max_codes'] ?? 3)),
            max(1, (int) ($promo['generate_max'] ?? 10000)),
            array_values(array_filter($skus, static fn (string $sku) => $sku !== '')),
            (string) ($config['issuer'] ?? 'shop'),
        );
    }

    /** @param list<string> $skus uppercase SKUs of a line */
    public function isGiftCard(array $skus): bool
    {
        return array_intersect($skus, $this->giftCardSkus) !== [];
    }
}
