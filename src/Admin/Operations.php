<?php

namespace Elcreator\aVoucher\Admin;

use Carbon\Carbon;
use Elcreator\aFina\Commerce\NotFoundException;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Admin\Access;
use Elcreator\aFina\Admin\AdminFailure;
use Elcreator\aFina\Admin\WriteGate;
use Elcreator\aFina\Security\Permissions;
use Elcreator\aVoucher\Accounting\Expiries;
use Elcreator\aVoucher\Accounting\ExpiryRefused;
use Elcreator\aVoucher\Accounting\LiabilityLedger;
use Elcreator\aVoucher\Accounting\Movement;
use Elcreator\aVoucher\Accounting\Proposals;
use Elcreator\aVoucher\Accounting\Treatment;
use Elcreator\aVoucher\Accounting\Treatments;
use Elcreator\aVoucher\aVoucherServiceProvider;
use Elcreator\aVoucher\Codes\CodeExpiry;
use Elcreator\aVoucher\Codes\CodeMask;
use Elcreator\aVoucher\Codes\CodeRepository;
use Elcreator\aVoucher\Codes\CodeType;
use Elcreator\aVoucher\Codes\CodeStatus;
use Elcreator\aVoucher\Codes\CodeVault;
use Elcreator\aVoucher\Codes\DuplicateCode;
use Elcreator\aVoucher\Codes\Journal;
use Elcreator\aVoucher\GiftCards\GiftCardRepository;
use Elcreator\aVoucher\GiftCards\GiftCardSettings;
use Elcreator\aVoucher\GiftCards\IssueFailure;
use Elcreator\aVoucher\Manager\ManagerActions;
use Elcreator\aVoucher\Promo\PromoRepository;
use Elcreator\aVoucher\Promo\PromoRule;
use Elcreator\aVoucher\Promo\PromoSettings;
use Elcreator\aVoucher\Promo\PromoWindow;
use Elcreator\aVoucher\Redemption\GiftCardBalance;
use Illuminate\Container\Container;
use Elcreator\aVoucher\Support\SiteZone;
use Illuminate\Support\Facades\DB;

/**
 * What every aVoucher MCP tool does, as plain methods over aFina's shared admin layer (K23):
 * free of Laravel MCP and eMCP, so permissions, argument checks and the shape of every answer
 * run in the ordinary test suite, and the manager page (Manager\VoucherTab) calls the same methods.
 *
 * The manager is aFina's Access (`getLoginUserID('mgr')`; its channel names it in the journal,
 * `mcp:<id>`); reading needs `afina_view`, changing `afina_manage`; the channel's WriteGate
 * decides whether it may change anything at all. Answers are built from allowlists and never carry a full
 * code: cards by their last 4 characters, generated promo codes not at all (they go to a file on
 * the server), a chosen public promo code as typed. Free text that looks like a code is masked.
 */
final class Operations
{
    public const PAGE_LIMIT = 50;
    public const CARD_LIMIT = 20;
    public const JOURNAL_LIMIT = 20;
    /** Few per page: each open one counts the cards it would classify. */
    public const PROPOSAL_LIMIT = 10;

    /** Where generated promo codes are written, under the site's storage directory. */
    public const EXPORT_DIR = 'avoucher/promo-codes';

    /** Journal data keys an answer may show; anything else (now or added later) stays out. */
    private const JOURNAL_KEYS = ['redemption', 'credit', 'amount_minor', 'currency', 'balance_minor', 'order_source', 'order_local_id',
        'promotion', 'batch', 'count', 'cards', 'reason', 'treatment', 'classification', 'rule'];

    /** Journal keys that hold ids aVoucher wrote (UUIDs): shown as they are, any other value is redacted. */
    private const JOURNAL_ID_KEYS = ['redemption', 'credit', 'batch', 'classification', 'rule'];

    /** Where a person decides, as the refusals name it. */
    private const PAGE = 'aFina module, tab Gift cards';

    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';

    public function __construct(private Container $app, private Access $access, private WriteGate $gate)
    {
    }

    /** Changes with the package version, so connected clients re-read the tool definitions after an update. */
    public static function revision(): string
    {
        return 'avoucher-' . aVoucherServiceProvider::VERSION;
    }

    /** Free text with every aVoucher code replaced; ids and order numbers stay. */
    public static function redact(string $text): string
    {
        return CodeMask::redact($text);
    }

    // ---------------------------------------------------------------- reads

