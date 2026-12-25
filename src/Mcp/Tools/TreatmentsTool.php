<?php

namespace Elcreator\aVoucher\Mcp\Tools;

use Elcreator\aVoucher\Admin\Operations;
use Elcreator\aVoucher\Mcp\AvoucherTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('avoucher.treatments')]
#[Description('Read-only. The approved gift card treatment rules, newest first (50 per page, truncated when there are more): entity, SKU pattern, treatment (single_purpose, multi_purpose, promotional, customer_credit or unknown), the day it applies from, who approved it and why. With proposals=true instead the proposed rules, newest first (10 per page): status open, approved or declined, who proposed and decided them and why, and for an open one how many unknown cards it would classify now.')]
#[IsReadOnly]
class TreatmentsTool extends AvoucherTool
{
    protected function run(Operations $operations, array $args): array
    {
        return $operations->treatments($args);
    }

    /**
     * @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'entity' => $schema->string()->description('Only the rules of this issuing entity (default: all)'),
            'proposals' => $schema->boolean()->description('List the proposed rules instead of the approved ones'),
            'page' => $schema->integer()->description('Page (default 1)'),
        ];
    }
}
