<?php

declare(strict_types=1);

namespace Cairo\Symfony;

use Cairo\Context;
use Cairo\Context\Canceled;
use Cairo\Http\Adapter;
use Cairo\Http\Request;
use Cairo\Http\Response;
use Cairo\Middleware;
use Cairo\Symfony\DependencyInjection\SessionPass;
use Cairo\Symfony\Session\StorageFactory;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\HttpKernel\TerminableInterface;
use Symfony\Component\Runtime\RunnerInterface;

/**
 * Makes the HTTP server for the kernel and serves it, until it is told to
 * stop. Symfony's front controller then ends the script with exit(0), which
 * Cairo counts as a clean end.
 */
final class Runner implements RunnerInterface
{
    /**
     * @param \Closure(): mixed $factory
     * @param array<string, mixed> $options
     */
    public function __construct(
        private readonly HttpKernelInterface $kernel,
        private readonly \Closure $factory,
        private readonly array $options,
    ) {
    }

    public function run(): int
    {
        if (!method_exists(Context::class, 'withoutCancel')) {
            throw new \LogicException('Cairo\\Symfony\\Runtime needs Cairo 0.12 or later');
        }
        $host = new Host();
        // What the app's cairo.yml sets is the file's, and the runtime's options set the rest.
        if ($host->configured('concurrency')) {
            $fibers = $host->fibers();
            if ($fibers && ($why = $this->phpSessions()) !== null) {
                throw new \LogicException("Cairo\\Symfony\\Runtime: cairo.yml asks for fiber mode (app.mode), which cannot serve this app: {$why}");
            }
        } else {
            $fibers = $this->fibers();
            $host->set('concurrency', $fibers ? 'fibers' : (string) ($this->options['concurrency'] ?? 'isolated'));
        }
        if (isset($this->options['threads'])) {
            $host->set('threads', $this->options['threads']);
        }
        if (isset($this->options['max_requests'])) {
            $host->set('maxRequests', (int) $this->options['max_requests']);
        }
        if ($fibers) {
            // Each request in flight has a kernel of its own, which the thread keeps.
            $host->set('maxInFlight', max(1, (int) ($this->options['in_flight'] ?? 8)));
            StorageFactory::sideBySide();
        }
        $timeout = (float) ($this->options['timeout'] ?? 30);
        if (!is_finite($timeout) || $timeout <= 0) {
            throw new \InvalidArgumentException("Cairo\\Symfony\\Runtime: timeout is {$timeout}: it takes the seconds a request may take, more than 0");
        }
        $http = $host->http((string) ($this->options['listen'] ?? ':8080'));
        $http->use(Middleware::timeout($timeout));
        $project = (string) ($this->options['project_dir'] ?? dirname((string) $_SERVER['SCRIPT_FILENAME'], 2));
        $inFile = method_exists($http, 'configured') && $http->configured('publicDir');
        if (is_dir($project . '/public') && !$inFile) {
            $http->publicDir($project . '/public');
        }
        CairoRoutes::load($http, $project, $this->kernel);
        $http->fallback($host->onEveryThread()
            ? $this->kernels($timeout, [$this->kernel], null)
            : $this->kernels($timeout, [], $fibers ? null : $_SERVER));
        $host->serve($http);
        return 0;
    }

    /**
     * Whether the thread serves its requests side by side, each in a fiber:
     * the default, and what `concurrency: fibers` asks for. An app whose
     * sessions are PHP's own cannot be served so, because PHP has one
     * session for a thread: by default it is served in isolated mode, which
     * the log says once, and with `concurrency: fibers` it is refused.
     */
    private function fibers(): bool
    {
        $asked = $this->options['concurrency'] ?? null;
        if ($asked !== null && $asked !== 'fibers') {
            return false;
        }
        $why = $this->phpSessions();
        if ($why === null) {
            return true;
        }
        if ($asked === 'fibers') {
            throw new \LogicException("Cairo\\Symfony\\Runtime: concurrency \"fibers\" cannot serve this app: {$why}");
        }
        $this->once("Cairo\\Symfony\\Runtime: serving in isolated mode: {$why}. The runtime option \"concurrency\": \"isolated\" asks for this mode and ends this notice");
        return false;
    }

    /**
     * Logs a line once for the server: each of its threads runs the front
     * controller, and so does the run that declares the server. The cache
     * directory remembers which process has said it.
     */
    private function once(string $line): void
    {
        $file = $this->kernel instanceof KernelInterface ? @fopen($this->kernel->getCacheDir() . '/cairo-runtime.notice', 'c+') : false;
        if ($file === false) {
            error_log($line);
            return;
        }
        flock($file, LOCK_EX);
        if (stream_get_contents($file) !== (string) getmypid()) {
            ftruncate($file, 0);
            rewind($file);
            fwrite($file, (string) getmypid());
            error_log($line);
        }
        flock($file, LOCK_UN);
        fclose($file);
    }

