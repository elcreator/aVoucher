<?php

namespace Elcreator\aVoucher\GiftCards;

/** What one issue run did for an order. */
final readonly class IssueReport
{
    /** @param list<IssueFailure> $refusals lines that issued nothing */
    public function __construct(public int $issued = 0, public int $existing = 0, public array $refusals = [])
    {
    }
}
