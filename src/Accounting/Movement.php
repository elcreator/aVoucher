<?php

namespace Elcreator\aVoucher\Accounting;

/** Kinds of liability movement: each changes what a card owes its holder by a signed amount. */
final class Movement
{
    /** The card was sold or granted: the liability arises. */
    public const ISSUE = 'issue';
    /** The card paid (part of) an order; a redemption that leaves a balance is a partial use. */
    public const REDEMPTION = 'redemption';
    /** Money of a redemption went back onto the card (a cancelled or refunded order it paid). */
    public const RESTORATION = 'restoration';
    /** The order that sold the card was refunded and the unused card voided. */
    public const REFUND = 'refund';
    /** A manager voided the card. */
    public const VOID = 'void';
    /** The card expired with money on it. */
    public const EXPIRY = 'expiry';
    /** What a card issued before movements were kept still owed when it was first moved. */
    public const OPENING = 'opening';
    /** An expired card is used again (its expiry was extended): what was released is owed again. */
    public const REINSTATEMENT = 'reinstatement';
    /** No amount: the card was classified after it had movements, so a consumer reading by cursor sees the decision. */
    public const CLASSIFICATION = 'classification';

    public const ALL = [self::ISSUE, self::REDEMPTION, self::RESTORATION, self::REFUND, self::VOID, self::EXPIRY, self::OPENING,
        self::REINSTATEMENT, self::CLASSIFICATION];
}
