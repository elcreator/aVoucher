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

#[Name('avoucher.treatment.approve')]
#[Description('For people only: an agent is always refused, as the choice cannot be undone and other packages book by it. Propose the rule with avoucher.treatment.propose instead; a person approves it in the manager, aFina module, tab Gift cards.')]
#[IsDestructive(false)]
class TreatmentApproveTool extends AvoucherTool implements WritesSite
{
    protected const PERMISSION = Permissions::MANAGE;

    protected function run(Operations $operations, array $args): array
    {
        return $operations->treatmentApprove($args);
    }

    /**
     * @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'treatment' => $schema->string()->description('The treatment the owner approved: single_purpose, multi_purpose, promotional, customer_credit or unknown')->required(),
            'from' => $schema->string()->description('First day it applies, YYYY-MM-DD')->required(),
            'sku' => $schema->string()->description('Card SKU, a prefix ending in * (GIFT-*), or * for every card (default *)'),
            'entity' => $schema->string()->description('Issuing entity (default: the configured issuer)'),
            'apply_to_unknown' => $schema->boolean()->description('Also classify the unknown cards issued from that day on'),
            'reason' => $schema->string()->description('Who decided and why, in the owner\'s words; kept with the rule')->required(),
        ];
    }
}
