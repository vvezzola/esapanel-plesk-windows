<?php

/**
 * The tests of the parts of the extension that do not need Plesk: php tests/run.php
 * Each function whose name starts with test_ is a test; an exception or a false check fails it.
 */

spl_autoload_register(function (string $class): void {
    if (strpos($class, 'Modules_Esapanel_') === 0) {
        require __DIR__ . '/../plib/library/' . str_replace('_', '/', substr($class, strlen('Modules_Esapanel_'))) . '.php';
    }
});

require __DIR__ . '/FakeEsapanel.php';
require __DIR__ . '/FakePlesk.php';

foreach (glob(__DIR__ . '/*Test.php') as $file) {
    require $file;
}

/**
 * @param  mixed  $expected
 * @param  mixed  $actual
 */
function same($expected, $actual, string $what = ''): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(($what !== '' ? $what . ': ' : '') . 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

function fails(callable $call, string $message): void
{
    try {
        $call();
    } catch (Modules_Esapanel_Exception $exception) {
        if (strpos($exception->getMessage(), $message) === false) {
            throw new RuntimeException('expected the message "' . $message . '", got "' . $exception->getMessage() . '"');
        }

        return;
    }

    throw new RuntimeException('expected a failure with "' . $message . '"');
}

$failed = 0;
$passed = 0;

foreach (get_defined_functions()['user'] as $function) {
    if (strpos($function, 'test_') !== 0) {
        continue;
    }

    try {
        $function();
        $passed++;
    } catch (Throwable $exception) {
        $failed++;
        echo 'FAIL ' . $function . ': ' . $exception->getMessage() . ' (' . basename($exception->getFile()) . ':' . $exception->getLine() . ")\n";
    }
}

echo $passed . ' passed, ' . $failed . " failed\n";
exit($failed === 0 ? 0 : 1);
