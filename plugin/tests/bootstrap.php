<?php

declare(strict_types=1);

spl_autoload_register(static function (string $class): void {
    $prefix = 'GlpiPlugin\\Oncall\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $relative = substr($class, strlen($prefix));
    $file = dirname(__DIR__) . '/src/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});

final class TestRunner
{
    private int $passed = 0;
    private int $failed = 0;

    public function test(string $name, callable $fn): void
    {
        try {
            $fn();
            $this->passed++;
            echo "  [PASS] {$name}\n";
        } catch (\Throwable $e) {
            $this->failed++;
            echo "  [FAIL] {$name}: {$e->getMessage()} ({$e->getFile()}:{$e->getLine()})\n";
        }
    }

    public function finish(string $suiteName): void
    {
        $total = $this->passed + $this->failed;
        echo "Suite {$suiteName}: {$this->passed}/{$total} passed";
        if ($this->failed > 0) {
            echo " ({$this->failed} failed)\n";
            exit(1);
        }
        echo "\n";
    }
}

function assertSame(mixed $expected, mixed $actual, string $message = ''): void
{
    if ($expected !== $actual) {
        $exp = var_export($expected, true);
        $act = var_export($actual, true);
        throw new RuntimeException(($message !== '' ? "{$message}: " : '') . "expected {$exp}, got {$act}");
    }
}

function assertTrue(bool $condition, string $message = 'Expected true'): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function assertFalse(bool $condition, string $message = 'Expected false'): void
{
    if ($condition) {
        throw new RuntimeException($message);
    }
}

function assertContains(string $needle, string $haystack, string $message = ''): void
{
    if (!str_contains($haystack, $needle)) {
        throw new RuntimeException(($message !== '' ? "{$message}: " : '') . "expected string to contain '{$needle}'");
    }
}

function assertNotContains(string $needle, string $haystack, string $message = ''): void
{
    if (str_contains($haystack, $needle)) {
        throw new RuntimeException(($message !== '' ? "{$message}: " : '') . "expected string NOT to contain '{$needle}'");
    }
}

function assertThrows(string $exceptionClass, callable $fn, string $message = ''): void
{
    try {
        $fn();
    } catch (\Throwable $e) {
        if ($e instanceof $exceptionClass) {
            return;
        }
        throw new RuntimeException(
            ($message !== '' ? "{$message}: " : '') . "expected {$exceptionClass}, got " . get_class($e)
        );
    }
    throw new RuntimeException(($message !== '' ? "{$message}: " : '') . "expected {$exceptionClass}, nothing thrown");
}