    /** @param array<string, mixed> $a */
    public function giftcards(array $a): array
    {
        $this->access->require(Permissions::VIEW);
        $order = $this->text($a, 'order', 64);
        $last4 = $this->text($a, 'last4', 64);
        $card = strtolower($this->text($a, 'card', 64));
        $review = $this->flag($a, 'review');
        $expired = $this->flag($a, 'expired');
        $environment = $this->environment($a);

        if ((int) ($order !== '') + (int) ($last4 !== '') + (int) ($card !== '') + (int) $review + (int) $expired !== 1) {
            throw AdminFailure::invalid('order', 'Give one of order (the order id), last4 (the last 4 characters of the card code), card (the card id), review=true (cards whose treatment is unknown) or expired=true (expired cards that still owe money).');
        }

        $cards = $this->app->make(GiftCardRepository::class);
        $extra = [];

        if ($review) {
            $rows = $cards->unclassified($environment, self::CARD_LIMIT + 1);
            $extra = ['unclassified' => $cards->countUnclassified($environment)];
        } elseif ($expired) {
            $page = $this->int($a, 'page', 1, 1, 100000);
            $rows = $cards->expiredOwing($environment, self::CARD_LIMIT + 1, ($page - 1) * self::CARD_LIMIT);
            $extra = ['page' => $page, 'expired_owing' => $cards->countExpiredOwing($environment),
                'expiry_release' => $this->app->make(Expiries::class)->automatic() ? Expiries::AUTOMATIC : Expiries::MANUAL];
        } elseif ($order !== '') {
            $rows = $cards->forOrder($this->orderSource($a), $order, $environment);
        } elseif ($card !== '') {
            // Never echoed, as last4 below.
            if (preg_match(self::UUID, $card) !== 1) {
                throw AdminFailure::invalid('card', 'card is the card id (uuid), never the code.');
            }

            $row = $cards->byUuid($card);
            $rows = $row === null || ($environment !== null && $row->environment !== $environment) ? [] : [$row];
        } else {
            // Never echoed: an argument that is longer may be a whole code.
            if (preg_match('/^[0-9A-Za-z]{4}$/D', $last4) !== 1) {
                throw AdminFailure::invalid('last4', 'last4 is exactly the last 4 characters of the code, such as WP4C; never send the whole code.');
            }

            $page = $this->int($a, 'page', 1, 1, 100000);
            $rows = $cards->forLast4($last4, $environment, self::CARD_LIMIT + 1, ($page - 1) * self::CARD_LIMIT);
            $extra = ['page' => $page, 'found' => $cards->countLast4($last4, $environment)];
        }

        $truncated = count($rows) > self::CARD_LIMIT;
        $journal = !array_key_exists('journal', $a) || $this->flag($a, 'journal');

        return [
            'cards' => array_map(fn (object $row) => $this->card($row, $journal), array_slice($rows, 0, self::CARD_LIMIT)),
            'truncated' => $truncated,
        ] + $extra;
    }

    /** @param array<string, mixed> $a */
    public function treatments(array $a): array
    {
        if ($this->flag($a, 'proposals')) {
            return $this->treatmentProposals($a);
        }

        $this->access->require(Permissions::VIEW);
        $entity = $this->text($a, 'entity', 64);
        $page = $this->int($a, 'page', 1, 1, 100000);
        $rows = $this->app->make(Treatments::class)->rules($entity === '' ? null : $entity, self::PAGE_LIMIT + 1, ($page - 1) * self::PAGE_LIMIT);

        return [
            'rules' => array_map(fn (object $row) => $this->rule($row), array_slice($rows, 0, self::PAGE_LIMIT)),
            'page' => $page,
            'truncated' => count($rows) > self::PAGE_LIMIT,
        ];
    }

    /**
     * Proposed rules: with `open` those that wait for a person, oldest first; else all, newest first.
     *
     * @param array<string, mixed> $a
     */
    public function treatmentProposals(array $a): array
    {
        $this->access->require(Permissions::VIEW);
        $entity = $this->text($a, 'entity', 64);
        $entity = $entity === '' ? null : $entity;
        $page = $this->int($a, 'page', 1, 1, 100000);
        $proposals = $this->app->make(Proposals::class);
        $rows = $proposals->list($this->flag($a, 'open'), $entity, self::PROPOSAL_LIMIT + 1, ($page - 1) * self::PROPOSAL_LIMIT);

        return [
            'proposals' => array_map(fn (object $row) => $this->proposal($row), array_slice($rows, 0, self::PROPOSAL_LIMIT)),
            'open' => $proposals->countOpen($entity),
            'page' => $page,
            'truncated' => count($rows) > self::PROPOSAL_LIMIT,
        ];
    }

    /** @param array<string, mixed> $a */
    public function promos(array $a): array
    {
        $this->access->require(Permissions::VIEW);
        [$page, $limit] = $this->paging($a);
        $status = $this->text($a, 'status', 16);

        if ($status !== '' && !in_array($status, [PromoRepository::ACTIVE, PromoRepository::DISABLED], true)) {
            throw AdminFailure::invalid('status', 'The status is active or disabled.');
        }

        $query = DB::table('avoucher_promotions')->when($status !== '', static fn ($q) => $q->where('status', $status));
        $total = (clone $query)->count();
        $rows = $query->orderByDesc('id')->offset(($page - 1) * $limit)->limit($limit)->get();
        $codes = DB::table('avoucher_promo_codes')->whereIn('promotion_id', $rows->pluck('id')->all())
            ->selectRaw('promotion_id, count(*) as n')->groupBy('promotion_id')->pluck('n', 'promotion_id');
        $public = DB::table('avoucher_promo_codes')->whereIn('promotion_id', $rows->pluck('id')->all())->whereNotNull('display')
            ->orderBy('code_id')->get(['promotion_id', 'display'])->groupBy('promotion_id');

        return [
            'promotions' => $rows->map(fn (object $row) => $this->promotion($row) + [
                'codes' => (int) ($codes[$row->id] ?? 0),
                'public_codes' => isset($public[$row->id]) ? $public[$row->id]->pluck('display')->map(static fn ($d) => (string) $d)->all() : [],
            ])->all(),
            'page' => $page,
            'limit' => $limit,
            'total' => $total,
        ];
    }

    /** @param array<string, mixed> $a */
    public function promoStats(array $a): array
    {
        $this->access->require(Permissions::VIEW);
        $id = $this->int($a, 'promotion', 0, 0, PHP_INT_MAX);
        $promos = $this->app->make(PromoRepository::class);

        if ($id > 0 && $promos->find($id) === null) {
            throw AdminFailure::notFound('No promotion with that id; list them with avoucher.promos.');
        }

        $stats = $promos->stats($id > 0 ? $id : null);

        return ['promotions' => array_map(static fn (array $row) => [
            'id' => $row['id'],
            'uuid' => $row['uuid'],
            'name' => $row['name'],
            'status' => $row['status'],
            'discount' => $row['discount'],
            'codes' => $row['codes'],
            'single_use_codes' => $row['single_use_codes'],
            'public_codes' => $row['public_codes'],
            'used' => $row['used'],
            'reserved' => $row['reserved'],
            'max_uses' => $row['max_uses'],
            'max_uses_per_customer' => $row['max_uses_per_customer'],
            'test_orders' => $row['test_orders'],
            'given' => $row['given'],
            'starts_at' => self::time($row['starts_at']),
            'ends_at' => self::time($row['ends_at']),
            'time_zone' => $row['day_zone'],
            'unclear_times' => $row['unclear'],
        ], array_slice($stats, 0, self::PAGE_LIMIT))];
    }

