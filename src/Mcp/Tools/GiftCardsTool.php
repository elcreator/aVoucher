<?php

namespace Elcreator\aVoucher\Mcp\Tools;

use Elcreator\aVoucher\Admin\Operations;
use Elcreator\aVoucher\Mcp\AvoucherTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('avoucher.giftcards')]
#[Description('Read-only. Gift cards of an order, the cards whose code ends with given last 4 characters (oldest first, 20 a page, found = how many), one card by its id, with review=true the cards whose accounting treatment is unknown, or with expired=true the expired cards that still owe money (owed_minor, at most 20 a page): card id, masked code (****-WP4C), order, environment, status, nominal and balance in minor units, expiry, whether it was emailed, treatment, what it still owes (liability), its journal and liability movements. Never the full code; never send a full code as an argument.')]
#[IsReadOnly]
class GiftCardsTool extends AvoucherTool
{
    protected function run(Operations $operations, array $args): array
    {
        return $operations->giftcards($args);
    }

    /**
     * @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'order' => $schema->string()->description('Order id in the shop, such as 1001'),
            'source' => $schema->string()->description('Order source (default: the configured one, scommerce)'),
            'last4' => $schema->string()->description('Exactly the last 4 characters of the code, such as WP4C'),
            'card' => $schema->string()->description('Card id (uuid), never the code'),
            'review' => $schema->boolean()->description('List the cards whose treatment is unknown, oldest first, for a manager to classify'),
            'expired' => $schema->boolean()->description('List the expired cards that still owe money, oldest first, for a manager to release'),
            'page' => $schema->integer()->description('Page of the expired list or of the cards found by last4, 20 cards each (default 1)'),
            'environment' => $schema->string()->description('live or test'),
            'journal' => $schema->boolean()->description('Include each card\'s journal and liability movements (default true)'),
        ];
    }
}
