<?php

namespace Elcreator\aVoucher\Manager;

use Elcreator\aFina\Admin\Access;
use Elcreator\aFina\Admin\AdminFailure;
use Elcreator\aFina\Manager\ModuleController;
use Elcreator\aFina\Security\Permissions;
use Elcreator\aVoucher\Accounting\Expiries;
use Elcreator\aVoucher\Admin\Operations;
use Elcreator\aVoucher\Codes\CodeMask;
use Illuminate\Container\Container;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The forms of the gift card tab ({@see VoucherTab}). Each change is one call of the Operations the agent tools
 * use, which check `afina_manage` again, and answers with a redirect back to the tab and what happened.
 */
final class VoucherController
{
    /** Fields whose refusal has its own words on the page; the others cannot be mistyped there. */
    private const FIELDS = ['confirm', 'reason', 'treatment', 'from', 'sku', 'entity'];

    /** Releases one card with the amount and expiry day the form showed; both are checked again under the card lock. */
    public function release(Request $request): RedirectResponse
    {
        $in = self::pick($request, ['card', 'amount_minor', 'expired_on', 'reason', 'confirm']);

        return $this->change($request, $in, ['reason'], ['release' => $in['card']], static function (Operations $operations) use ($in): array {
            // The agent's answer to a missing confirmation speaks to an agent, and its reason is optional.
            if ($in['confirm'] !== '1') {
                throw AdminFailure::invalid('confirm', 'The release was not confirmed.');
            }

            if ($in['reason'] === '') {
                throw AdminFailure::invalid('reason', 'A reason is required.');
            }

            $done = $operations->giftcardRelease($in);

            return ['page_released', ['amount' => Expiries::money($done['released_minor'], $done['card']['currency']), 'card' => $done['card']['code']]];
        });
    }

    /**
     * Searches by card id or the last 4 characters of the code. A POST, so that a full code typed by mistake
     * reaches no address and no access log; it is refused and not given back.
     */
    public function find(Request $request): RedirectResponse
    {
        $query = array_diff_key(self::back($request), ['card' => true, 'last4' => true, 'found_page' => true]);
        $asked = (string) preg_replace('/^\*{4}-/', '', self::pick($request, ['find'])['find']);

        if (!Access::current(Access::MANAGER)->can(Permissions::VIEW)) {
            PageNotice::keep(PageNotice::ERROR, 'page_find_forbidden');
        } elseif (preg_match(VoucherTab::UUID, $asked) === 1) {
            $query['card'] = strtolower($asked);
        } elseif (preg_match(VoucherTab::LAST4, $asked) === 1) {
            $query['last4'] = strtoupper($asked);
        } elseif ($asked !== '') {
            PageNotice::keep(PageNotice::ERROR, 'page_find_invalid');
        }

        return self::redirect($request, $query);
    }

    /** Voids one card with the amounts the form showed; both are checked again under the card lock. */
    public function void(Request $request): RedirectResponse
    {
        $in = self::pick($request, ['card', 'amount_minor', 'owed_minor', 'reason', 'confirm']);

        return $this->change($request, $in, ['card', 'reason'], ['card' => $in['card']], static function (Operations $operations) use ($in): array {
            $card = $operations->giftcardVoid($in)['card'];

            return ['page_voided', ['amount' => $card['balance'], 'card' => $card['code']]];
        });
    }

    /** Classifies one card, unless its treatment was decided after the form was shown. */
    public function classify(Request $request): RedirectResponse
    {
        $in = self::pick($request, ['card', 'classification', 'treatment', 'from', 'reason', 'confirm']);

        return $this->change($request, $in, ['card', 'treatment', 'from', 'reason'], ['card' => $in['card']], static function (Operations $operations) use ($in): array {
            return ['page_classified', ['card' => $operations->giftcardClassify($in)['card']['code']]];
        }, ['from' => 'page_invalid_card_from']);
    }

    public function approve(Request $request): RedirectResponse
    {
        $in = self::pick($request, ['treatment', 'from', 'sku', 'entity', 'apply_to_unknown', 'reason']);

        return $this->change($request, $in, array_keys($in), [], static function (Operations $operations) use ($in): array {
            return ['page_rule_saved', ['n' => $operations->treatmentApprove($in)['classified']]];
        });
    }

