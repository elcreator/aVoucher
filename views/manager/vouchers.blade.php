{{--
    The gift card tab of aFina's manager module (VoucherTab), printed as it is inside the module page and its styles.
    View data: $ui (aFina's Ui), $t (a text of aVoucher), $action (base URL of the forms), $manage, $notice, $old (a refused form),
    $last4 (searched), $found (?array: a page of the cards it fits), $foundPages, $state (the state of a card), $opened (?array: the card opened, its `card` null when there is none),
    $known (treatments a person decides), $list (expired cards that still owe money), $pages, $release (?array: the card to release, or why not), $proposals (open ones, oldest first), $rules, $unclassified,
    $treatments, $issuer.
--}}
@if($notice)
    <div class="af-alert {{ $notice['level'] === 'ok' ? 'af-ok' : 'af-error' }}" role="{{ $notice['level'] === 'ok' ? 'status' : 'alert' }}">{{ $t($notice['key'], $notice['replace']) }} {{ $notice['detail'] }}</div>
@endif

@if(isset($release['refused']))
    @if(!$notice)<div class="af-alert af-warn" role="status">{{ $release['refused'] }}</div>@endif
@elseif($release)
    @php($quote = $release['quote'])
    @php($asked = ['amount' => $quote['owed'], 'card' => $quote['code'], 'date' => $quote['expired_on']])
    <section class="af-panel" id="release">
        <h2>{{ $t('page_release_title', $asked) }}</h2>
        <p>{{ $t('page_release_help') }}</p>
        @if($release['unknown'])<p class="af-alert af-warn">{{ $t('page_release_unknown') }}</p>@endif
        <form class="af-form" method="post" action="{{ $action }}cards/release">
            <input type="hidden" name="_token" value="{{ $ui->csrf }}">
            <input type="hidden" name="return" value="{{ $ui->back() }}">
            <input type="hidden" name="card" value="{{ $quote['card'] }}">
            <input type="hidden" name="amount_minor" value="{{ $quote['owed_minor'] }}">
            <input type="hidden" name="expired_on" value="{{ $quote['expired_on'] }}">
            <label>{{ $t('page_reason') }}<input type="text" class="af-wide" name="reason" required maxlength="191" value="{{ $old['reason'] ?? '' }}"></label>
            <label class="af-check"><input type="checkbox" name="confirm" value="1" required> {{ $t('page_release_confirm', $asked) }}</label>
            <button type="submit" class="af-btn is-danger">{{ $t('page_release_button', $asked) }}</button>
            <a href="{{ $ui->url(['release' => null]) }}">{{ $t('page_cancel') }}</a>
        </form>
    </section>
@endif

<h2 id="cards">{{ $t('page_find_title') }}</h2>
<form class="af-form" method="post" action="{{ $action }}cards/find" autocomplete="off">
    <input type="hidden" name="_token" value="{{ $ui->csrf }}">
    <input type="hidden" name="return" value="{{ $ui->back() }}">
    <label>{{ $t('page_find_label') }}<input type="text" name="find" maxlength="36" value="{{ $last4 }}" aria-describedby="find-help"></label>
    <button type="submit" class="af-btn">{{ $t('page_find_button') }}</button>
    @if($found || $opened)<a href="{{ $ui->url(['release' => null, 'card' => null, 'last4' => null, 'found_page' => null]) }}">{{ $t('page_find_clear') }}</a>@endif
</form>
<p class="af-note" id="find-help">{{ $t('page_find_help') }}</p>
@if($found && $found['cards'] === [])
    <p class="af-muted">{{ $t('page_found_none', ['last4' => $last4]) }}</p>
@elseif($found)
    <p>{{ $t('page_found_count', ['last4' => $last4, 'n' => $found['found']]) }}</p>
    <div class="af-wrap"><table class="af-table">
        <thead><tr>
            <th scope="col">{{ $t('page_col_card') }}</th><th scope="col">{{ $t('page_col_order') }}</th><th scope="col">{{ $t('page_col_issued') }}</th>
            <th scope="col">{{ $t('page_col_nominal') }}</th><th scope="col">{{ $t('page_col_balance') }}</th><th scope="col">{{ $t('page_col_state') }}</th><th scope="col">{{ $t('page_col_action') }}</th>
        </tr></thead>
        <tbody>
        @foreach($found['cards'] as $card)
            <tr>
                <td>{{ $card['code'] }} <span class="af-badge">{{ $t($card['environment'] === 'test' ? 'page_test' : 'page_live') }}</span></td>
                <td>{{ $card['order']['id'] }}</td>
                <td>{{ $card['issued_on'] }}</td>
                <td class="num">{{ $card['nominal'] }}</td>
                <td class="num">{{ $card['balance'] }}</td>
                <td>{{ $t('page_state_' . $state($card)) }}</td>
                <td><a href="{{ $ui->url(['release' => null, 'card' => $card['id']]) }}#card" aria-label="{{ $t('page_open_link', ['card' => $card['code'], 'order' => $card['order']['id'], 'date' => $card['issued_on']]) }}">{{ $t('page_open') }}</a></td>
            </tr>
        @endforeach
        </tbody>
    </table></div>
    @if($foundPages > 1)
        <nav class="af-pager" aria-label="{{ $t('page_find_title') }}">
            @if($found['page'] > 1)<a href="{{ $ui->url(['release' => null, 'card' => null, 'found_page' => $found['page'] > 2 ? $found['page'] - 1 : null]) }}">{{ $t('page_prev') }}</a>@endif
            <span class="af-muted">{{ $t('page_of', ['n' => $found['page'], 'total' => $foundPages]) }}</span>
            @if($found['page'] < $foundPages)<a href="{{ $ui->url(['release' => null, 'card' => null, 'found_page' => $found['page'] + 1]) }}">{{ $t('page_next') }}</a>@endif
        </nav>
    @endif
@endif
@if($opened && !$opened['card'])
    <p class="af-muted" id="card">{{ $t('page_card_unknown') }}</p>
@elseif($opened)
    @php($card = $opened['card'])
    @php($asked = ['card' => $card['code'], 'amount' => $card['balance'], 'order' => $card['order']['id']])
    @php($mine = ($old['card'] ?? '') === $card['id'] ? $old : [])
    @php($decided = $card['treatment']['value'] !== 'unknown')
    <section class="af-panel" id="card">
        <h3>{{ $t('page_card_title', $asked) }} <span class="af-badge">{{ $t($card['environment'] === 'test' ? 'page_test' : 'page_live') }}</span></h3>
        <p>{{ $t('page_col_state') }}: {{ $t('page_state_' . $state($card)) }}.
            {{ $t('page_col_nominal') }}: {{ $card['nominal'] }}. {{ $t('page_col_balance') }}: {{ $card['balance'] }}.
            @if($card['held_minor'] > 0){{ $t('page_card_held') }}: {{ $opened['held'] }}.@endif
            @if($opened['owed_minor'] !== $card['balance_minor']){{ $t('page_col_owed') }}: {{ $opened['owed'] }}.@endif<br>
            {{ $t('page_col_issued') }}: {{ $card['issued_on'] }}. {{ $t('page_card_valid_until') }}: {{ $card['valid_until'] ?? $t('page_card_no_expiry') }}.<br>
            {{ $t('page_col_treatment') }}: {{ $t('treatment_' . $card['treatment']['value']) }}@if($decided) ({{ $t('page_col_from') }}: {{ $card['treatment']['effective_from'] }})@endif.<br>
            <span class="af-small af-muted">{{ $t('page_card_id') }}: {{ $card['id'] }}</span></p>
        @if($manage)
            <h4>{{ $t('page_void_title') }}</h4>
            @if($opened['blocked'] !== '')
                <p class="af-muted">{{ $t('page_void_blocked_' . $opened['blocked']) }}</p>
            @else
                <p>{{ $t('page_void_help') }}</p>
                @if($opened['owed_minor'] !== $card['balance_minor'])<p class="af-alert af-warn">{{ $t('page_void_owed', ['owed' => $opened['owed'], 'amount' => $card['balance']]) }}</p>@endif
                @if($state($card) === 'expired' && $opened['owed_minor'] > 0)<p class="af-alert af-warn">{{ $t('page_void_expired') }} <a href="{{ $ui->url(['release' => $card['id']]) }}#release">{{ $t('page_release_link', $asked) }}</a></p>@endif
                <form class="af-form" method="post" action="{{ $action }}cards/void">
                    <input type="hidden" name="_token" value="{{ $ui->csrf }}">
                    <input type="hidden" name="return" value="{{ $ui->back() }}">
                    <input type="hidden" name="card" value="{{ $card['id'] }}">
                    <input type="hidden" name="amount_minor" value="{{ $card['balance_minor'] }}">
                    <input type="hidden" name="owed_minor" value="{{ $opened['owed_minor'] }}">
                    <label>{{ $t('page_reason') }}<input type="text" class="af-wide" name="reason" required maxlength="191" value="{{ isset($mine['treatment']) ? '' : $mine['reason'] ?? '' }}"></label>
                    <label class="af-check"><input type="checkbox" name="confirm" value="1" required> {{ $t('page_void_confirm', $asked) }}</label>
                    <button type="submit" class="af-btn is-danger">{{ $t('page_void_button', $asked) }}</button>
                </form>
            @endif
            <h4>{{ $t('page_classify_title') }}</h4>
            <p>{{ $t('page_classify_help') }}</p>
            <form method="post" action="{{ $action }}cards/classify">
                <input type="hidden" name="_token" value="{{ $ui->csrf }}">
                <input type="hidden" name="return" value="{{ $ui->back() }}">
                <input type="hidden" name="card" value="{{ $card['id'] }}">
                <input type="hidden" name="classification" value="{{ $card['treatment']['classification'] }}">
                <div class="af-fields">
                    <label>{{ $t('page_col_treatment') }}<select name="treatment" required>
                        <option value="">{{ $t('page_choose') }}</option>
                        @foreach($known as $treatment)<option value="{{ $treatment }}" @if(($mine['treatment'] ?? '') === $treatment) selected @endif>{{ $t('treatment_' . $treatment) }}</option>@endforeach
                    </select></label>
                    <label>{{ $t('page_col_from') }}<input type="date" name="from" required min="{{ $card['issued_on'] }}" value="{{ $mine['from'] ?? $card['issued_on'] }}"></label>
                    <label>{{ $t('page_rule_reason') }}<input type="text" name="reason" required maxlength="191" value="{{ isset($mine['treatment']) ? $mine['reason'] : '' }}"></label>
                </div>
                <div class="af-form">
                    @if($decided)<label class="af-check"><input type="checkbox" name="confirm" value="1"> {{ $t('page_classify_confirm', $asked + ['treatment' => $t('treatment_' . $card['treatment']['value'])]) }}</label>@endif
                    <button type="submit" class="af-btn">{{ $t('page_classify_button', $asked) }}</button>
                </div>
            </form>
        @endif
    </section>
@endif

<h2>{{ $t('page_expired_title') }}</h2>
<p class="af-note">{{ $t('page_expired_help') }}@if($list['expiry_release'] === 'automatic') {{ $t('page_expired_automatic') }}@endif</p>
@if($list['cards'] === [])
    <p class="af-muted">{{ $t('page_expired_none') }}</p>
@else
    <p>{{ $t('page_expired_count', ['n' => $list['expired_owing']]) }}</p>
    <div class="af-wrap"><table class="af-table">
        <thead><tr>
            <th scope="col">{{ $t('page_col_card') }}</th><th scope="col">{{ $t('page_col_order') }}</th><th scope="col">{{ $t('page_col_expired') }}</th>
            <th scope="col">{{ $t('page_col_owed') }}</th><th scope="col">{{ $t('page_col_treatment') }}</th>@if($manage)<th scope="col">{{ $t('page_col_action') }}</th>@endif
        </tr></thead>
        <tbody>
        @foreach($list['cards'] as $card)
            <tr>
                <td>{{ $card['code'] }}@if($card['environment'] === 'test') <span class="af-badge">{{ $t('page_test') }}</span>@endif</td>
                <td>{{ $card['order']['id'] }}</td>
                <td>{{ $card['expired_on'] }}</td>
                <td class="num">{{ $card['owed'] }}</td>
                <td><span class="af-badge {{ $card['treatment']['value'] === 'unknown' ? 'is-warn' : '' }}">{{ $t('treatment_' . $card['treatment']['value']) }}</span></td>
                @if($manage)<td><a href="{{ $ui->url(['release' => $card['id']]) }}#release" aria-label="{{ $t('page_release_link', ['card' => $card['code']]) }}">{{ $t('page_release') }}</a></td>@endif
            </tr>
        @endforeach
        </tbody>
    </table></div>
    @if($pages > 1)
        <nav class="af-pager" aria-label="{{ $t('page_expired_title') }}">
            @if($list['page'] > 1)<a href="{{ $ui->url(['release' => null, 'page' => $list['page'] > 2 ? $list['page'] - 1 : null]) }}">{{ $t('page_prev') }}</a>@endif
            <span class="af-muted">{{ $t('page_of', ['n' => $list['page'], 'total' => $pages]) }}</span>
            @if($list['page'] < $pages)<a href="{{ $ui->url(['release' => null, 'page' => $list['page'] + 1]) }}">{{ $t('page_next') }}</a>@endif
        </nav>
    @endif
@endif

@if($proposals['open'] > 0)
    <h2 id="proposals">{{ $t('page_proposals_title') }}</h2>
    <p class="af-note">{{ $t('page_proposals_help') }}</p>
    <p>{{ $t('page_proposals_count', ['n' => $proposals['open']]) }}@if($proposals['truncated']) {{ $t('page_proposals_first', ['n' => count($proposals['proposals'])]) }}@endif</p>
    @foreach($proposals['proposals'] as $proposal)
        @php($name = ['treatment' => $t('treatment_' . $proposal['treatment']), 'sku' => $proposal['sku'] === '*' ? $t('page_every_card') : $proposal['sku']])
        <section class="af-panel">
            <h3>{{ $t('page_proposal_name', $name) }}</h3>
            <p>{{ $t('page_col_from') }}: {{ $proposal['effective_from'] }}. {{ $t('page_col_entity') }}: {{ $proposal['entity'] }}.<br>
                {{ $t('page_proposal_reason') }}: {{ $proposal['reason'] }}<br>
                <span class="af-small af-muted">{{ $t('page_proposal_by') }}: {{ $proposal['proposed_by'] }}, {{ $ui->time($proposal['proposed_at']) }}</span></p>
            <p><strong>{{ $t('page_proposal_cards', ['n' => $proposal['unknown_cards']]) }}</strong></p>
            @if($manage)
                <form class="af-form" method="post" action="{{ $action }}proposals/approve">
                    <input type="hidden" name="_token" value="{{ $ui->csrf }}">
                    <input type="hidden" name="return" value="{{ $ui->back() }}">
                    <input type="hidden" name="proposal" value="{{ $proposal['id'] }}">
                    <input type="hidden" name="cards" value="{{ $proposal['unknown_cards'] }}">
                    <label>{{ $t('page_rule_reason') }}<input type="text" class="af-wide" name="reason" required maxlength="191" value="{{ ($old['proposal'] ?? '') === $proposal['id'] ? $old['reason'] : $proposal['reason'] }}"></label>
                    <label class="af-check"><input type="checkbox" name="confirm" value="1" required> {{ $t('page_proposal_confirm', ['n' => $proposal['unknown_cards'], 'date' => $proposal['effective_from']]) }}</label>
                    <button type="submit" class="af-btn" aria-label="{{ $t('page_proposal_approve') }}: {{ $t('page_proposal_name', $name) }}">{{ $t('page_proposal_approve') }}</button>
                </form>
                <form class="af-form" method="post" action="{{ $action }}proposals/decline">
                    <input type="hidden" name="_token" value="{{ $ui->csrf }}">
                    <input type="hidden" name="return" value="{{ $ui->back() }}">
                    <input type="hidden" name="proposal" value="{{ $proposal['id'] }}">
                    <label>{{ $t('page_proposal_decline_reason') }}<input type="text" class="af-wide" name="reason" maxlength="191"></label>
                    <button type="submit" class="af-btn is-danger" aria-label="{{ $t('page_proposal_decline') }}: {{ $t('page_proposal_name', $name) }}">{{ $t('page_proposal_decline') }}</button>
                </form>
            @endif
        </section>
    @endforeach
@endif

<h2>{{ $t('page_rules_title') }}</h2>
<p class="af-note">{{ $t('page_rules_help') }}</p>
@if($unclassified > 0)<p class="af-alert af-warn">{{ $t('page_unclassified', ['n' => $unclassified]) }}</p>@endif
@if($rules['rules'] === [])
    <p class="af-muted">{{ $t('page_rules_none') }}</p>
@else
    <div class="af-wrap"><table class="af-table">
        <thead><tr>
            <th scope="col">{{ $t('page_col_sku') }}</th><th scope="col">{{ $t('page_col_treatment') }}</th><th scope="col">{{ $t('page_col_from') }}</th>
            <th scope="col">{{ $t('page_col_entity') }}</th><th scope="col">{{ $t('page_reason') }}</th><th scope="col">{{ $t('page_col_approved') }}</th>
        </tr></thead>
        <tbody>
        @foreach($rules['rules'] as $rule)
            <tr>
                <td>{{ $rule['sku'] === '*' ? $t('page_every_card') : $rule['sku'] }}</td>
                <td>{{ $t('treatment_' . $rule['treatment']) }}</td>
                <td>{{ $rule['effective_from'] }}</td>
                <td>{{ $rule['entity'] }}</td>
                <td>{{ $rule['reason'] }}</td>
                <td>{{ $rule['actor'] }}<div class="af-small af-muted">{{ $ui->time($rule['approved_at']) }}</div></td>
            </tr>
        @endforeach
        </tbody>
    </table></div>
@endif
@if($rules['page'] > 1 || $rules['truncated'])
    <nav class="af-pager" aria-label="{{ $t('page_rules_title') }}">
        @if($rules['page'] > 1)<a href="{{ $ui->url(['release' => null, 'rules_page' => $rules['page'] > 2 ? $rules['page'] - 1 : null]) }}">{{ $t('page_prev') }}</a>@endif
        @if($rules['truncated'])<a href="{{ $ui->url(['release' => null, 'rules_page' => $rules['page'] + 1]) }}">{{ $t('page_next') }}</a>@endif
    </nav>
@endif

@if($manage)
    {{-- What a refused form of one card gave back is not this form's. --}}
    @php($old = isset($old['card']) ? [] : $old)
    <section class="af-panel">
        <h3>{{ $t('page_rule_add') }}</h3>
        <form method="post" action="{{ $action }}treatments/approve">
            <input type="hidden" name="_token" value="{{ $ui->csrf }}">
            <input type="hidden" name="return" value="{{ $ui->back() }}">
            <div class="af-fields">
                <label>{{ $t('page_col_treatment') }}<select name="treatment" required>
                    <option value="">{{ $t('page_choose') }}</option>
                    @foreach($treatments as $treatment)<option value="{{ $treatment }}" @if(($old['treatment'] ?? '') === $treatment) selected @endif>{{ $t('treatment_' . $treatment) }}</option>@endforeach
                </select></label>
                <label>{{ $t('page_rule_sku') }}<input type="text" name="sku" required maxlength="191" value="{{ $old['sku'] ?? '*' }}"></label>
                <label>{{ $t('page_col_from') }}<input type="date" name="from" required value="{{ $old['from'] ?? '' }}"></label>
                <label>{{ $t('page_col_entity') }}<input type="text" name="entity" required maxlength="64" value="{{ $old['entity'] ?? $issuer }}"></label>
                <label>{{ $t('page_rule_reason') }}<input type="text" name="reason" required maxlength="191" value="{{ isset($old['treatment']) ? $old['reason'] : '' }}"></label>
            </div>
            <div class="af-form">
                <label class="af-check"><input type="checkbox" name="apply_to_unknown" value="1" @if(($old['apply_to_unknown'] ?? '') === '1') checked @endif> {{ $t('page_rule_apply') }}</label>
                <button type="submit" class="af-btn">{{ $t('page_rule_save') }}</button>
            </div>
        </form>
    </section>
@endif
