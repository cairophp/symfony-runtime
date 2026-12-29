<?php

declare(strict_types=1);

namespace Cairo\Symfony\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * The app outside `cairo serve`, with PHP's command line of the cairo binary
 * (CAIRO_BINARY), as `cairo php bin/console` and Composer's scripts run it.
 */
final class ConsoleTest extends TestCase
{
    private const FIXTURE = __DIR__ . '/fixture';

    /**
     * Building the container asks each bundle for its extension. Cairo up to
     * 0.13.2 ends a script of `cairo php` that looks for a class in the Cairo
     * namespace which is not there, as Symfony does for a bundle that does
     * not say it has none.
     */
    public function testTheContainerIsBuiltWithTheBundleUnderCairoPhp(): void
    {
        // A kernel environment of its own, so that the container is built here.
        $env = ['TEST_SESSIONS' => 'bundle', 'TEST_KERNEL' => 'console' . bin2hex(random_bytes(4))];
        $code = 'require "vendor/autoload.php"; $kernel = new App\Kernel(getenv("TEST_KERNEL"), false); $kernel->boot();'
            . ' echo $kernel->getContainer()->has("kernel") ? "booted" : "no container";';
        $php = new Process([self::binary(), 'php', '-r', $code], self::FIXTURE, $env, null, 60);
        $php->run();

        self::assertSame('booted', $php->getOutput(), $php->getErrorOutput());
        self::assertSame(0, $php->getExitCode());
    }

    /** Only a kernel is served: a script that returns something else has Symfony's own runner, also under `cairo run`. */
    public function testAScriptThatReturnsNoKernelHasSymfonysRunner(): void
    {
        $command = getenv('CAIRO_COMMAND') === 'run' ? 'run' : 'php';
        $script = new Process([self::binary(), $command, 'bin/greet.php'], self::FIXTURE, ['APP_ENV' => 'prod', 'APP_DEBUG' => '0'], null, 60);
        $script->run();

        self::assertSame("Hello from prod\n", $script->getOutput(), $script->getErrorOutput());
        self::assertSame(0, $script->getExitCode());
    }

    private static function binary(): string
    {
        $binary = getenv('CAIRO_BINARY');
        if (!$binary) {
            self::markTestSkipped('set CAIRO_BINARY to a cairo binary');
        }
        if (!is_file(self::FIXTURE . '/vendor/autoload_runtime.php')) {
            self::markTestSkipped('run tests/fixture/setup.sh first');
        }
        return $binary;
    }
}
