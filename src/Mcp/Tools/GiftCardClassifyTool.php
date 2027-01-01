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

#[Name('avoucher.giftcard.classify')]
#[Description('For people only: an agent is always refused, as the choice cannot be undone and other packages book by it. Tell the owner which card waits; a person classifies it in the manager, aFina module, tab Gift cards. If a rule for its SKU would fit, propose it with avoucher.treatment.propose; a person approves it there.')]
#[IsDestructive(false)]
class GiftCardClassifyTool extends AvoucherTool implements WritesSite
{
    protected const PERMISSION = Permissions::MANAGE;

    protected function run(Operations $operations, array $args): array
    {
        return $operations->giftcardClassify($args);
    }

    /**
     * @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'card' => $schema->string()->description('Card id (uuid) from avoucher.giftcards')->required(),
            'treatment' => $schema->string()->description('The treatment the owner decided: single_purpose, multi_purpose, promotional or customer_credit')->required(),
            'from' => $schema->string()->description('First day it applies, YYYY-MM-DD (default: the issue day)'),
            'reason' => $schema->string()->description('Who decided and why, in the owner\'s words; kept with the classification')->required(),
            'confirm' => $schema->boolean()->description('Needed to change a treatment already decided, only after the owner agreed'),
            'classification' => $schema->string()->description('The id of the classification the owner was shown (treatment.classification). If another one is the latest by now, nothing is recorded'),
        ];
    }
}
