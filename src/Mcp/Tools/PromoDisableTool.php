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

#[Name('avoucher.promo.disable')]
#[Description('Disable a promotion: its codes stop working at checkout; orders that already used it keep their discount. Recorded with the manager and reason.')]
#[IsDestructive(false)]
class PromoDisableTool extends AvoucherTool implements WritesSite
{
    protected const PERMISSION = Permissions::MANAGE;

    protected function run(Operations $operations, array $args): array
    {
        return $operations->promoDisable($args);
    }

    /**
     * @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'promotion' => $schema->integer()->min(1)->description('Promotion id from avoucher.promos')->required(),
            'reason' => $schema->string()->description('Why, in the owner\'s words; kept in the journal')->required(),
        ];
    }
}
