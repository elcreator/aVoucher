<?php

/**
 * Test bootstrap: stubs what the CMS would define at boot instead of booting
 * it. The database is in-memory SQLite built by aFina's and aVoucher's real migrations.
 */

require __DIR__ . '/autoload.php';

$root = str_replace('\\', '/', sys_get_temp_dir()) . '/avoucher-tests-' . getmypid();
@mkdir($root . '/core/custom', 0775, true);
@mkdir($root . '/storage/blade', 0775, true);

define('AVOUCHER_TEST_ROOT', $root);
define('EVO_BASE_PATH', $root . '/');
define('EVO_CORE_PATH', $root . '/core/');
define('EVO_STORAGE_PATH', $root . '/storage');

define('IN_MANAGER_MODE', false);
define('IN_INSTALL_MODE', false);
define('EVO_API_MODE', false);

/** Stands in for `EvolutionCMS\Core` so `evo()` resolves (`EVO_CLASS` is the documented seam). */
final class AvoucherTestCore
{
    public static ?AvoucherTestCore $instance = null;

    public static array $config = [];

    /** @var array<string, callable> */
    public static array $snippets = [];

    /** @var list<array<string, mixed>> what sendmail() was given */
    public static array $mails = [];

    public static bool $mailResult = true;

    public static int $webUser = 0;

    /** The manager eMCP runs a tool call as, and that manager's permissions. */
    public static int $manager = 0;

    /** @var list<string> */
    public static array $permissions = [];

    public function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    public function bound(string $abstract): bool
    {
        return \Illuminate\Container\Container::getInstance()->bound($abstract);
    }

    public function make(string $abstract, array $parameters = [])
    {
        return \Illuminate\Container\Container::getInstance()->make($abstract, $parameters);
    }

    public function getConfig(string $key, $default = null)
    {
        return self::$config[$key] ?? $default;
    }

    public function addSnippet($name, $code, $namespace = '#', array $defaults = []): void
    {
        self::$snippets[$namespace . $name] = $code;
    }

    public function getLoginUserID(string $context = ''): int
    {
        return match ($context) {
            'web' => self::$webUser,
            'mgr' => self::$manager,
            default => 0,
        };
    }

    public function hasPermission($pm, $context = ''): int
    {
        return (int) in_array($pm, self::$permissions, true);
    }

    public function sendmail($params = [], $msg = '', $files = []): bool
    {
        self::$mails[] = $params + ['logged' => \Elcreator\aVoucher\Delivery\EvoMailLogGuard::logging()];

        return self::$mailResult;
    }
}

define('EVO_CLASS', AvoucherTestCore::class);

require __DIR__ . '/helpers.php';

register_shutdown_function(static function () use ($root) {
    avoucherRemoveTree($root);
});
