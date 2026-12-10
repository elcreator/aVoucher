<?php

/**
 * Minimal stand-ins for the sCommerce payment API the gift card bridge uses, so it runs without
 * sCommerce installed. Signatures and observable behaviour follow sCommerce 1.4.2 / 1.5 (ledger
 * idempotency by provider and reference, refund parents, allowed transitions, currency and
 * environment checks, payment status projection, installment requests); storage is simplified.
 *
 * Deliberately absent: `Seiger\sCommerce\Models\sOrder`, whose presence is part of the service
 * provider's capability guard. Orders use the test model of FakeModels.php.
 */

namespace Seiger\sCommerce\Interfaces {
    interface PaymentMethodInterface
    {
        public function getId(): int;

        public function getIdentifier(): string;

        public function getName(): string;

        public function getType(): string;

        public function isActive(): bool;

        public function payButton(int|string|array $data): string;

        public function validatePayment(array $data): bool;

        public function processPayment(array $data): array|bool;

        public function defineSettings(): array;

        public function defineCredentials(): array;

        public function defineAvailableModes(): array;
    }

    interface InstallmentPaymentMethodInterface extends PaymentMethodInterface
    {
    }
}

namespace Seiger\sCommerce\Models {
    use Illuminate\Database\Eloquent\Model;

    class sPaymentMethod extends Model
    {
        protected $table = 's_payment_methods';
        protected $fillable = ['name', 'class', 'identifier', 'active', 'position', 'title', 'description', 'settings'];

        public function scopeActive($query)
        {
            return $query->where('active', true);
        }
    }
}

namespace Seiger\sCommerce\Payment {
    use Illuminate\Database\Eloquent\Model;
    use Illuminate\Support\Facades\DB;
    use Seiger\sCommerce\Interfaces\InstallmentPaymentMethodInterface;
    use Seiger\sCommerce\Interfaces\PaymentMethodInterface;
    use Seiger\sCommerce\Models\sPaymentMethod;

    abstract class BasePaymentMethod implements PaymentMethodInterface
    {
        protected sPaymentMethod $method;
        public $credentials = [];
        public $settings = [];

        public function __construct(string $identifier = '')
        {
            $this->method = sPaymentMethod::where('name', $this->getName())->where('identifier', $identifier)->first()
                ?? new sPaymentMethod(['name' => $this->getName(), 'class' => static::class, 'identifier' => $identifier]);
        }

        public function getId(): int
        {
            return (int) $this->method->id;
        }

        public function getIdentifier(): string
        {
            return $this->getName() . $this->method->identifier;
        }

        public function isActive(): bool
        {
            return (bool) $this->method->active;
        }

        public function defineAvailableModes(): array
        {
            return [];
        }
    }

    final readonly class LedgerEntry
    {
        public function __construct(
            public string $kind,
            public string $status,
            public float $amount,
            public string $currency,
            public string $provider,
            public ?string $providerRef = null,
            public ?string $parentProviderRef = null,
            public array $metadata = [],
            public ?\DateTimeImmutable $occurredAt = null,
        ) {
        }
    }

    final readonly class LedgerResult
    {
        public function __construct(public object $payment, public bool $created, public bool $changed, public ?string $previousStatus)
        {
        }
    }

    final class LedgerConflictException extends \RuntimeException
    {
    }

    final readonly class PaymentSummary
    {
        public function __construct(
            public string $currency,
            public int $totalMinor,
            public int $capturedMinor,
            public int $refundedMinor,
            public int $authorizedMinor,
            public bool $disputed,
            public int $paymentStatus,
            public array $ignoredCurrencies = [],
            public int $unresolvedLegacyRefunds = 0,
            public ?array $nextInstallment = null,
            public int $pendingMinor = 0,
        ) {
        }

        public function netMinor(): int
        {
            return max(0, $this->capturedMinor - $this->refundedMinor);
        }

        public function outstandingMinor(): int
        {
            return max(0, $this->totalMinor - $this->netMinor());
        }

        public function overpaidMinor(): int
        {
            return max(0, $this->netMinor() - $this->totalMinor);
        }

        public function allocatedMinor(): int
        {
            return $this->capturedMinor + $this->authorizedMinor + $this->pendingMinor;
        }
    }

    class PaymentFlow
    {
        /** Test switch: the n-th record() from now throws (1 = the next), as a refused ledger write would. */
        public static int $failIn = 0;

        private const KINDS = ['deposit', 'final', 'manual'];
        private const FAILURES = ['failed', 'rejected', 'expired', 'canceled'];
        private const RECEIVED = ['captured', 'disputed', 'refunded', 'partially_refunded'];

