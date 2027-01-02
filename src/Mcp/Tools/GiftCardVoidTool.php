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

#[Name('avoucher.giftcard.void')]
#[Description('For people only: an agent is always refused, as voiding a gift card cannot be undone. Tell the owner which card it is; a person voids it in the manager, aFina module, tab Gift cards.')]
class GiftCardVoidTool extends AvoucherTool implements DestructiveSite, WritesSite
{
    protected const PERMISSION = Permissions::MANAGE;

    public static function reversible(): bool
    {
        return false;
    }

    protected function run(Operations $operations, array $args): array
    {
        return $operations->giftcardVoid($args);
    }

    /**
     * @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'card' => $schema->string()->description('Card id (uuid) from avoucher.giftcards')->required(),
            'reason' => $schema->string()->description('Why, in the owner\'s words; kept in the journal')->required(),
            'amount_minor' => $schema->integer()->description('The balance the owner agreed to void, in minor units (balance_minor). If the card has another one by now, nothing is voided')->required(),
            'owed_minor' => $schema->integer()->description('What the card owes in the books, as shown to the owner (liability_minor, or the balance when that is null). If it owes another amount by now, nothing is voided')->required(),
            'confirm' => $schema->boolean()->description('Must be true, set only after the owner agreed to exactly this')->required(),
        ];
    }
}