    /** Approves a proposed rule for the number of cards the form showed; another number by now changes nothing. */
    public function approveProposal(Request $request): RedirectResponse
    {
        $in = self::pick($request, ['proposal', 'cards', 'reason', 'confirm']);

        return $this->change($request, $in, ['proposal', 'reason'], [], static function (Operations $operations) use ($in): array {
            return ['page_rule_saved', ['n' => $operations->treatmentProposalApprove($in)['classified']]];
        });
    }

    public function declineProposal(Request $request): RedirectResponse
    {
        $in = self::pick($request, ['proposal', 'reason']);

        return $this->change($request, $in, [], [], static function (Operations $operations) use ($in): array {
            $operations->treatmentProposalDecline($in);

            return ['page_proposal_declined', []];
        });
    }

    /**
     * @param array<string, string> $in
     * @param list<string> $keep fields the form gets back after a refusal
     * @param array<string, string> $again tab filters after a refusal
     * @param callable(Operations): array{0: string, 1: array<string, string|int>} $call the notice of a success
     * @param array<string, string> $words texts for a refused field other than `page_invalid_<field>`
     */
    private function change(Request $request, array $in, array $keep, array $again, callable $call, array $words = []): RedirectResponse
    {
        $query = self::back($request);

        try {
            // Before any word about the form's fields.
            Access::current(Access::MANAGER)->require(Permissions::MANAGE);
            PageNotice::keep(PageNotice::OK, ...$call(VoucherTab::operations(Container::getInstance())));
        } catch (AdminFailure $e) {
            $field = (string) array_key_first((array) ($e->extra['errors'] ?? []));
            [$key, $detail] = match (true) {
                isset($words[$field]) => [$words[$field], ''],
                in_array($field, self::FIELDS, true) => ['page_invalid_' . $field, ''],
                $e->error === 'forbidden' => ['page_forbidden', ''],
                $e->error === 'invalid' => ['page_invalid', ''],
                $e->error === 'not_found' => ['page_card_not_found', ''],
                $e->error === 'avoucher.card_changed' => ['page_card_changed', ''],
                $e->error === 'avoucher.proposal_not_found' => ['page_proposal_not_found', ''],
                $e->error === 'avoucher.proposal_decided' => ['page_proposal_decided', ''],
                $e->error === 'avoucher.proposal_changed' => ['page_proposal_changed', ''],
                default => ['page_refused', $e->getMessage()],
            };
            // A code typed into the reason or posted as another field of a card is not shown again either.
            $in = ['reason' => CodeMask::redact($in['reason'])] + $in;
            $in = isset($in['card']) ? array_map(CodeMask::redact(...), $in) : $in;
            $old = array_map(static fn (string $v) => mb_substr($v, 0, 500), array_intersect_key($in, array_flip($keep)));
            PageNotice::keep(PageNotice::ERROR, $key, isset($e->extra['cards']) ? ['n' => (int) $e->extra['cards']] : [], $detail, $old);
            $query = VoucherTab::clean($again) + $query;
        }

        return self::redirect($request, $query);
    }

    /** @return array<string, string> the filters the form came from, without a release asked for */
    private static function back(Request $request): array
    {
        parse_str(self::scalar($request->request->get('return')), $back);

        return VoucherTab::clean(ModuleController::filters(VoucherTab::KEY, array_diff_key($back, ['release' => true])));
    }

    /** @param array<string, string> $query */
    private static function redirect(Request $request, array $query): RedirectResponse
    {
        $query = ['tab' => VoucherTab::KEY] + $query;

        return new RedirectResponse(ModuleController::moduleUrl($request) . '?' . http_build_query(array_filter($query, static fn ($v) => $v !== '')), 303, ['Cache-Control' => 'no-store']);
    }

    /**
     * @param list<string> $keys
     * @return array<string, string> every key, '' when it is missing or no text
     */
    private static function pick(Request $request, array $keys): array
    {
        $in = $request->request->all();

        return array_combine($keys, array_map(static fn (string $key) => trim(self::scalar($in[$key] ?? '')), $keys));
    }

    private static function scalar(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}
