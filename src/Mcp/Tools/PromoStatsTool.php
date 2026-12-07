<?php

namespace Elcreator\aVoucher\Mcp\Tools;

use Elcreator\aVoucher\Admin\Operations;
use Elcreator\aVoucher\Mcp\AvoucherTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('avoucher.promo.stats')]
#[Description('Read-only. Usage of one promotion, or of all (at most 50): paid orders that used it, reservations in progress, codes, test orders and the discount given per currency.')]
#[IsReadOnly]
class PromoStatsTool extends AvoucherTool
{
    protected function run(Operations $operations, array $args): array
    {
        return $operations->promoStats($args);
    }

    /**
     * @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'promotion' => $schema->integer()->min(1)->description('Promotion id from avoucher.promos; omit for all'),
        ];
    }
}