    /**
     * Why the app's sessions keep it out of fiber mode, or null when they
     * do not: it has none, CairoSymfonyBundle gave it sessions that are
     * their requests' own, or it names a storage factory of its own.
     */
    private function phpSessions(): ?string
    {
        if (!$this->kernel instanceof KernelInterface) {
            return null;
        }
        $this->kernel->boot();
        $container = $this->kernel->getContainer();
        if (!$container->hasParameter('session.storage.options')) {
            return null;
        }
        if (!$container->hasParameter(SessionPass::STORAGE)) {
            return 'it has sessions (framework.session), which are PHP\'s own, one for a thread. Register Cairo\\Symfony\\CairoSymfonyBundle in config/bundles.php for sessions that requests side by side can have';
        }
        if ($container->getParameter(SessionPass::STORAGE) === 'php') {
            return 'its sessions go through PHP\'s own (framework.session.storage_factory_id is session.storage.factory.php_bridge), one for a thread';
        }
        return null;
    }

    /**
     * The handler of every request. Each request in flight has a kernel of
     * its own: a kernel's services hold one request at a time. A kernel goes
     * back to the thread's free ones after terminate(), and Symfony resets
     * its services when it handles the next request.
     *
     * As under PHP-FPM, a client that leaves does not end its request in
     * the middle of its work: the kernel runs under a context that only the
     * request's deadline ends. A wait that ended with the client cut what
     * it waited on (a database connection), and the kernel's next request
     * found it dead.
     *
     * @param list<HttpKernelInterface> $free the kernels that a thread has already
     * @param array<string, mixed>|null $server the $_SERVER to make a kernel under, when a request has its own there
     */
    private function kernels(float $timeout, array $free, ?array $server): \Closure
    {
        $factory = $this->factory;
        return static function (Request $req, Context $client) use (&$free, $factory, $server, $timeout): Response {
            $whole = $client->withoutCancel(min($client->remaining(), $timeout));
            return $whole->run(static function () use ($req, $client, &$free, $factory, $server): Response {
                $kernel = array_pop($free) ?? ($server === null ? $factory() : self::kernel($factory, $server));
                $request = Adapter::toSymfony($req);
                $response = null;
                // Queued before the kernel runs: a request that is stopped at its deadline still ends here.
                Context::defer(static function () use ($kernel, $request, &$response, &$free): void {
                    try {
                        if ($response !== null && $kernel instanceof TerminableInterface) {
                            $kernel->terminate($request, $response);
                        }
                    } finally {
                        self::endSession($request);
                        // A kernel whose request did not come back from it is not used again.
                        if ($response !== null) {
                            $free[] = $kernel;
                        }
                    }
                });
                $response = $kernel->handle($request);
                return self::send($client, $response);
            });
        };
    }

    /**
     * Makes a kernel inside a request that has PHP's $_SERVER to itself
     * (isolated mode of a program, whose threads make their kernels as
     * requests come). An app reads its environment there while the kernel is
     * made and booted, and a request's $_SERVER is without the variables of
     * the process: so it has the front controller's meanwhile.
     *
     * @param \Closure(): mixed $factory
     * @param array<string, mixed> $server
     */
    private static function kernel(\Closure $factory, array $server): HttpKernelInterface
    {
        [$request, $_SERVER] = [$_SERVER, $server];
        try {
            $kernel = $factory();
            if ($kernel instanceof KernelInterface) {
                $kernel->boot();
            }
            return $kernel;
        } finally {
            $_SERVER = $request;
        }
    }

    /**
     * What PHP does as a request ends, however it ended: a session that is
     * still open is written and its lock given back. Symfony saves the
     * session before the response; this is for what was written to it
     * afterwards, and for a request that never came to its response.
     */
    private static function endSession(SymfonyRequest $request): void
    {
        if (!$request->hasSession(true)) {
            return;
        }
        try {
            $request->getSession()->save();
        } catch (\Throwable $e) {
            error_log('Cairo\\Symfony\\Runtime: saving the session as its request ended: ' . $e->getMessage());
        }
    }

    /**
     * A streamed response and a file are sent right here, to the request's
     * client, which only the request's own context reaches. That context
     * ends when the client leaves, and what was writing to it stops at its
     * next wait, as PHP stops a script that writes to a client that is gone.
     *
     * The response is sent as the kernel returned it, as Symfony's own
     * runner sends it under PHP-FPM (Response::send()): the kernel has
     * prepared it for the request (ResponseListener), and preparing it a
     * second time cost every request the same work again.
     */
    private static function send(Context $client, SymfonyResponse $response): Response
    {
        try {
            return $client->run(static fn (): Response => Adapter::fromSymfony($response));
        } catch (Canceled $e) {
            if (!$client->err() instanceof Canceled) {
                throw $e;
            }
            return new Response($response->getStatusCode());
        }
    }
}
