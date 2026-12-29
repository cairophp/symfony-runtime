<?php

declare(strict_types=1);

namespace Cairo\Symfony\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Serves the fixture app (tests/fixture, set up by tests/fixture/setup.sh)
 * with `cairo serve public/index.php` (CAIRO_BINARY), through its own front
 * controller, and talks to it over HTTP. With CAIRO_COMMAND=run every test
 * serves it with `cairo run`, which a binary has from Cairo 0.21 on.
 */
final class ServerTest extends TestCase
{
    private const FIXTURE = __DIR__ . '/fixture';

    private ?Process $server = null;
    private string $base = '';

    public function testTheFrontControllerIsServed(): void
    {
        $this->start([]);
        self::assertSame([200, "Hello cairo from Symfony\n"], array_slice($this->get('/hello/cairo'), 0, 2));
        self::assertSame([200, "User-agent: *\nDisallow:\n"], array_slice($this->get('/robots.txt'), 0, 2), 'public/ is the document root, served by Go');
        self::assertSame(404, $this->get('/no-such-route')[0], "an unknown route gets Symfony's 404");
        $h = curl_init($this->base . '/form');
        curl_setopt_array($h, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POSTFIELDS => 'name=Ada', CURLOPT_USERAGENT => 'test-agent']);
        self::assertSame(['name' => 'Ada', 'agent' => 'test-agent'], json_decode((string) curl_exec($h), true));
    }

    /**
     * config/cairo.php: Cairo answers its routes beside the kernel's, and
     * the Symfony route of the same path is never reached, which the log
     * says.
     */
    public function testConfigCairoPhpDeclaresRoutesBesideTheKernel(): void
    {
        $this->start([]);
        self::assertSame([200, "cairo\n"], array_slice($this->get('/from-cairo-file'), 0, 2));
        self::assertSame([200, "cairo 7\n"], array_slice($this->get('/beside/7'), 0, 2));
        self::assertSame([200, "Hello cairo from Symfony\n"], array_slice($this->get('/hello/cairo'), 0, 2));
        self::assertStringContainsString(
            'GET /beside/{id} is answered by config/cairo.php in PHP: the Symfony route of the same path',
            $this->server?->getOutput() . $this->server?->getErrorOutput(),
        );
    }

    /**
     * In fiber mode each request in flight on a thread has a kernel of its
     * own: the request state in a kernel's services is not another request's.
     */
    public function testFiberModeGivesEachRequestItsKernel(): void
    {
        $this->start(['concurrency' => 'fibers', 'threads' => 1, 'in_flight' => 20]);
        $this->get('/hello/warm');

        $n = 20;
        $paths = [];
        for ($i = 0; $i < $n; $i++) {
            $paths[] = "/visit/v{$i}?wait=500000";
        }
        [$answers, $elapsed] = $this->together($paths);

        $kernels = [];
        foreach ($answers as $i => $answer) {
            $visit = json_decode($answer, true);
            self::assertSame("v{$i}", $visit['visitor'] ?? null, "request {$i} saw another request's kernel");
            $kernels[$visit['kernel']] = true;
        }
        self::assertCount($n, $kernels, 'the requests in flight together had a kernel each');
        // Each waits 0.5 s, on one PHP thread: together, not one after another.
        self::assertLessThan(2.0, $elapsed);
    }

    /**
     * Symfony makes a request's locale PHP's default one, which is each
     * request's own in fiber mode from Cairo 0.13.2: a request that waited
     * formats by its own locale, not by that of the request that ran last.
     */
    public function testTheDefaultLocaleIsTheRequestsOwnInFiberMode(): void
    {
        if (!extension_loaded('intl')) {
            self::markTestSkipped('needs ext/intl');
        }
        $this->start(['concurrency' => 'fibers', 'threads' => 1, 'in_flight' => 20]);

        $all = ['en_US', 'de_DE', 'fr_FR', 'de_CH', 'en_IN'];
        $paths = $locales = [];
        for ($i = 0; $i < 20; $i++) {
            $locales[$i] = $all[$i % count($all)];
            // The later a request starts, the sooner it ends: each one comes back among the others.
            $paths[] = "/locale/{$locales[$i]}?wait=" . (600_000 - $i * 20_000);
        }
        [$answers] = $this->together($paths);

        $forms = [];
        foreach ($answers as $i => $answer) {
            $seen = json_decode($answer, true);
            self::assertSame($locales[$i], $seen['default'] ?? null, "request {$i} had another request's locale");
            self::assertSame($seen['own'], $seen['number'], "request {$i} formatted by another request's locale");
            $forms[$seen['own']] = true;
        }
        self::assertGreaterThan(1, count($forms), 'the locales write the number differently');
    }

    /**
     * The front controller ends the thread's script with exit() once the
     * runner returns: a recycled thread is still a clean end.
     */
    public function testThreadsAreRecycled(): void
    {
        // Two threads: with one, a program of `cairo run` answers on its own thread, which nothing replaces.
        $this->start(['threads' => 2, 'max_requests' => 3]);
        for ($i = 0; $i < 12; $i++) {
            self::assertSame([200, "Hello r{$i} from Symfony\n"], array_slice($this->get("/hello/r{$i}"), 0, 2));
        }
        $deadline = microtime(true) + 10;
        while (!str_contains($this->server->getErrorOutput(), 'php thread recycled')) {
            if (microtime(true) > $deadline) {
                self::fail("no thread was recycled:\n" . $this->server->getErrorOutput());
            }
            usleep(50_000);
        }
        self::assertStringNotContainsString('stopped unexpectedly', $this->server->getErrorOutput());
    }

    /** With no concurrency option the requests of a thread run side by side, eight at a time. */
    public function testFiberModeIsTheDefault(): void
    {
        $this->start(['threads' => 1]);
        $paths = [];
        for ($i = 0; $i < 16; $i++) {
            $paths[] = "/visit/v{$i}?wait=400000";
        }
        [$answers, $elapsed] = $this->together($paths);
        $kernels = [];
        foreach ($answers as $i => $answer) {
            $visit = json_decode($answer, true);
            self::assertSame("v{$i}", $visit['visitor'] ?? null);
            $kernels[$visit['kernel']] = true;
        }
        self::assertCount(8, $kernels, 'in_flight is 8 by default: sixteen requests ran on eight kernels');
        // Two rounds of eight, 0.4 s each: not one request after another (6.4 s).
        self::assertGreaterThan(0.75, $elapsed);
        self::assertLessThan(3.0, $elapsed);
    }

    public function testTheRequestsInFlightAreCapped(): void
    {
        $this->start(['threads' => 1, 'in_flight' => 3]);
        [$answers, $elapsed] = $this->together(array_fill(0, 9, '/visit/x?wait=300000'));
        $kernels = [];
        foreach ($answers as $answer) {
            $kernels[json_decode($answer, true)['kernel']] = true;
        }
        self::assertLessThanOrEqual(3, count($kernels));
        self::assertGreaterThan(0.85, $elapsed, 'nine requests of 0.3 s, three at a time');
    }

    /**
     * A client that leaves does not end its request in the middle of its
     * work, in either mode: what the request waited on would be cut.
     */
    #[DataProvider('modes')]
    public function testARequestRunsOnWhenItsClientLeaves(string $mode): void
    {
        $this->start(['threads' => 1, 'concurrency' => $mode]);
        $mark = sys_get_temp_dir() . "/cairo-symfony-runtime-test/left-{$mode}.done";
        @unlink($mark);
        $h = curl_init("{$this->base}/slow/left-{$mode}?wait=600000");
        curl_setopt_array($h, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT_MS => 100]);
        self::assertFalse(curl_exec($h), 'the client gave up after 0.1 s');
        $deadline = microtime(true) + 10;
        while (!is_file($mark)) {
            self::assertLessThan($deadline, microtime(true), 'the request did not run to its end');
            usleep(20_000);
        }
        self::assertSame([200, "Hello after from Symfony\n"], array_slice($this->get('/hello/after'), 0, 2));
    }

    /** A streamed response is its client's: it arrives piece by piece, and stops when the client is gone. */
    public function testAStreamStopsWhenItsClientLeaves(): void
    {
        $this->start(['threads' => 1]);
        $dir = sys_get_temp_dir() . '/cairo-symfony-runtime-test';
        [$status, $body] = $this->get('/stream/whole');
        self::assertSame(200, $status);
        self::assertSame(10, substr_count($body, 'piece '));
        self::assertFileExists("{$dir}/whole.done");

        @unlink("{$dir}/gone.done");
        $h = curl_init("{$this->base}/stream/gone");
        curl_setopt_array($h, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT_MS => 250]);
        curl_exec($h);
        self::assertSame(CURLE_OPERATION_TIMEDOUT, curl_errno($h), 'the client gave up after 0.25 s');
        // The stream would take a second; by 1.5 s it has ended either way.
        usleep(1_500_000);
        self::assertFileDoesNotExist("{$dir}/gone.done", 'the stream ran to its end for nobody');
        self::assertLessThan(10, (int) file_get_contents("{$dir}/gone.pieces"));
        self::assertSame([200, "Hello after from Symfony\n"], array_slice($this->get('/hello/after'), 0, 2));
    }

    /** @return array<string, array{0: string}> */
    public static function modes(): array
    {
        return ['fibers' => ['fibers'], 'isolated' => ['isolated']];
    }

    /** Past the timeout a request is stopped and answered with 504, and its kernel is not used again. */
    public function testARequestIsStoppedAtItsTimeout(): void
    {
        $this->start(['threads' => 1, 'timeout' => 0.5]);
        $start = microtime(true);
        self::assertSame(504, $this->get('/slow/late?wait=5000000')[0]);
        self::assertLessThan(3.0, microtime(true) - $start);
        self::assertFileDoesNotExist(sys_get_temp_dir() . '/cairo-symfony-runtime-test/late.done');
        self::assertSame([200, "Hello after from Symfony\n"], array_slice($this->get('/hello/after'), 0, 2));
    }

    /**
     * With the runtime's bundle a session is its request's own, so an app
     * with sessions is served in fiber mode: visitors whose requests wait
     * on one thread at the same time each keep their own count.
     */
    public function testSessionsAreTheirRequestsOwnInFiberMode(): void
    {
        $this->start(['threads' => 1], ['TEST_SESSIONS' => 'bundle']);
        $n = 8;
        [$first, ] = $this->together(array_fill(0, $n, '/count?wait=300000'), cookies: array_fill(0, $n, ''));
        $ids = [];
        foreach ($first as $answer) {
            $count = json_decode($answer, true);
            self::assertSame(1, $count['n'] ?? null);
            self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $count['id']);
            $ids[] = $count['id'];
        }
        self::assertCount($n, array_unique($ids), 'each visitor has a session of their own');

        [$second, $elapsed] = $this->together(array_fill(0, $n, '/count?wait=300000'), cookies: $ids);
        foreach ($second as $i => $answer) {
            self::assertSame(['n' => 2, 'user' => null, 'id' => $ids[$i]], json_decode($answer, true));
        }
        self::assertLessThan(2.0, $elapsed, 'eight requests of 0.3 s on one thread, side by side');
    }

    /**
     * The requests of one session take turns, as under PHP: none of them
     * loses what another wrote. They wait in their fibers: the thread
     * answers another visitor meanwhile.
     */
    public function testTheRequestsOfOneSessionTakeTurns(): void
    {
        $this->start(['threads' => 1], ['TEST_SESSIONS' => 'bundle']);
        $id = json_decode($this->get('/count')[1], true)['id'];

        $paths = array_fill(0, 4, '/count?wait=300000');
        $paths[] = '/hello/meanwhile';
        [$answers, $elapsed, $times] = $this->together($paths, cookies: [$id, $id, $id, $id, '']);
        self::assertSame("Hello meanwhile from Symfony\n", array_pop($answers));
        self::assertLessThan(0.3, array_pop($times), 'another visitor was answered while the session was held');
        $counts = array_map(static fn (string $answer): int => json_decode($answer, true)['n'], $answers);
        sort($counts);
        self::assertSame([2, 3, 4, 5], $counts);
        self::assertGreaterThan(1.1, $elapsed, 'four requests of 0.3 s, one after another');
    }

    /** A login gives the session a new id and removes the old one; a logout removes the session and its cookie. */
    public function testALoginAndALogout(): void
    {
        $this->start(['threads' => 1], ['TEST_SESSIONS' => 'bundle']);
        $anonymous = json_decode($this->get('/count')[1], true)['id'];

        $login = json_decode($this->get('/login/ada', $anonymous)[1], true);
        self::assertSame($anonymous, $login['before']);
        self::assertNotSame($anonymous, $login['id']);
        self::assertSame(['n' => 2, 'user' => 'ada', 'id' => $login['id']], json_decode($this->get('/count', $login['id'])[1], true));
        $stale = json_decode($this->get('/count', $anonymous)[1], true);
        self::assertSame([1, null], [$stale['n'], $stale['user']], 'the id from before the login is no session any more');
        self::assertNotSame($anonymous, $stale['id'], 'and is not adopted');

        [, , $headers] = $this->get('/logout', $login['id']);
        self::assertStringContainsString('PHPSESSID=deleted', $headers);
        $after = json_decode($this->get('/count', $login['id'])[1], true);
        self::assertSame([1, null], [$after['n'], $after['user']]);
    }

    /**
     * cookie_secure "auto": the cookie of a session is Secure when its
     * request came over HTTPS, each response from its own request.
     */
    public function testTheSessionCookieIsSecureOverHttps(): void
    {
        $this->start(['threads' => 1], ['TEST_SESSIONS' => 'bundle']);
        $cookie = function (array $headers): string {
            $h = curl_init($this->base . '/count');
            curl_setopt_array($h, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => $headers]);
            preg_match('/^Set-Cookie: (PHPSESSID=.*)$/mi', (string) curl_exec($h), $m);
            return strtolower(trim($m[1] ?? ''));
        };
        self::assertStringContainsString('; secure', $cookie(['X-Forwarded-Proto: https']));
        self::assertStringNotContainsString('secure', $cookie([]), 'a request over HTTP after one over HTTPS');
        self::assertStringContainsString('; httponly; samesite=lax', $cookie(['X-Forwarded-Proto: https']));
    }

    /**
     * A request that is stopped at its timeout while it has the session
     * gives the session back: the visitor's next request does not wait.
     */
    public function testAStoppedRequestGivesItsSessionBack(): void
    {
        $this->start(['threads' => 1, 'timeout' => 1], ['TEST_SESSIONS' => 'bundle']);
        $id = json_decode($this->get('/count')[1], true)['id'];
        self::assertSame(504, $this->get('/count?wait=5000000', $id)[0]);
        $start = microtime(true);
        $count = json_decode($this->get('/count', $id)[1], true);
        self::assertLessThan(0.5, microtime(true) - $start, 'the session was still locked');
        self::assertSame(['n' => 2, 'user' => null, 'id' => $id], $count);
    }

    /** An id that a client made up is never a session's id. */
    public function testAMadeUpSessionIdIsNotAdopted(): void
    {
        $this->start(['threads' => 1], ['TEST_SESSIONS' => 'bundle']);
        foreach ([str_repeat('a', 32), '../../../../etc/passwd', str_repeat('b', 300)] as $made) {
            $count = json_decode($this->get('/count', $made)[1], true);
            self::assertSame(1, $count['n']);
            self::assertNotSame($made, $count['id']);
        }
    }

    /**
     * An app whose sessions are PHP's own, one for a thread, is served in
     * isolated mode unless it asks for another, and the log says so once.
     */
    public function testAnAppWithPhpSessionsIsServedInIsolatedMode(): void
    {
        $this->start(['threads' => 2], ['TEST_SESSIONS' => '1']);
        $log = $this->server->getErrorOutput();
        self::assertSame(1, substr_count($log, 'serving in isolated mode'), $log);
        self::assertStringContainsString('CairoSymfonyBundle', $log);
        $id = '';
        foreach ([1, 2, 3] as $n) {
            $count = json_decode($this->get('/count', $id)[1], true);
            self::assertSame($n, $count['n']);
            $id = $count['id'];
        }
    }

    public function testFiberModeRefusesAnAppWithPhpSessions(): void
    {
        $server = $this->process(['concurrency' => 'fibers', 'threads' => 1], ['TEST_SESSIONS' => '1']);
        $server->run();
        self::assertNotSame(0, $server->getExitCode());
        self::assertStringContainsString('cannot serve this app: it has sessions', $server->getErrorOutput());
    }

    /**
     * The app's cairo.yml (Cairo 0.18 and newer): the kernel is served on
     * the file's HTTP server, and what the file sets wins over the
     * runtime's options, which the App would otherwise refuse as set twice.
     */
    #[Group('cairo-yml')]
    public function testTheServerOfTheAppsCairoYmlServesTheKernel(): void
    {
        $port = self::freePort();
        file_put_contents(self::FIXTURE . '/cairo.yml', <<<YAML
            threads: 1
            app:
              mode: isolated
            limits:
              max_requests: 50
            http:
              - listen: "127.0.0.1:{$port}"
                public_dir: public
            YAML);
        $this->start(['threads' => 2, 'max_requests' => 10, 'concurrency' => 'fibers'], base: "http://127.0.0.1:{$port}");
        self::assertSame([200, "Hello cairo from Symfony\n"], array_slice($this->get('/hello/cairo'), 0, 2));
        self::assertSame(200, $this->get('/robots.txt')[0]);
    }

    /** A folder is served as under PHP-FPM: its front controller answers one request, with Symfony's own runner. */
    public function testAServedFolderRunsTheFrontControllerForEachRequest(): void
    {
        $cairo = $this->process([]);
        $this->server = new Process([(string) getenv('CAIRO_BINARY'), 'serve', '--listen', substr($this->base, 7), 'public'], self::FIXTURE, $cairo->getEnv(), null, 60);
        $this->awaitServer();

        [$status, $body] = $this->get('/hello/folder?x=1');

        self::assertSame([200, "Hello folder from Symfony\n"], [$status, $body]);
        self::assertSame(404, $this->get('/nothing-here')[0]);
    }

    protected function tearDown(): void
    {
        $this->server?->stop(10, \SIGINT);
        $this->server = null;
        @unlink(self::FIXTURE . '/cairo.yml');
    }

    /**
     * @param array<string, mixed> $options the runtime's, without listen
     * @param array<string, string> $env
     * @param ?string $base where the server answers, when it is not where the options say
     */
    private function start(array $options, array $env = [], ?string $base = null): void
    {
        $this->server = $this->process($options, $env);
        $this->base = $base ?? $this->base;
        $this->awaitServer();
    }

    private function awaitServer(): void
    {
        $this->server->start();
        $deadline = microtime(true) + 30;
        while (@file_get_contents($this->base . '/hello/up') !== "Hello up from Symfony\n") {
            if (microtime(true) > $deadline || !$this->server->isRunning()) {
                self::fail("the server did not start:\n" . $this->server->getOutput() . $this->server->getErrorOutput());
            }
            usleep(100_000);
        }
    }

    /**
     * @param array<string, mixed> $options
     * @param array<string, string> $env
     */
    private function process(array $options, array $env = []): Process
    {
        $binary = getenv('CAIRO_BINARY');
        if (!$binary) {
            self::markTestSkipped('set CAIRO_BINARY to a cairo binary');
        }
        if (!is_file(self::FIXTURE . '/vendor/autoload_runtime.php')) {
            self::markTestSkipped('run tests/fixture/setup.sh first');
        }
        $port = self::freePort();
        $this->base = "http://127.0.0.1:{$port}";
        $options = ['listen' => "127.0.0.1:{$port}"] + $options;
        $env['APP_RUNTIME_OPTIONS'] = json_encode($options, JSON_THROW_ON_ERROR);
        $env += ['APP_ENV' => 'prod', 'APP_DEBUG' => '0'];
        return new Process([$binary, getenv('CAIRO_COMMAND') ?: 'serve', '--offload-threads', '1', 'public/index.php'], self::FIXTURE, $env, null, 60);
    }

    /**
     * @param string $session the id to send as the session's cookie, if any
     * @return array{0: int, 1: string, 2: string} status, body and head
     */
    private function get(string $path, string $session = ''): array
    {
        $h = curl_init($this->base . $path);
        curl_setopt_array($h, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true]);
        if ($session !== '') {
            curl_setopt($h, CURLOPT_COOKIE, 'PHPSESSID=' . $session);
        }
        $answer = (string) curl_exec($h);
        $head = (int) curl_getinfo($h, CURLINFO_HEADER_SIZE);
        return [(int) curl_getinfo($h, CURLINFO_RESPONSE_CODE), substr($answer, $head), substr($answer, 0, $head)];
    }

    /**
     * Sends the requests at the same time.
     *
     * @param list<string> $paths
     * @param list<string> $cookies the session id of each request, '' for none
     * @return array{0: list<string>, 1: float, 2: list<float>} the bodies, the seconds all of them took, and each one's
     */
    private function together(array $paths, array $cookies = []): array
    {
        $multi = curl_multi_init();
        $handles = [];
        foreach ($paths as $i => $path) {
            $handles[$i] = curl_init($this->base . $path);
            curl_setopt($handles[$i], CURLOPT_RETURNTRANSFER, true);
            if (($cookies[$i] ?? '') !== '') {
                curl_setopt($handles[$i], CURLOPT_COOKIE, 'PHPSESSID=' . $cookies[$i]);
            }
            curl_multi_add_handle($multi, $handles[$i]);
        }
        $start = microtime(true);
        do {
            curl_multi_exec($multi, $running);
            curl_multi_select($multi);
        } while ($running > 0);
        $elapsed = microtime(true) - $start;
        $bodies = $times = [];
        foreach ($handles as $h) {
            $bodies[] = (string) curl_multi_getcontent($h);
            $times[] = (float) curl_getinfo($h, CURLINFO_TOTAL_TIME);
        }
        return [$bodies, $elapsed, $times];
    }

    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $name = stream_socket_get_name($socket, false);
        fclose($socket);
        return (int) substr((string) strrchr((string) $name, ':'), 1);
    }
}
