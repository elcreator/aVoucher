<?php

namespace Elcreator\aVoucher\Manager;

use Elcreator\aFina\Admin\Access;
use Elcreator\aFina\Manager\Ui;
use Elcreator\aFina\Security\Permissions;
use Elcreator\aVoucher\Accounting\Expiries;
use Elcreator\aVoucher\Accounting\ExpiryRefused;
use Elcreator\aVoucher\Accounting\Treatment;
use Elcreator\aVoucher\Accounting\Treatments;
use Elcreator\aVoucher\Admin\Operations;
use Elcreator\aVoucher\aVoucherServiceProvider;
use Elcreator\aVoucher\GiftCards\GiftCardRepository;
use Elcreator\aVoucher\GiftCards\GiftCardSettings;
use Illuminate\Container\Container;
use Illuminate\Contracts\View\Factory as ViewFactory;

/**
 * The gift card tab of aFina's manager module: the expired cards that still owe money, the release of one of
 * them, the proposed treatment rules a person decides, and the approved ones. It reads and changes through the same Operations as the agent tools.
 */
final class VoucherTab
{
    public const KEY = 'vouchers';
    public const LABEL = 'aVoucher::global.tab_vouchers';
    /** `release` is the id of the card whose release is asked for. */
    public const FILTERS = ['page', 'rules_page', 'release'];

    public function __construct(private Container $app)
    {
    }

    public static function operations(Container $app): Operations
    {
        return new Operations($app, Access::current(Access::MANAGER), new ManagerGate());
    }

    /** @param array<string, string> $filters */
    public function render(array $filters, Ui $ui): string
    {
        $operations = self::operations($this->app);
        $manage = Access::current(Access::MANAGER)->can(Permissions::MANAGE);
        $list = $this->cards($operations, max(1, (int) ($filters['page'] ?? 1)));
        $rules = $operations->treatments(['page' => max(1, (int) ($filters['rules_page'] ?? 1))]);
        $notice = PageNotice::take();

        return $this->app->make(ViewFactory::class)->make('aVoucher::manager.vouchers', [
            'ui' => $ui,
            't' => static fn (string $key, array $replace = []): string => $ui->label('aVoucher::global.' . $key, $replace),
            // aVoucher's own routes, next to aFina's module.
            'action' => substr($ui->moduleUrl, 0, (int) strrpos($ui->moduleUrl, '/') + 1) . md5(aVoucherServiceProvider::NAME) . '/',
            'manage' => $manage,
            'notice' => $notice,
            'old' => $notice['old'] ?? [],
            'list' => $list,
            'pages' => max(1, (int) ceil($list['expired_owing'] / Operations::CARD_LIMIT)),
            'release' => $manage && ($filters['release'] ?? '') !== '' ? $this->release($filters['release']) : null,
            'rules' => $rules,
            'proposals' => $operations->treatmentProposals(['open' => true]),
            'unclassified' => $this->app->make(GiftCardRepository::class)->countUnclassified(null),
            'treatments' => Treatment::ALL,
            'issuer' => $this->app->make(GiftCardSettings::class)->issuer,
        ])->render();
    }

    /** @return array<string, mixed> the page asked for, or the last one when releases emptied it */
    private function cards(Operations $operations, int $page): array
    {
        $list = $operations->giftcards(['expired' => true, 'page' => $page, 'journal' => false]);

        return $list['cards'] === [] && $list['expired_owing'] > 0
            ? $operations->giftcards(['expired' => true, 'page' => (int) ceil($list['expired_owing'] / Operations::CARD_LIMIT), 'journal' => false])
            : $list;
    }

    /** @return array{quote?: array<string, mixed>, unknown?: bool, refused?: string} what the person confirms, or why there is nothing to */
    private function release(string $card): array
    {
        try {
            $quote = $this->app->make(Expiries::class)->quote($card);
        } catch (ExpiryRefused $e) {
            return ['refused' => $e->getMessage()];
        }

        $row = $this->app->make(GiftCardRepository::class)->byUuid($quote['card']);

        return ['quote' => $quote, 'unknown' => !$this->app->make(Treatments::class)->latest((int) $row->id)->known()];
    }
}