        public function record(Model $order, LedgerEntry $entry): LedgerResult
        {
            if (self::$failIn > 0 && --self::$failIn === 0) {
                throw new \RuntimeException('The ledger refused the entry.');
            }

            $currency = strtoupper(trim($entry->currency)) ?: strtoupper((string) $order->currency);

            if (self::toMinor($entry->amount) <= 0 || !in_array($entry->kind, [...self::KINDS, 'refund'], true)) {
                throw new \InvalidArgumentException('Ledger amount must be a positive amount with at most two decimals.');
            }

            if ($currency !== strtoupper((string) $order->currency)) {
                throw new \InvalidArgumentException("Ledger currency {$currency} differs from the order currency.");
            }

            $environment = $entry->metadata['environment'] ?? null;

            if ($environment !== null && $environment !== self::environmentOf($order)) {
                throw new \InvalidArgumentException('Ledger environment differs from the order environment.');
            }

            if (!preg_match('/\A[a-z0-9][a-z0-9_.:-]{0,31}\z/', $entry->provider)) {
                throw new \InvalidArgumentException('Provider must be a lowercase key of at most 32 characters.');
            }

            return DB::transaction(function () use ($order, $entry, $currency): LedgerResult {
                $existing = $entry->providerRef === null ? null : $this->findByProviderRef($entry->provider, $entry->providerRef);

                if ($existing !== null) {
                    if ((int) $existing->order_id !== (int) $order->getKey() || $existing->kind !== $entry->kind
                        || self::toMinor((string) $existing->amount) !== self::toMinor($entry->amount) || $existing->currency !== $currency
                        || $existing->parent_provider_ref !== $entry->parentProviderRef) {
                        throw new LedgerConflictException("Provider reference {$entry->provider}/{$entry->providerRef} was recorded with a different kind, amount, currency or parent.");
                    }

                    return $this->apply($order, $existing, $entry->status);
                }

                if ($entry->kind === 'refund') {
                    $parent = $entry->parentProviderRef === null ? null : $this->findByProviderRef($entry->provider, $entry->parentProviderRef);

                    if ($parent === null || (int) $parent->order_id !== (int) $order->getKey() || $parent->currency !== $currency) {
                        throw new \InvalidArgumentException('A refund needs a parent payment of the same order, provider and currency.');
                    }
                } elseif (!in_array($entry->status, ['pending', 'authorized', 'captured', ...self::FAILURES], true)) {
                    throw new \InvalidArgumentException('A payment row cannot start in this status.');
                }

                $id = DB::table('s_order_payments')->insertGetId([
                    'order_id' => $order->getKey(),
                    'sequence' => (int) DB::table('s_order_payments')->where('order_id', $order->getKey())->max('sequence') + 1,
                    'kind' => $entry->kind,
                    'status' => $entry->status,
                    'amount' => sprintf('%.2F', self::toMinor($entry->amount) / 100),
                    'currency' => $currency,
                    'provider' => $entry->provider,
                    'provider_ref' => $entry->providerRef,
                    'parent_provider_ref' => $entry->parentProviderRef,
                    'metadata' => json_encode($entry->metadata),
                ]);
                $this->sync($order);

                return new LedgerResult(DB::table('s_order_payments')->find($id), true, true, null);
            });
        }

        public function findByProviderRef(string $provider, string $providerRef): ?object
        {
            return DB::table('s_order_payments')->where('provider', $provider)->where('provider_ref', $providerRef)->first();
        }

        public function summary(Model $order): PaymentSummary
        {
            $captured = $refunded = $authorized = $pending = 0;
            $last = null;

            foreach (DB::table('s_order_payments')->where('order_id', $order->getKey())->orderBy('sequence')->get() as $row) {
                $amount = self::toMinor((string) $row->amount);

                if (in_array($row->kind, self::KINDS, true)) {
                    $captured += in_array($row->status, self::RECEIVED, true) ? $amount : 0;
                    $authorized += $row->status === 'authorized' ? $amount : 0;
                    $pending += $row->status === 'pending' ? $amount : 0;
                } elseif ($row->kind === 'refund' && $row->status === 'refunded') {
                    $refunded += $amount;
                }

                $last = $row->status;
            }

            $total = self::toMinor((string) $order->getAttributes()['cost']);
            $net = max(0, $captured - $refunded);
            $status = match (true) {
                $captured <= 0 => $last === 'pending' ? 1 : 0,
                $refunded > 0 && $net <= 0 => 6,
                $refunded > 0 && $net < $total => 7,
                $net < $total => 2,
                default => 3,
            };
            $schedule = PaymentSchedule::of($order);

            return new PaymentSummary(strtoupper((string) $order->currency), $total, $captured, $refunded, $authorized, false, $status, [], 0,
                $schedule ? PaymentSchedule::next($schedule, $captured + $authorized + $pending, max(0, $total - $net), $total) : null, $pending);
        }

