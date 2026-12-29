<?php

declare(strict_types=1);

namespace Cairo\Symfony;

use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Runtime\ResolverInterface;
use Symfony\Component\Runtime\RunnerInterface;
use Symfony\Component\Runtime\SymfonyRuntime;

/**
 * Symfony's runtime, with a runner that serves the kernel on Cairo when the
 * front controller runs under `cairo serve` or, from Cairo 0.21, `cairo run`,
 * and Symfony's own runner anywhere else (the console, PHP-FPM, tests).
 *
 * Its options (APP_RUNTIME_OPTIONS, or extra.runtime in composer.json):
 * listen (':8080'), concurrency ('fibers', the default, or 'isolated'),
 * in_flight (8: the requests a thread has under way in fiber mode, each
 * with a kernel of its own), timeout (30: the seconds a request may take),
 * threads, max_requests, and Symfony's own.
 */
final class Runtime extends SymfonyRuntime
{
    private ?ResolverInterface $resolver = null;

    public function getResolver(callable $callable, ?\ReflectionFunction $reflector = null): ResolverInterface
    {
        return $this->resolver = parent::getResolver($callable, $reflector);
    }

    public function getRunner(?object $application): RunnerInterface
    {
        // A script of a folder (`cairo serve public/`) answers one request, as under PHP-FPM.
        $served = PHP_SAPI === 'cairo' && !isset($_SERVER['REQUEST_METHOD']);
        if (!$served && !($application instanceof HttpKernelInterface && Host::isProgram())) {
            return parent::getRunner($application);
        }
        if (!$application instanceof HttpKernelInterface) {
            throw new \LogicException(sprintf('cairo serve runs a Symfony app whose front controller returns a kernel (HttpKernelInterface), not %s', get_debug_type($application)));
        }
        return new Runner($application, $this->factory($application), $this->options);
    }

    /**
     * Makes the app anew, for one kernel per request in flight. It has the
     * front controller's function and its arguments and not the resolver,
     * whose reflection objects Cairo cannot copy to another thread.
     *
     * @return \Closure(): mixed
     */
    private function factory(HttpKernelInterface $application): \Closure
    {
        if ($this->resolver === null) {
            return static fn (): HttpKernelInterface => $application;
        }
        [$app, $args] = $this->resolver->resolve();
        return static fn (): mixed => $app(...$args);
    }
}
