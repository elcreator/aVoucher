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
#[Description('DESTRUCTIVE: void one unused gift card (balance still equal to its nominal), for example of a refunded order; the code stops working for good. A partly spent card is refused. Only with the owner\'s explicit consent: say which card (****-last4, order) and what follows, then call with confirm=true.')]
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
            'confirm' => $schema->boolean()->description('Must be true, set only after the owner agreed to exactly this')->required(),
        ];
    }
}
