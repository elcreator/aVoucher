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
use Elcreator\aVoucher\Codes\CodeStatus;
use Elcreator\aVoucher\GiftCards\GiftCardRepository;
use Elcreator\aVoucher\GiftCards\GiftCardSettings;
use Illuminate\Container\Container;
use Illuminate\Contracts\View\Factory as ViewFactory;

/**
 * The gift card tab of aFina's manager module: the search of one card, which a person voids or classifies here,
 * the expired cards that still owe money, the release of one of them, the proposed treatment rules a person decides, and the approved ones. It reads and changes through the same Operations as the agent tools.
 */
final class VoucherTab
{
    public const KEY = 'vouchers';
    public const LABEL = 'aVoucher::global.tab_vouchers';
    /** `release` is the id of the card whose release is asked for, `card` of the one opened, `last4` what was searched. */
    public const FILTERS = ['page', 'rules_page', 'release', 'card', 'last4', 'found_page'];
    public const LAST4 = '/^[0-9A-Za-z]{4}$/D';
    public const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD';

    public function __construct(private Container $app)
    {
    }

    public static function operations(Container $app): Operations
    {
        return new Operations($app, Access::current(Access::MANAGER), new ManagerGate());
    }

    /**
     * Only filters of the expected shape: each one is repeated in the links and forms of the page, so a full code
     * somebody put into the address must not stay.
     *
     * @param array<string, string> $filters
     * @return array<string, string>
     */
    public static function clean(array $filters): array
    {
        return array_filter($filters, static fn (string $value, string $key) => preg_match(match ($key) {
            'release', 'card' => self::UUID,
            'last4' => self::LAST4,
            default => '/^\d{1,6}$/D',
        }, $value) === 1, ARRAY_FILTER_USE_BOTH);
    }

    /** @param array<string, string> $filters */
    public function render(array $filters, Ui $ui): string
    {
        $filters = self::clean($filters);
        $ui = new Ui($this->app->bound('translator') ? $this->app->make('translator') : null, $ui->moduleUrl, $ui->csrf, $ui->tab, $filters);
        $operations = self::operations($this->app);
        $manage = Access::current(Access::MANAGER)->can(Permissions::MANAGE);
        $list = self::cards($operations, ['expired' => true], 'expired_owing', max(1, (int) ($filters['page'] ?? 1)));
        $found = isset($filters['last4']) ? self::cards($operations, ['last4' => $filters['last4']], 'found', max(1, (int) ($filters['found_page'] ?? 1))) : null;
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
            'last4' => $filters['last4'] ?? '',
            'found' => $found,
            'foundPages' => $found === null ? 1 : max(1, (int) ceil($found['found'] / Operations::CARD_LIMIT)),
            'state' => self::state(...),
            'opened' => isset($filters['card']) ? self::opened($operations, $filters['card']) : null,
            'known' => Treatment::KNOWN,
            'release' => $manage && ($filters['release'] ?? '') !== '' ? $this->release($filters['release']) : null,
            'rules' => $rules,
            'proposals' => $operations->treatmentProposals(['open' => true]),
            'unclassified' => $this->app->make(GiftCardRepository::class)->countUnclassified(null),
            'treatments' => Treatment::ALL,
            'issuer' => $this->app->make(GiftCardSettings::class)->issuer,
        ])->render();
    }

    /**
     * @param array<string, mixed> $which
     * @param string $total the key of the answer that counts the cards of all pages
     * @return array<string, mixed> the page asked for, or the last one when it is empty by now
     */
    private static function cards(Operations $operations, array $which, string $total, int $page): array
    {
        $list = $operations->giftcards($which + ['page' => $page, 'journal' => false]);

        return $list['cards'] === [] && $list[$total] > 0
            ? $operations->giftcards($which + ['page' => (int) ceil($list[$total] / Operations::CARD_LIMIT), 'journal' => false])
            : $list;
    }

    /** @return array{card: array<string, mixed>|null, owed_minor?: int, owed?: string, held?: string, blocked?: string} `blocked` says why it cannot be voided */
    private static function opened(Operations $operations, string $uuid): array
    {
        $card = $operations->giftcards(['card' => $uuid, 'journal' => false])['cards'][0] ?? null;

        if ($card === null) {
            return ['card' => null];
        }

        $owed = $card['liability_minor'] ?? $card['balance_minor'];

        return [
            'card' => $card,
            'owed_minor' => $owed,
            'owed' => Expiries::money($owed, $card['currency']),
            'held' => Expiries::money($card['held_minor'], $card['currency']),
            // The checks of Operations::giftcardVoid(), which repeats them under the card lock.
            'blocked' => match (true) {
                $card['status'] !== CodeStatus::ACTIVE => 'void',
                $card['held_minor'] > 0 => 'held',
                $card['balance_minor'] !== $card['nominal_minor'] => 'spent',
                default => '',
            },
        ];
    }

    /** @param array<string, mixed> $card */
    private static function state(array $card): string
    {
        return match (true) {
            $card['status'] !== CodeStatus::ACTIVE => 'void',
            !$card['usable'] => 'expired',
            $card['held_minor'] > 0 => 'held',
            $card['balance_minor'] === $card['nominal_minor'] => 'unused',
            $card['balance_minor'] === 0 => 'spent',
            default => 'partly',
        };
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
