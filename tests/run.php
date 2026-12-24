<?php
// Minimal test runner (the project has no composer/phpunit). Usage: php tests/run.php
$GLOBALS['__tests'] = 0;
$GLOBALS['__fails'] = 0;

function eq($expected, $actual, string $msg = ''): void {
    if (!__same($expected, $actual)) {
        throw new RuntimeException(($msg !== '' ? $msg . ': ' : '')
            . 'expected ' . json_encode($expected) . ' got ' . json_encode($actual));
    }
}

function __same($a, $b): bool {
    if (is_array($a) && is_array($b)) {
        if (array_keys($a) !== array_keys($b)) return false;
        foreach ($a as $k => $v) if (!__same($v, $b[$k])) return false;
        return true;
    }
    if (is_numeric($a) && is_numeric($b) && !is_string($a) && !is_string($b)) {
        return abs((float)$a - (float)$b) < 1e-6;
    }
    return $a === $b;
}

function t(string $name, callable $fn): void {
    $GLOBALS['__tests']++;
    try {
        $fn();
        echo "  ok   $name\n";
    } catch (Throwable $e) {
        $GLOBALS['__fails']++;
        echo "  FAIL $name\n       " . $e->getMessage() . "\n";
    }
}

foreach (glob(__DIR__ . '/*Test.php') as $file) {
    echo basename($file) . "\n";
    require $file;
}
echo "\n{$GLOBALS['__tests']} tests, {$GLOBALS['__fails']} failed\n";
exit($GLOBALS['__fails'] > 0 ? 1 : 0);
