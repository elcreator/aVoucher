<?php

namespace Elcreator\aVoucher\Mcp;

use Elcreator\aVoucher\aVoucherServiceProvider;
use EvolutionCMS\eMCP\Contracts\ToolProvider as Contract;
use Illuminate\Container\Container;

/**
 * Offers aVoucher to AI agents through eMCP (evolution-cms/emcp), a soft dependency: the service
 * provider registers this class only when eMCP is installed, so nothing under Mcp is loaded on a
 * site without it.
 */
final class ToolProvider implements Contract
{
    public const TOOLS = [
        Tools\GiftCardsTool::class, Tools\PromosTool::class, Tools\PromoStatsTool::class,
        Tools\GiftCardResendTool::class, Tools\PromoCreateTool::class, Tools\PromoDisableTool::class,
        Tools\GiftCardVoidTool::class, Tools\TreatmentsTool::class, Tools\TreatmentApproveTool::class, Tools\GiftCardClassifyTool::class,
        Tools\GiftCardReleaseTool::class, Tools\TreatmentProposeTool::class,
    ];

    public function server(): string
    {
        $app = Container::getInstance();

        return $app->bound('config') ? (string) $app['config']->get('cms.settings.' . aVoucherServiceProvider::NAME . '.mcp.server', 'content') : 'content';
    }

    public function tools(): array
    {
        return self::TOOLS;
    }
}
