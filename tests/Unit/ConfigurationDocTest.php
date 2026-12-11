<?php

/**
 * docs/configuration.md must name every key of config/aVoucher.php (flattened to dot keys)
 * and every environment variable the package reads.
 */

/** @return list<string> */
function avoucherConfigKeys(array $config, string $prefix = ''): array
{
    $keys = [];

    foreach ($config as $key => $value) {
        $path = $prefix . $key;

        // A list (SKUs, ledger kinds, status codes) is one option; a map is flattened.
        if (is_array($value) && $value !== [] && !array_is_list($value)) {
            array_push($keys, ...avoucherConfigKeys($value, $path . '.'));
        } else {
            $keys[] = $path;
        }
    }

    return $keys;
}

function avoucherConfigDoc(): string
{
    return (string) file_get_contents(dirname(__DIR__, 2) . '/docs/configuration.md');
}

it('documents every key of config/aVoucher.php', function () {
    $config = (static fn () => require dirname(__DIR__, 2) . '/config/aVoucher.php')();
    $doc = avoucherConfigDoc();
    $missing = array_values(array_filter(avoucherConfigKeys($config), static fn (string $key) => !str_contains($doc, '`' . $key . '`')));

    expect($missing)->toBe([]);
});

it('documents every environment variable read by the package', function () {
    $names = [];

    foreach ([dirname(__DIR__, 2) . '/config', dirname(__DIR__, 2) . '/src'] as $dir) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            preg_match_all('/(?:\benv|\bgetenv)\(\s*[\'"]([A-Z0-9_]+)[\'"]|\$_ENV\[\s*[\'"]([A-Z0-9_]+)[\'"]/', (string) file_get_contents($file->getPathname()), $found);
            $names = array_merge($names, array_filter(array_merge($found[1], $found[2])));
        }
    }

    $names = array_values(array_unique($names));
    $doc = avoucherConfigDoc();

    expect($names)->not->toBe([])
        ->and(array_values(array_filter($names, static fn (string $name) => !str_contains($doc, '`' . $name . '`'))))->toBe([]);
});

it('states the shallow merge and shows an override example that is complete per section', function () {
    $config = (static fn () => require dirname(__DIR__, 2) . '/config/aVoucher.php')();
    $doc = avoucherConfigDoc();

    expect($doc)->toContain('mergeConfigFrom')->toContain('shallow');

    // The package merges config only at the top level (see aVoucherServiceProvider::register).
    expect(file_get_contents(dirname(__DIR__, 2) . '/src/aVoucherServiceProvider.php'))->toContain('mergeConfigFrom(');

    preg_match('/```php\n(.*?)```/s', $doc, $block);
    $example = eval('?>' . $block[1]);

    foreach ($example as $key => $value) {
        expect($config)->toHaveKey($key);

        if (is_array($value) && !array_is_list($value)) {
            expect(array_keys($value))->toBe(array_keys($config[$key]));
        }
    }

    foreach (array_keys(array_filter($config, static fn ($v) => is_array($v) && !array_is_list($v))) as $section) {
        expect($doc)->toContain('`' . $section . '`');
    }
});
