<?php

declare(strict_types=1);

/**
 * Tests of the extension's own library, without Plesk and without dependencies (the shared core has its own,
 * in the cPanel plugin's repository). Run on the built extension with Plesk's PHP, as tools/qa.sh test does:
 *   /usr/local/psa/admin/bin/php tests/unit/run.php <built extension folder>
 * Every tests/unit/*Test.php returns an array of name => closure; a closure fails by throwing.
 */

$build = rtrim((string)($argv[1] ?? dirname(__DIR__, 2) . '/dist/build'), '/');
require $build . '/plib/vendor/core/src/Autoload.php';
require __DIR__ . '/Fakes.php';
spl_autoload_register(static function (string $class) use ($build): void {
    if (str_starts_with($class, 'Modules_Autoinstallssl_')) {
        $file = $build . '/plib/library/' . str_replace('_', '/', substr($class, strlen('Modules_Autoinstallssl_'))) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});

function check(bool $condition, string $what): void
{
    if (!$condition) {
        throw new RuntimeException('expected: ' . $what);
    }
}

function same(mixed $expected, mixed $actual, string $what = ''): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(($what !== '' ? $what . ': ' : '') . 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

/** @param class-string<Throwable> $class */
function throws(string $class, callable $call, string $what = ''): Throwable
{
    try {
        $call();
    } catch (Throwable $e) {
        if ($e instanceof $class) {
            return $e;
        }
        throw new RuntimeException(($what !== '' ? $what . ': ' : '') . 'expected ' . $class . ', got ' . get_class($e) . ': ' . $e->getMessage());
    }
    throw new RuntimeException(($what !== '' ? $what . ': ' : '') . 'expected ' . $class . ', nothing was thrown');
}

$failed = 0;
$passed = 0;
foreach (glob(__DIR__ . '/*Test.php') ?: [] as $testFile) {
    $suite = basename($testFile, '.php');
    foreach (require $testFile as $name => $test) {
        Fake::reset();
        try {
            $test();
            $passed++;
        } catch (Throwable $e) {
            $failed++;
            echo 'FAIL ', $suite, ' / ', $name, "\n     ", get_class($e), ': ', $e->getMessage(), ' (', basename($e->getFile()), ':', $e->getLine(), ")\n";
        }
    }
}
echo $failed === 0 ? "OK, $passed tests\n" : "$failed failed, $passed passed\n";
exit($failed === 0 ? 0 : 1);
