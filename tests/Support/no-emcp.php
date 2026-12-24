<?php

/**
 * Registers and boots the aVoucher provider on a bare container without eMCP, in a fresh process,
 * renders the gift card tab of aFina's module, and prints the declared classes of the MCP layers (aVoucher's, aFina's, Laravel MCP and eMCP)
 * as JSON (expected: `[]`).
 */

require dirname(__DIR__) . '/bootstrap.php';

use Elcreator\aFina\Manager\PackageTabs;
use Elcreator\aFina\Manager\Ui;
use Elcreator\aFina\Security\Permissions;
use Elcreator\aVoucher\aVoucherServiceProvider;
use Elcreator\aVoucher\Manager\VoucherTab;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Events\Dispatcher;

$app = new Container();
Container::setInstance($app);
$app->instance('config', new Repository());
$app->instance('events', new Dispatcher($app));

$provider = new aVoucherServiceProvider($app);
$provider->register();
$provider->boot();

$site = avoucherBoot();
$site->singleton(PackageTabs::class);
(new aVoucherServiceProvider($site))->boot();
AvoucherTestCore::$manager = 5;
AvoucherTestCore::$permissions = [Permissions::VIEW, Permissions::MANAGE];
$page = ($site->make(PackageTabs::class)->get(VoucherTab::KEY)->render)([], new Ui($site->make('translator'), '/modules/x', '', VoucherTab::KEY, []));

if (!str_contains($page, '<form')) {
    exit(1);
}

echo json_encode(array_values(array_filter([...get_declared_classes(), ...get_declared_interfaces()],
    static fn (string $class) => str_contains($class, 'aVoucher\\Mcp\\') || str_contains($class, 'aFina\\Mcp\\')
        || str_starts_with($class, 'Laravel\\Mcp\\') || str_starts_with($class, 'EvolutionCMS\\eMCP\\'))));