    // ---------------------------------------------------------------- writes

    /** @param array<string, mixed> $a */
    public function giftcardResend(array $a): array
    {
        $this->writeGate();
        $this->access->require(Permissions::MANAGE);
        $order = $this->required($a, 'order', 64);
        $source = $this->orderSource($a);
        $reason = $this->reason($a);
        $rows = $this->app->make(GiftCardRepository::class)->forOrder($source, $order);

        if ($rows === []) {
            throw AdminFailure::notFound('That order has no gift cards; look them up with avoucher.giftcards.');
        }

        try {
            // To the buyer or the recipient named at checkout, never to an address from the agent.
            $sent = $this->app->make(ManagerActions::class)->resend($source, $order, $this->access->actorId());
        } catch (NotFoundException) {
            throw AdminFailure::notFound('The order source does not know that order any more.');
        } catch (IssueFailure $e) {
            throw new AdminFailure('avoucher.resend_failed', 'The email could not be sent (' . $e->errorCode . '); try again later or check the mail and order source settings.',
                $e->retryable ? 503 : 422);
        }

        $this->app->make(Journal::class)->record(null, 'mcp_resend', $this->access->actorId(),
            ['order_source' => $source, 'order_local_id' => $order, 'cards' => $sent, 'reason' => $reason]);

        return [
            'order' => ['source' => $source, 'id' => $order],
            'emailed' => $sent,
            'active_cards' => count(array_filter($rows, static fn (object $row) => $row->status === CodeStatus::ACTIVE)),
        ];
    }

    /** @param array<string, mixed> $a */
    public function promoCreate(array $a): array
    {
        $this->writeGate();
        $this->access->require(Permissions::MANAGE);
        $reason = $this->reason($a);
        $data = $this->promotionData($a);
        $chosen = $this->text($a, 'code', 64);
        $count = $this->int($a, 'generate', 0, 0, PHP_INT_MAX);
        $max = $this->app->make(PromoSettings::class)->generateMax;

        if ($count > $max) {
            throw AdminFailure::invalid('generate', "Generate at most {$max} codes at a time.");
        }

        $promos = $this->app->make(PromoRepository::class);
        $actor = $this->access->actorId();
        // The code key is created outside any transaction (KeyStore), so before the one below.
        $this->app->make(CodeRepository::class)->warmUp();

        try {
            // One transaction: a taken public code leaves no promotion behind that a retry would duplicate.
            [$promotion, $code] = DB::transaction(function () use ($promos, $data, $chosen, $actor, $reason): array {
                $promotion = $promos->create($data, $actor);
                $code = $chosen === '' ? null : $promos->addChosenCode((int) $promotion->id, $chosen, $actor);
                $this->app->make(Journal::class)->record(null, 'mcp_promo_create', $actor, ['promotion' => (int) $promotion->id, 'reason' => $reason]);

                return [$promotion, $code];
            });
        } catch (DuplicateCode) {
            throw new AdminFailure('avoucher.code_taken', 'That public code exists already; choose another one.', 409);
        } catch (\InvalidArgumentException $e) {
            throw AdminFailure::invalid($chosen !== '' && str_contains($e->getMessage(), 'chosen code') ? 'code' : 'promotion', $e->getMessage());
        }

        $out = ['promotion' => $this->promotion($promotion)];

        if (($note = PromoWindow::note($this->text($a, 'starts', 40), $this->text($a, 'ends', 40))) !== null) {
            $out['time_note'] = $note;
        }

        if ($code !== null) {
            $out['public_code'] = (string) $code->display;
        }

        if ($count > 0) {
            $out['generated'] = $this->generate($promos, $promotion, $count, $actor);
        }

        return $out;
    }

    /** @param array<string, mixed> $a */
    public function promoDisable(array $a): array
    {
        $this->writeGate();
        $this->access->require(Permissions::MANAGE);
        $id = $this->int($a, 'promotion', 0, 0, PHP_INT_MAX);
        $reason = $this->reason($a);
        $promos = $this->app->make(PromoRepository::class);

        if ($id <= 0 || $promos->find($id) === null) {
            throw AdminFailure::notFound('No promotion with that id; list them with avoucher.promos.');
        }

        if (!$promos->disable($id, $this->access->actorId(), $reason)) {
            throw new AdminFailure('avoucher.conflict', 'The promotion is disabled already.', 409);
        }

        return ['promotion' => $this->promotion($promos->find($id))];
    }

    /**
     * Stores a rule for a person to approve or decline. It classifies no card and moves no liability.
     *
     * @param array<string, mixed> $a
     */
    public function treatmentPropose(array $a): array
    {
        $this->writeGate();
        $this->access->require(Permissions::MANAGE);
        [$entity, $sku, $treatment, $from] = $this->ruleTerms($a);
        $reason = $this->reason($a);
        [$row, $created] = $this->app->make(Proposals::class)->open($entity, $sku, $treatment, $from, $reason, $this->access->actorId());

        // A person's decision stands: the same rule is not put to them again.
        if ($row->status !== Proposals::OPEN) {
            throw new AdminFailure('avoucher.proposal_decided', "A person {$row->status} exactly this rule already. Do not propose it again; a person can still add it in the manager, " . self::PAGE . '.', 409,
                ['proposal' => $this->proposal($row)]);
        }

        return ['proposal' => $this->proposal($row), 'created' => $created, 'next' => 'Nothing is classified yet: a person approves or declines it in the manager, ' . self::PAGE . '.'];
    }

