<?php

namespace Elcreator\aVoucher\Accounting;

/** One approved (or still unknown) classification of a card, from `effectiveFrom` on. */
final class Classification
{
    public function __construct(
        public readonly string $treatment,
        public readonly ?string $uuid = null,
        public readonly ?string $effectiveFrom = null,
        public readonly ?string $entity = null,
        public readonly string $source = 'none',
        public readonly ?string $reason = null,
        public readonly ?string $ruleUuid = null,
    ) {
    }

    public static function unknown(?string $entity = null): self
    {
        return new self(Treatment::UNKNOWN, entity: $entity);
    }

    public static function fromRow(object $row): self
    {
        return new self((string) $row->treatment, (string) $row->uuid, substr((string) $row->effective_from, 0, 10), (string) $row->entity,
            (string) $row->source, $row->reason === null ? null : (string) $row->reason, $row->rule_uuid === null ? null : (string) $row->rule_uuid);
    }

    public function known(): bool
    {
        return $this->treatment !== Treatment::UNKNOWN;
    }

    /** @return array<string, string|null> */
    public function toArray(): array
    {
        return [
            'value' => $this->treatment,
            'classification' => $this->uuid,
            'effective_from' => $this->effectiveFrom,
            'entity' => $this->entity,
            'source' => $this->source,
            'reason' => $this->reason,
            'rule' => $this->ruleUuid,
        ];
    }
}
