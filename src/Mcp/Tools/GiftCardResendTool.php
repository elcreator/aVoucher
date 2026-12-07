<?php

namespace Elcreator\aVoucher\Mcp\Tools;

use Elcreator\aFina\Security\Permissions;
use Elcreator\aVoucher\Admin\Operations;
use Elcreator\aVoucher\Mcp\AvoucherTool;
use EvolutionCMS\eMCP\Contracts\WritesSite;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('avoucher.giftcard.resend')]
#[Description('Email the active gift cards of an order again: the same codes, nothing new is issued, to the buyer or the recipient named at checkout (never to another address). Use when the customer did not get the code. Recorded with the manager and reason.')]
#[IsDestructive(false)]
class GiftCardResendTool extends AvoucherTool implements WritesSite
{
    protected const PERMISSION = Permissions::MANAGE;

    protected function run(Operations $operations, array $args): array
    {
        return $operations->giftcardResend($args);
    }

    /**
     * @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'order' => $schema->string()->description('Order id in the shop')->required(),
            'source' => $schema->string()->description('Order source (default: the configured one)'),
            'reason' => $schema->string()->description('Why, in the owner\'s words; kept in the journal')->required(),
        ];
    }
}