    /**
     * Approves a proposal: its rule, applied to the unknown cards too. `cards` is the number of them the person
     * saw; with another number by now nothing is changed.
     *
     * @param array<string, mixed> $a
     */
    public function treatmentProposalApprove(array $a): array
    {
        $this->writeGate();
        $this->access->require(Permissions::MANAGE);
        $this->personOnly('Only a person approves a proposed treatment, in the manager: ' . self::PAGE . '.');
        $cards = $this->text($a, 'cards', 18);

        if (preg_match('/^\d+$/D', $cards) !== 1) {
            throw AdminFailure::invalid('cards', 'cards is the number of cards the person saw.');
        }

        $reason = $this->reason($a);
        $this->confirmed($a);
        $actor = $this->access->actorId();

        return DB::transaction(function () use ($a, $cards, $reason, $actor): array {
            $row = $this->openProposal($a);
            [$rule, $applied] = $this->applyRule((string) $row->entity, (string) $row->sku, (string) $row->treatment, substr((string) $row->effective_from, 0, 10), $reason, $actor, true);
            // The setting may have changed since the proposal. After applyRule(), whose lock comes before any plain read.
            $this->issuer((string) $row->entity);

            if ($applied !== (int) $cards) {
                throw new AdminFailure('avoucher.proposal_changed', "The rule would classify {$applied} cards now, not the {$cards} shown. Nothing was changed.", 409, ['cards' => $applied]);
            }

            $row = $this->app->make(Proposals::class)->decide($row, Proposals::APPROVED, $actor, $reason, (string) $rule->uuid);

            return ['proposal' => $this->proposal($row), 'rule' => $this->rule($rule), 'classified' => $applied];
        });
    }

    /** @param array<string, mixed> $a */
    public function treatmentProposalDecline(array $a): array
    {
        $this->writeGate();
        $this->access->require(Permissions::MANAGE);
        $this->personOnly('Only a person declines a proposed treatment, in the manager: ' . self::PAGE . '.');
        $reason = $this->text($a, 'reason', 500) === '' ? null : $this->reason($a);

        return DB::transaction(fn (): array => ['proposal' => $this->proposal($this->app->make(Proposals::class)
            ->decide($this->openProposal($a), Proposals::DECLINED, $this->access->actorId(), $reason))]);
    }

    /**
     * Approves how the cards of an entity whose SKU matches are treated from a day on; a person only. It classifies
     * cards issued afterwards; with `apply_to_unknown` also the unknown cards issued from that day on
     * that this rule wins for (a more specific rule in force keeps its cards).
     *
     * @param array<string, mixed> $a
     */
    public function treatmentApprove(array $a): array
    {
        $this->writeGate();
        $this->access->require(Permissions::MANAGE);
        $this->personOnly('Only a person approves how cards are treated: packages book by it and it cannot be undone. Propose the rule with avoucher.treatment.propose; a person approves it in the manager, ' . self::PAGE . '.');
        [$entity, $sku, $treatment, $from] = $this->ruleTerms($a);
        $reason = $this->reason($a);
        $actor = $this->access->actorId();
        $apply = $this->flag($a, 'apply_to_unknown');

        [$rule, $applied] = DB::transaction(fn (): array => $this->applyRule($entity, $sku, $treatment, $from, $reason, $actor, $apply));

        return ['rule' => $this->rule($rule), 'classified' => $applied];
    }

    /**
     * Saves an approved rule and, with `$apply`, classifies the unknown cards it wins for; inside the caller's transaction.
     *
     * @return array{0: object, 1: int} the rule and how many cards it classified
     */
    private function applyRule(string $entity, string $sku, string $treatment, string $from, string $reason, string $actor, bool $apply): array
    {
        $treatments = $this->app->make(Treatments::class);
        $treatments->lockRules(true);
        $rule = $treatments->approve($entity, $sku, $treatment, $from, $reason, $actor);
        $applied = 0;

        foreach ($apply ? $treatments->undecided($rule) : [] as $card) {
            $this->app->make(GiftCardBalance::class)->lockCards([$card->id]);

            // Classified by another manager since the query: a locking read, as this transaction's snapshot predates the lock.
            if (DB::table('avoucher_card_treatments')->where('code_id', $card->id)->where('treatment', '!=', Treatment::UNKNOWN)->lockForUpdate()->first(['id']) !== null) {
                continue;
            }

            $classification = $treatments->classify($card->id, $treatment, $card->issued, $entity, $reason, $actor, (string) $rule->uuid);
            $this->app->make(LiabilityLedger::class)->classified($card->id, $classification, $actor);
            $applied++;
        }

        return [$rule, $applied];
    }

