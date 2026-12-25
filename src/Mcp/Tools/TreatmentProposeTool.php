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

#[Name('avoucher.treatment.propose')]
#[Description('Propose how gift cards are treated in the books, from a day on: single_purpose (tax known and due at sale), multi_purpose (taxed when spent), promotional (given away, using it is a discount), customer_credit (a credit owed to the customer) or unknown (cards wait for review). It classifies nothing: a person approves or declines it in the manager, aFina module, tab Gift cards. Approving also classifies the unknown cards issued from that day on that no more specific rule covers; the answer says how many that is now (unknown_cards). The same open proposal is stored once, and a rule a person decided is not proposed again.')]
#[IsDestructive(false)]
class TreatmentProposeTool extends AvoucherTool implements WritesSite
{
    protected const PERMISSION = Permissions::MANAGE;

    protected function run(Operations $operations, array $args): array
    {
        return $operations->treatmentPropose($args);
    }

    /**
     * @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'treatment' => $schema->string()->description('The proposed treatment: single_purpose, multi_purpose, promotional, customer_credit or unknown')->required(),
            'from' => $schema->string()->description('First day it applies, YYYY-MM-DD')->required(),
            'sku' => $schema->string()->description('Card SKU, a prefix ending in * (GIFT-*), or * for every card (default *)'),
            'entity' => $schema->string()->description('Issuing entity (default: the configured issuer)'),
            'reason' => $schema->string()->description('Why this treatment fits and who suggested it; the person who decides reads it')->required(),
        ];
    }
}
