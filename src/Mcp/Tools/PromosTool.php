<?php

namespace Elcreator\aVoucher\Mcp\Tools;

use Elcreator\aVoucher\Admin\Operations;
use Elcreator\aVoucher\Mcp\AvoucherTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('avoucher.promos')]
#[Description('Read-only. Promotions (promo code campaigns), newest first, at most 50 per page: id, name, running or not, the discount, usage and limits, validity window, number of codes and the public codes customers type. Generated single-use codes are never shown.')]
#[IsReadOnly]
class PromosTool extends AvoucherTool
{
    protected function run(Operations $operations, array $args): array
    {
        return $operations->promos($args);
    }

    /**
     * @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'status' => $schema->string()->description('active or disabled'),
            'page' => $schema->integer()->min(1)->description('Page, from 1'),
            'limit' => $schema->integer()->min(1)->max(50)->description('Items per page, at most 50 (default 20)'),
        ];
    }
}