    /**
     * Classifies one card from a day on (default: its issue day); a person only. Changing a known treatment needs
     * `confirm`; movements already recorded keep the treatment they were recorded under. `classification` is the
     * decision the person was shown ('' for none): if another one is the latest by now, nothing is recorded.
     *
     * @param array<string, mixed> $a
     */
    public function giftcardClassify(array $a): array
    {
        $this->writeGate();
        $this->access->require(Permissions::MANAGE);
        $this->personOnly('Only a person decides how a card is treated: packages book by it and it cannot be undone. A person does it in the manager, ' . self::PAGE . '. '
            . 'If a rule for its SKU would fit, propose it with avoucher.treatment.propose; a person approves it there.');
        $uuid = strtolower($this->required($a, 'card', 36));

        if (preg_match(self::UUID, $uuid) !== 1) {
            throw AdminFailure::invalid('card', 'card is the card id (uuid) from avoucher.giftcards.');
        }

        $treatment = $this->treatment($a, Treatment::KNOWN);
        $card = $this->app->make(GiftCardRepository::class)->byUuid($uuid) ?? throw AdminFailure::notFound('No gift card with that id; look it up with avoucher.giftcards.');
        $issued = Carbon::parse($card->created_at)->toDateString();
        $from = $this->day($a, 'from') ?? $issued;

        if ($from < $issued) {
            throw AdminFailure::invalid('from', 'from is on or after the day the card was issued.');
        }

        $reason = $this->reason($a);
        $treatments = $this->app->make(Treatments::class);
        $actor = $this->access->actorId();

        DB::transaction(function () use ($treatments, $card, $treatment, $from, $reason, $actor, $a): void {
            // Under the card lock, so a concurrent classification or movement sees this one complete.
            $this->app->make(GiftCardBalance::class)->lockCards([(int) $card->id]);
            $latest = $treatments->latest((int) $card->id);

            if (array_key_exists('classification', $a) && $this->text($a, 'classification', 36) !== (string) $latest->uuid) {
                throw new AdminFailure('avoucher.card_changed', 'The treatment of this card was decided meanwhile; read the card again.', 409);
            }

            if ($latest->known() && $latest->treatment !== $treatment) {
                $this->confirmed($a);
            }

            $classification = $treatments->classify((int) $card->id, $treatment, $from, (string) $card->issuer, $reason, $actor);
            $this->app->make(LiabilityLedger::class)->classified((int) $card->id, $classification, $actor);
        });

        return ['card' => $this->card($card, true)];
    }

    /**
     * Releases what one expired card still owes. Without `confirm` it refuses with the card, amount and
     * expiry day to confirm; `amount_minor` and `expired_on` are the amount and day the person agreed to.
     *
     * @param array<string, mixed> $a
     */
    public function giftcardRelease(array $a): array
    {
        $this->writeGate(true);
        $this->access->require(Permissions::MANAGE);
        $this->personOnly('Only a person releases what an expired card owes: it cannot be undone. A person does it in the manager, ' . self::PAGE . '.');
        $uuid = strtolower($this->required($a, 'card', 36));

        if (preg_match(self::UUID, $uuid) !== 1) {
            throw AdminFailure::invalid('card', 'card is the card id (uuid) from avoucher.giftcards.');
        }

        $reason = $this->text($a, 'reason', 500);
        $amount = $this->text($a, 'amount_minor', 18);
        $expiredOn = $this->text($a, 'expired_on', 10);
        $expiries = $this->app->make(Expiries::class);

        try {
            if (!$this->flag($a, 'confirm')) {
                $quote = $expiries->quote($uuid);

                throw new AdminFailure('invalid', "This releases {$quote['owed']} of the card {$quote['code']}, expired on {$quote['expired_on']}, and cannot be undone; the holder's balance stays. "
                    . "Tell the owner exactly that and call again with confirm=true, amount_minor={$quote['owed_minor']} and expired_on={$quote['expired_on']} only after they agreed.", 422, ['release' => $quote]);
            }

            if (preg_match('/^[1-9]\d*$/D', $amount) !== 1) {
                throw AdminFailure::invalid('amount_minor', 'amount_minor is the amount the owner agreed to release, in minor units; call without confirm to see it.');
            }

            if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $expiredOn) !== 1) {
                throw AdminFailure::invalid('expired_on', 'expired_on is the expiry day (YYYY-MM-DD) the owner agreed to; call without confirm to see it.');
            }