        public static function toMinor(mixed $amount): int
        {
            return is_numeric($amount) ? (int) round((float) $amount * 100) : 0;
        }

        private function apply(Model $order, object $row, string $status): LedgerResult
        {
            $from = (string) $row->status;
            $allowed = match (true) {
                $from === 'pending' => in_array($status, ['authorized', 'captured', ...self::FAILURES], true),
                $from === 'authorized' => in_array($status, ['captured', ...self::FAILURES], true),
                in_array($from, self::FAILURES, true) => $status === 'captured',
                default => false,
            };

            if ($from === $status || !$allowed) {
                return new LedgerResult($row, false, false, $from);
            }

            DB::table('s_order_payments')->where('id', $row->id)->update(['status' => $status]);
            $this->sync($order);

            return new LedgerResult(DB::table('s_order_payments')->find($row->id), false, true, $from);
        }

        /** Through the model, as sCommerce does. */
        private function sync(Model $order): void
        {
            $order->payment_status = $this->summary($order)->paymentStatus;
            $order->save();
        }

        private static function environmentOf(Model $order): string
        {
            $meta = $order->getAttributes()['meta'] ?? null;
            $meta = is_string($meta) ? json_decode($meta, true) : $meta;
            $context = is_array($meta) ? ($meta['integration'] ?? null) : null;

            return !is_array($context) || ($context['environment'] ?? null) === 'live' ? 'live' : 'test';
        }
    }

    final class PaymentSchedule
    {
        public static function of(Model|array $order): array
        {
            $info = $order instanceof Model ? $order->getAttributes()['payment_info'] ?? null : ($order['payment_info'] ?? null);
            $info = is_string($info) ? json_decode($info, true) : $info;

            return is_array($info['schedule'] ?? null) ? $info['schedule'] : [];
        }

        public static function next(array $schedule, int $allocatedMinor, int $balanceDueMinor, ?int $totalMinor = null): ?array
        {
            if ($balanceDueMinor <= 0) {
                return null;
            }

            $schedule = array_values($schedule);
            $earlier = 0;

            foreach ($schedule as $index => $item) {
                $itemMinor = PaymentFlow::toMinor((string) ($item['amount'] ?? 0));

                if ($totalMinor !== null && $index === count($schedule) - 1) {
                    $itemMinor = max(0, $totalMinor - $earlier);
                }

                $earlier += $itemMinor;
                $covered = min($itemMinor, max(0, $allocatedMinor));
                $allocatedMinor -= $covered;

                if ($covered < $itemMinor) {
                    $amountMinor = min($itemMinor - $covered, $balanceDueMinor);

                    return ['id' => (string) ($item['id'] ?? ''), 'kind' => (string) ($item['kind'] ?? 'final'), 'amount' => round($amountMinor / 100, 2),
                        'amountMinor' => $amountMinor, 'due' => (string) ($item['due'] ?? 'checkout')];
                }
            }

            return null;
        }

        public static function nextPayment(Model $order, PaymentSummary $summary): ?array
        {
            if (self::of($order)) {
                return $summary->nextInstallment;
            }

            return self::next([['id' => '1', 'kind' => 'final', 'amount' => 0, 'due' => 'manual']], $summary->allocatedMinor(), $summary->outstandingMinor(), $summary->totalMinor);
        }

        public static function isDue(array $installment, Model $order): bool
        {
            return in_array((string) ($installment['due'] ?? 'checkout'), ['checkout', 'manual'], true);
        }

        public static function paymentRequest(Model $order, array $installment): array
        {
            $amountMinor = (int) ($installment['amountMinor'] ?? PaymentFlow::toMinor((string) $installment['amount']));

            return [
                'kind' => (string) $installment['kind'],
                'amount' => round($amountMinor / 100, 2),
                'currency' => strtoupper((string) $order->currency),
                'orderIdentifier' => (string) $order->identifier,
                'scheduleItem' => (string) $installment['id'],
                'key' => "installment/{$order->getKey()}/{$installment['id']}/{$amountMinor}",
            ];
        }

        public static function supports(?PaymentMethodInterface $method): bool
        {
            return $method instanceof InstallmentPaymentMethodInterface;
        }
    }
}
