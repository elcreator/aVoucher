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

#[Name('avoucher.promo.create')]
#[Description('Create a promotion: a discount before tax (percent, or amount with currency), with optional limits and validity window. Optionally a public code customers type (code, echoed back) and/or single-use codes (generate: count), which are written to a file in the site\'s storage for the owner and never shown. Recorded with the manager and reason.')]
#[IsDestructive(false)]
class PromoCreateTool extends AvoucherTool implements WritesSite
{
    protected const PERMISSION = Permissions::MANAGE;

    protected function run(Operations $operations, array $args): array
    {
        return $operations->promoCreate($args);
    }

    /**
     * @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->description('Internal name of the promotion')->required(),
            'percent' => $schema->string()->description('Percent off, such as 10 or 12.5'),
            'amount' => $schema->string()->description('Fixed amount off, such as 5.00 (with currency)'),
            'currency' => $schema->string()->description('Currency of amount and min_subtotal, such as EUR'),
            'min_subtotal' => $schema->string()->description('Minimum goods subtotal, without gift cards and shipping'),
            'skus' => $schema->array()->items($schema->string())->description('Only these SKUs'),
            'categories' => $schema->array()->items($schema->integer())->description('Only products in these sCommerce category ids or their subcategories'),
            'max_uses' => $schema->integer()->min(1)->description('Paid orders in total'),
            'max_uses_per_customer' => $schema->integer()->min(1)->description('Paid orders per customer'),
            'starts' => $schema->string()->description('Valid from: with an offset, such as 2026-12-10T00:00:00+01:00, or without one in the site\'s time zone (the answer then says so in time_note)'),
            'ends' => $schema->string()->description('Valid until (exclusive), written like starts'),
            'stackable' => $schema->boolean()->description('May be combined with other stackable codes on one order'),
            'shipping' => $schema->boolean()->description('Also discounts shipping'),
            'code' => $schema->string()->description('A public code customers type, such as SUMMER10 (letters A-Z and digits)'),
            'generate' => $schema->integer()->min(1)->description('How many single-use codes to generate into a file on the server'),
            'reason' => $schema->string()->description('Why, in the owner\'s words; kept in the journal')->required(),
        ];
    }
}