            $movement = $expiries->release($uuid, (int) $amount, $expiredOn, $this->access->actorId(), $reason);
        } catch (ExpiryRefused $e) {
            throw $e->kind === ExpiryRefused::NOT_FOUND
                ? AdminFailure::notFound('No gift card with that id; look it up with avoucher.giftcards.')
                : new AdminFailure('avoucher.conflict', $e->getMessage(), 409);
        }

        return [
            'released_minor' => -(int) $movement->amount_minor,
            'card' => $this->card($this->app->make(GiftCardRepository::class)->byUuid($uuid), true),
        ];
    }

    /**
     * Voids one unused card that no checkout holds; a person only. `amount_minor` (its balance) and `owed_minor`
     * (what it owes in the books, less than the balance once its expiry was released) are what that person was shown.
     *
     * @param array<string, mixed> $a
     */
    public function giftcardVoid(array $a): array
    {
        $this->writeGate(true);
        $this->access->require(Permissions::MANAGE);
        $this->personOnly('Only a person voids a gift card: it cannot be undone. A person does it in the manager, ' . self::PAGE . '.');
        $uuid = strtolower($this->required($a, 'card', 36));

        if (preg_match(self::UUID, $uuid) !== 1) {
            throw AdminFailure::invalid('card', 'card is the card id (uuid) from avoucher.giftcards.');
        }

        $reason = $this->reason($a);
        $this->confirmed($a);
        $amount = $this->confirmedMinor($a, 'amount_minor');
        $owed = $this->confirmedMinor($a, 'owed_minor');
        $codes = $this->app->make(CodeRepository::class);
        $ledger = $this->app->make(LiabilityLedger::class);
        $actor = $this->access->actorId();
        // Before the transaction: a plain read inside it would fix a snapshot older than the card lock.
        $codeId = DB::table('avoucher_codes')->where('uuid', $uuid)->value('id');

        DB::transaction(function () use ($uuid, $codeId, $codes, $ledger, $actor, $reason, $amount, $owed): void {
            // The card row lock orders this against holds and captures of the same card.
            $card = $codeId === null ? null : DB::table('avoucher_gift_cards')->where('code_id', $codeId)->lockForUpdate()->first();

            if ($card === null) {
                throw AdminFailure::notFound('No gift card with that id; look it up with avoucher.giftcards.');
            }

            if (DB::table('avoucher_codes')->where('id', $codeId)->value('status') !== CodeStatus::ACTIVE) {
                throw new AdminFailure('avoucher.conflict', 'The card is void already.', 409);
            }

            if ((int) $card->held_minor > 0) {
                throw new AdminFailure('avoucher.conflict', 'A checkout in progress holds this card; try again once it is paid or released.', 409);
            }

            if ((int) $card->balance_minor !== (int) $card->amount_minor) {
                throw AdminFailure::refused('The card is partly spent: only an unused card is voided here. The owner settles the rest by hand.');
            }

            if ((int) $card->balance_minor !== $amount || ($ledger->owed((int) $codeId) ?? (int) $card->balance_minor) !== $owed) {
                throw new AdminFailure('avoucher.card_changed', 'The card has another amount now than the one confirmed; read it again.', 409);
            }

            if (!$codes->void((int) $codeId, $actor, $reason)) {
                throw new AdminFailure('avoucher.conflict', 'The card changed meanwhile; read it again.', 409);
            }

            $ledger->release((int) $codeId, Movement::VOID, 'void:' . $uuid, (int) $card->balance_minor, $actor);
        });

        return ['card' => $this->card($this->app->make(GiftCardRepository::class)->byUuid($uuid), true)];
    }

    // ---------------------------------------------------------------- views

    /** @return array<string, mixed> */
    private function card(object $row, bool $journal): array
    {
        $currency = (string) $row->currency;
        $out = [
            'id' => (string) $row->uuid,
            'code' => CodeVault::mask((string) $row->code_last4),
            'last4' => (string) $row->code_last4,
            'order' => ['source' => (string) $row->order_source, 'id' => (string) $row->order_local_id],
            'environment' => (string) $row->environment,
            'status' => (string) $row->status,
            'usable' => CodeRepository::usable($row),
            'nominal_minor' => (int) $row->amount_minor,
            'balance_minor' => (int) $row->balance_minor,
            'held_minor' => (int) ($row->held_minor ?? 0),
            'currency' => $currency,
            'nominal' => (new Money((int) $row->amount_minor, $currency))->toDecimalString() . ' ' . $currency,
            'balance' => (new Money((int) $row->balance_minor, $currency))->toDecimalString() . ' ' . $currency,
            'expires_at' => self::time(CodeExpiry::until($row)),
            'valid_until' => CodeExpiry::day($row),
            'issued_at' => self::time($row->created_at),
            'issued_on' => substr((string) $row->created_at, 0, 10),
            'mailed' => $row->mailed_at !== null,
            'treatment' => $this->app->make(Treatments::class)->latest((int) $row->id, (string) $row->issuer)->toArray(),
            'liability_minor' => $this->app->make(LiabilityLedger::class)->liability((int) $row->id),
        ];

        // Only the list of expired cards knows it; a card without movements owes its balance.
        if (isset($row->owed_minor)) {
            $out['owed_minor'] = (int) $row->owed_minor;
            $out['owed'] = Expiries::money((int) $row->owed_minor, $currency);
            $out['expired_on'] = Expiries::expiredOn($row);
        }

        if ($journal) {
            $entries = $this->app->make(Journal::class)->forCode((int) $row->id);
            $out['journal'] = array_map(static fn (array $entry) => [
                'action' => $entry['action'],
                'actor' => self::redact($entry['actor']),
                'at' => self::time($entry['created_at']),
                'data' => self::journalData($entry['data']),
            ], array_slice($entries, -self::JOURNAL_LIMIT));
        }

        if ($journal) {
            $movements = $this->app->make(LiabilityLedger::class)->forCard((int) $row->id, self::JOURNAL_LIMIT + 1);
            $out['movements'] = array_slice($movements, -self::JOURNAL_LIMIT);
            $out['movements_truncated'] = count($movements) > self::JOURNAL_LIMIT;
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function rule(object $row): array
    {
        return [
            'id' => (string) $row->uuid,
            'entity' => (string) $row->entity,
            'sku' => (string) $row->sku,
            'treatment' => (string) $row->treatment,
            'effective_from' => substr((string) $row->effective_from, 0, 10),
            'source' => (string) $row->source,
            'reason' => self::redact((string) $row->reason),
            'actor' => self::redact((string) $row->actor),
            'approved_at' => self::time($row->created_at),
        ];
    }

    /** @return array<string, mixed> */
    private function proposal(object $row): array
    {
        $open = $row->status === Proposals::OPEN;

        return [
            'id' => (string) $row->uuid,
            'status' => (string) $row->status,
            'entity' => (string) $row->entity,
            'sku' => (string) $row->sku,
            'treatment' => (string) $row->treatment,
            'effective_from' => substr((string) $row->effective_from, 0, 10),
            'reason' => self::redact((string) $row->reason),
            'proposed_by' => self::redact((string) $row->actor),
            'proposed_at' => self::time($row->created_at),
            'decided_by' => $row->decided_by === null ? null : self::redact((string) $row->decided_by),
            'decided_at' => self::time($row->decided_at),
            'decision_reason' => $row->decision_reason === null ? null : self::redact((string) $row->decision_reason),
            'rule' => $row->rule_uuid === null ? null : (string) $row->rule_uuid,
        ] + ($open ? ['unknown_cards' => count($this->app->make(Treatments::class)->undecided((object) [
            'entity' => (string) $row->entity, 'sku' => (string) $row->sku, 'treatment' => (string) $row->treatment, 'effective_from' => (string) $row->effective_from,
        ]))] : []);
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, scalar|null>
     */
    private static function journalData(array $data): array
    {
        $out = [];

        foreach (array_intersect_key($data, array_flip(self::JOURNAL_KEYS)) as $key => $value) {
            if (!is_scalar($value) && $value !== null) {
                continue;
            }

            $id = in_array($key, self::JOURNAL_ID_KEYS, true) && is_string($value) && preg_match(self::UUID, $value) === 1;
            $out[$key] = is_string($value) && !$id ? self::redact($value) : $value;
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function promotion(object $row): array
    {
        return [
            'id' => (int) $row->id,
            'uuid' => (string) $row->uuid,
            'name' => (string) $row->name,
            'status' => PromoRepository::running($row) ? 'running' : ((string) $row->status === PromoRepository::ACTIVE ? 'outside window' : (string) $row->status),
            'discount' => PromoRule::fromRow($row)->offer(),
            'used' => (int) ($row->used_count ?? 0),
            'max_uses' => $row->max_uses === null ? null : (int) $row->max_uses,
            'max_uses_per_customer' => $row->max_uses_per_customer === null ? null : (int) $row->max_uses_per_customer,
            'stackable' => (bool) $row->stackable,
            'include_shipping' => (bool) $row->include_shipping,
            'starts_at' => self::time(PromoWindow::starts($row)),
            'ends_at' => self::time(PromoWindow::ends($row)),
            'time_zone' => SiteZone::of($row),
        ];
    }

    // ---------------------------------------------------------------- promo codes

    /** @return array<string, mixed> */
    private function promotionData(array $a): array
    {
        $name = self::redact($this->required($a, 'name', 191));
        $percent = $this->text($a, 'percent', 8);
        $amount = $this->text($a, 'amount', 20);
        $currency = strtoupper($this->text($a, 'currency', 3));

        if (($percent === '') === ($amount === '')) {
            throw AdminFailure::invalid('percent', 'Give either percent (such as 10 or 12.5) or amount with currency.');
        }

        if ($percent !== '' && (preg_match('/^\d{1,3}(\.\d{1,2})?$/D', $percent) !== 1 || (float) $percent <= 0 || (float) $percent > 100)) {
            throw AdminFailure::invalid('percent', 'percent is more than 0 and at most 100, with up to 2 decimals.');
        }

        $minimum = $this->text($a, 'min_subtotal', 20);

        return [
            'name' => $name,
            'type' => $percent !== '' ? PromoRule::PERCENT : PromoRule::FIXED,
            'percent_bp' => $percent === '' ? null : (int) round((float) $percent * 100),
            'amount_minor' => $amount === '' ? null : $this->money('amount', $amount, $currency),
            'currency' => $currency === '' ? null : $currency,
            'min_subtotal_minor' => $minimum === '' ? null : $this->money('min_subtotal', $minimum, $currency),
            'skus' => $this->list($a, 'skus'),
            'category_ids' => array_map('intval', $this->list($a, 'categories')),
            'max_uses' => $this->limit($a, 'max_uses'),
            'max_uses_per_customer' => $this->limit($a, 'max_uses_per_customer'),
            'starts_at' => $this->date($a, 'starts'),
            'ends_at' => $this->date($a, 'ends'),
            'stackable' => $this->flag($a, 'stackable'),
            'include_shipping' => $this->flag($a, 'shipping'),
        ];
    }

    /**
     * Single-use codes go to a new file in the site's storage directory, which the owner fetches
     * from the server; the answer names the file, never a code.
     *
     * @return array{count: int, batch: string, file: string}
     */
    private function generate(PromoRepository $promos, object $promotion, int $count, string $actor): array
    {
        $root = rtrim(str_replace('\\', '/', defined('EVO_STORAGE_PATH') ? (string) EVO_STORAGE_PATH : sys_get_temp_dir()), '/');
        $relative = self::EXPORT_DIR . '/promotion-' . (int) $promotion->id . '-' . Carbon::now()->format('Ymd-His') . '-' . bin2hex(random_bytes(4)) . '.txt';
        $path = $root . '/' . $relative;
        $failed = static fn (string $why) => new AdminFailure('avoucher.generate_failed',
            "Promotion {$promotion->id} was created, but its codes were not generated ({$why}). Generate them with avoucher:promo:generate.", 500,
            ['promotion' => (int) $promotion->id]);

        if (!is_dir(dirname($path)) && !@mkdir(dirname($path), 0700, true) && !is_dir(dirname($path))) {
            throw $failed('the storage directory cannot be created');
        }

        $out = @fopen($path, 'x');

        if ($out === false) {
            throw $failed('the file cannot be created');
        }

        @chmod($path, 0600);

        try {
            $result = $promos->generate((int) $promotion->id, $count, $out, $actor);
        } catch (\Throwable $e) {
            fclose($out);
            @unlink($path);

            throw $failed((new \ReflectionClass($e))->getShortName());
        }

        fclose($out);

        return ['count' => $result['count'], 'batch' => $result['batch'], 'file' => $relative];
    }

    private function money(string $field, string $amount, string $currency): int
    {
        if ($currency === '') {
            throw AdminFailure::invalid('currency', 'Amounts need currency, such as EUR.');
        }

        try {
            return Money::fromDecimalString($amount, $currency)->amount_minor;
        } catch (\Throwable) {
            throw AdminFailure::invalid($field, "{$field} is an amount in {$currency}, such as 5.00.");
        }
    }

    private function limit(array $a, string $key): ?int
    {
        $value = $this->int($a, $key, 0, 0, PHP_INT_MAX);

        return $value > 0 ? $value : null;
    }

    private function date(array $a, string $key): ?Carbon
    {
        $value = $this->text($a, $key, 40);

        if ($value === '') {
            return null;
        }

        try {
            return PromoWindow::read($value);
        } catch (\InvalidArgumentException $e) {
            throw AdminFailure::invalid($key, $key . ': ' . $e->getMessage());
        }
    }

    /** @return list<string> */
    private function list(array $a, string $key): array
    {
        $value = $a[$key] ?? [];
        $items = is_array($value) ? $value : explode(',', is_scalar($value) ? (string) $value : '');

        return array_values(array_filter(array_map(static fn ($v) => is_scalar($v) ? trim((string) $v) : '', $items), static fn (string $v) => $v !== ''));
    }

    // ---------------------------------------------------------------- gates and arguments

    private function writeGate(bool $destructive = false): void
    {
        $this->gate->check($destructive);
    }

    /** What cannot be undone in the books is decided by a signed-in person, never by an agent. */
    private function personOnly(string $message): void
    {
        if ($this->access->channel !== Access::MANAGER) {
            throw AdminFailure::refused($message, 403);
        }
    }

    private function confirmed(array $a): void
    {
        if (!$this->flag($a, 'confirm')) {
            throw AdminFailure::invalid('confirm', 'This cannot be undone: tell the owner exactly what will happen and call again with confirm=true only after they agreed.');
        }
    }

    private function confirmedMinor(array $a, string $key): int
    {
        $value = $this->text($a, $key, 18);

        return preg_match('/^\d+$/D', $value) === 1 ? (int) $value
            : throw AdminFailure::invalid($key, "{$key} is what the person was shown and confirmed, in minor units.");
    }

    /** @return array{0: string, 1: string, 2: string, 3: string} entity, SKU pattern, treatment and first day of a rule */
    private function ruleTerms(array $a): array
    {
        $treatment = $this->treatment($a, Treatment::ALL);
        $from = $this->day($a, 'from') ?? throw AdminFailure::invalid('from', 'from is required: the first day (YYYY-MM-DD) the treatment applies.');

        return [$this->issuer($this->text($a, 'entity', 64)), Treatments::pattern($this->text($a, 'sku', 191)), $treatment, $from];
    }

    /**
     * A site has one issuer of gift cards, the configured one ('' too). Another is known only as long as cards
     * carry it, sold before the setting changed: rules reach those by the issuer stored with them.
     */
    private function issuer(string $entity): string
    {
        $own = $this->app->make(GiftCardSettings::class)->issuer;

        if ($entity === '' || $entity === $own) {
            return $own;
        }

        return DB::table('avoucher_codes')->where('type', CodeType::GIFT_CARD)->where('issuer', $entity)->exists() ? $entity
            : throw AdminFailure::invalid('entity', "entity is the issuer of this site ({$own}, also when left out) or one that gift cards sold earlier carry.");
    }

    /** The proposal of the call, its row locked; refused once somebody decided it. */
    private function openProposal(array $a): object
    {
        $uuid = strtolower($this->required($a, 'proposal', 36));
        $row = $this->app->make(Proposals::class)->locked($uuid)
            ?? throw new AdminFailure('avoucher.proposal_not_found', 'No proposal with that id.', 404);

        if ($row->status !== Proposals::OPEN) {
            throw new AdminFailure('avoucher.proposal_decided', "This proposal was {$row->status} already.", 409);
        }

        return $row;
    }

    /** @param list<string> $allowed */
    private function treatment(array $a, array $allowed): string
    {
        $treatment = $this->required($a, 'treatment', 32);

        if (!in_array($treatment, $allowed, true)) {
            throw AdminFailure::invalid('treatment', 'treatment is one of: ' . implode(', ', $allowed) . '.');
        }

        return $treatment;
    }

    private function day(array $a, string $key): ?string
    {
        $value = $this->text($a, $key, 10);

        if ($value === '') {
            return null;
        }

        try {
            return Treatments::day($value);
        } catch (\InvalidArgumentException) {
            throw AdminFailure::invalid($key, "{$key} is a day, such as 2026-12-22.");
        }
    }

    private function orderSource(array $a): string
    {
        $source = $this->text($a, 'source', 32);

        return $source !== '' ? $source : $this->app->make(GiftCardSettings::class)->orderSource;
    }

    private function environment(array $a): ?string
    {
        $environment = $this->text($a, 'environment', 8);

        if ($environment !== '' && !in_array($environment, [CodeRepository::LIVE, CodeRepository::TEST], true)) {
            throw AdminFailure::invalid('environment', 'The environment is live or test.');
        }

        return $environment === '' ? null : $environment;
    }

    /** The owner's words for the journal, with anything shaped like a code masked. */
    private function reason(array $a): string
    {
        $reason = $this->text($a, 'reason', 500);

        if ($reason === '') {
            throw AdminFailure::invalid('reason', 'A reason is required: say why, in the owner\'s words; it is kept in the journal.');
        }

        return mb_substr(self::redact($reason), 0, 191);
    }

    /** @return array{0: int, 1: int} page and limit */
    private function paging(array $a): array
    {
        return [$this->int($a, 'page', 1, 1, 100000), $this->int($a, 'limit', 20, 1, self::PAGE_LIMIT)];
    }

    private function int(array $a, string $key, int $default, int $min, int $max): int
    {
        $value = $a[$key] ?? null;

        if ($value === null || $value === '') {
            return $default;
        }

        if (!is_numeric($value)) {
            throw AdminFailure::invalid($key, "{$key} is a number.");
        }

        return max($min, min($max, (int) $value));
    }

    private function text(array $a, string $key, int $max): string
    {
        $value = $a[$key] ?? '';
        $value = is_scalar($value) ? trim((string) $value) : '';

        if (strlen($value) > $max) {
            throw AdminFailure::invalid($key, "{$key} is at most {$max} bytes.");
        }

        return $value;
    }

    private function required(array $a, string $key, int $max): string
    {
        $value = $this->text($a, $key, $max);

        if ($value === '') {
            throw AdminFailure::invalid($key, "{$key} is required.");
        }

        return $value;
    }

    private function flag(array $a, string $key): bool
    {
        return filter_var($a[$key] ?? false, FILTER_VALIDATE_BOOLEAN);
    }

    private static function time(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            return ($value instanceof Carbon ? $value->copy() : Carbon::parse((string) $value))->utc()->format('Y-m-d\TH:i:s.v\Z');
        } catch (\Throwable) {
            return null;
        }
    }
}
