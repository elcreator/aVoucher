<?php

namespace Elcreator\aVoucher\GiftCards;

use Elcreator\aFina\Commerce\ElectronicReason;
use Elcreator\aFina\Commerce\OrderLine;

/**
 * The gift card part of the configuration. A line sells a gift card when its variant or product
 * SKU is listed in `skus` (case-insensitive) and, with `require_virtual`, it needs no shipping.
 */
final readonly class GiftCardSettings
{
    public const RECIPIENT_FIELDS = ['name' => 'gift_recipient_name', 'email' => 'gift_recipient_email', 'message' => 'gift_message'];

    /**
     * @param list<string> $skus uppercase
     * @param list<string> $issueOn payment ledger kinds
     * @param list<int> $paidStatuses order payment statuses that mean fully paid
     * @param array{name?: string, email?: string, message?: string} $recipientFields
     */
    public function __construct(
        public array $skus = [],
        public bool $requireVirtual = true,
        public array $issueOn = ['final', 'manual'],
        public int $validDays = 0,
        public int $maxPerLine = 50,
        public string $issuer = 'shop',
        public bool $mail = true,
        public int $guestLinkDays = 30,
        public array $recipientFields = [],
        public string $orderSource = 'scommerce',
        public array $paidStatuses = [3],
        public bool $enabled = true,
    ) {
    }

    /** @param array<string, mixed> $config the whole `cms.settings.aVoucher` section */
    public static function fromConfig(array $config): self
    {
        $cards = (array) ($config['gift_cards'] ?? []);
        $delivery = (array) ($config['delivery'] ?? []);
        $skus = array_map(static fn ($sku) => strtoupper(trim((string) $sku)), (array) ($cards['skus'] ?? []));

        return new self(
            array_values(array_unique(array_filter($skus, static fn (string $sku) => $sku !== ''))),
            (bool) ($cards['require_virtual'] ?? true),
            array_values(array_map('strval', (array) ($cards['issue_on'] ?? ['final', 'manual']))),
            max(0, (int) ($cards['valid_days'] ?? 0)),
            max(1, (int) ($cards['max_per_line'] ?? 50)),
            trim((string) ($config['issuer'] ?? 'shop')) ?: 'shop',
            (bool) ($delivery['mail'] ?? true),
            max(1, (int) ($delivery['guest_link_days'] ?? 30)),
            array_filter(array_map('strval', (array) ($cards['recipient_fields'] ?? self::RECIPIENT_FIELDS))),
            trim((string) ($delivery['order_source'] ?? 'scommerce')) ?: 'scommerce',
            array_values(array_map('intval', (array) ($cards['paid_statuses'] ?? [3]))),
            (bool) ($cards['enabled'] ?? true),
        );
    }

    public function isPaid(int $paymentStatus): bool
    {
        return in_array($paymentStatus, $this->paidStatuses, true);
    }

    public function isGiftCard(OrderLine $line): bool
    {
        foreach ([$line->sku, $line->productSku] as $sku) {
            if ($sku !== '' && in_array(strtoupper($sku), $this->skus, true)) {
                return true;
            }
        }

        return false;
    }

    /** The line is delivered electronically as a gift card only when its code goes out by e-mail. */
    public function electronicReason(OrderLine $line): ?string
    {
        return $this->enabled && $this->mail && !$line->requiresShipping && $this->isGiftCard($line) && $this->refusal($line) === null
            ? ElectronicReason::GIFT_CARD
            : null;
    }

    /**
     * The line-level reason the issuer refuses a gift card line, as [failure code, message], in the
     * issuer's order. The currency is checked only when the order's is given.
     *
     * @return array{0: string, 1: string}|null
     */
    public function refusal(OrderLine $line, ?string $orderCurrency = null): ?array
    {
        if ($line->productId <= 0) {
            return [IssueFailure::UNKNOWN_PRODUCT, 'The gift card line names no catalogue product.'];
        }

        if ($this->requireVirtual && $line->requiresShipping) {
            return [IssueFailure::NOT_VIRTUAL, 'The gift card product requires shipping; make it a Virtual product.'];
        }

        if ($orderCurrency !== null && $line->unitPrice->currency !== $orderCurrency) {
            return [IssueFailure::CURRENCY_MISMATCH, "The line is priced in {$line->unitPrice->currency}, the order in {$orderCurrency}."];
        }

        if ($line->unitPrice->amount_minor <= 0) {
            return [IssueFailure::ZERO_AMOUNT, 'The gift card line has no positive unit price.'];
        }

        if (!preg_match('/^\d{1,9}(\.0+)?$/', $line->quantity) || (int) $line->quantity < 1) {
            return [IssueFailure::INVALID_QUANTITY, 'A gift card quantity is a whole number of at least 1.'];
        }

        if ((int) $line->quantity > $this->maxPerLine) {
            return [IssueFailure::QUANTITY_LIMIT, "The line asks for " . (int) $line->quantity . " cards; at most {$this->maxPerLine} are issued per line."];
        }

        return null;
    }
}
