<?php

namespace Elcreator\aVoucher\Mcp\Tools;

use Elcreator\aFina\Security\Permissions;
use Elcreator\aVoucher\Admin\Operations;
use Elcreator\aVoucher\Mcp\AvoucherTool;
use EvolutionCMS\eMCP\Contracts\DestructiveSite;
use EvolutionCMS\eMCP\Contracts\WritesSite;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('avoucher.giftcard.release')]
#[Description('For people only: an agent is always refused, as releasing what an expired gift card owes cannot be undone. List such cards with avoucher.giftcards (expired=true) and tell the owner; a person releases one in the manager, aFina module, tab Gift cards.')]
class GiftCardReleaseTool extends AvoucherTool implements DestructiveSite, WritesSite
{
    protected const PERMISSION = Permissions::MANAGE;

    public static function reversible(): bool
    {
        return false;
    }

    protected function run(Operations $operations, array $args): array
    {
        return $operations->giftcardRelease($args);
    }

    /**
     * @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'card' => $schema->string()->description('Card id (uuid) from avoucher.giftcards')->required(),
            'amount_minor' => $schema->integer()->description('The amount the owner agreed to release, in minor units (owed_minor); needed with confirm. If the card owes another amount by now, nothing is released'),
            'expired_on' => $schema->string()->description('The expiry day (YYYY-MM-DD) the owner agreed to (expired_on); needed with confirm. If the card expired on another day by now, nothing is released'),
            'confirm' => $schema->boolean()->description('true only after the owner agreed to exactly this card, amount and expiry day'),
            'reason' => $schema->string()->description('Optional: why, in the owner\'s words; kept in the journal'),
        ];
    }
}
