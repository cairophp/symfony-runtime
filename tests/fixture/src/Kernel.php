<?php

declare(strict_types=1);

namespace App;

use Cairo\Symfony\CairoSymfonyBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

final class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    /** Request state in a service, as most apps have it (the user, the tenant). */
    private ?string $visitor = null;

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        if (($_SERVER['TEST_SESSIONS'] ?? '') === 'bundle') {
            yield new CairoSymfonyBundle();
        }
    }

    public function getCacheDir(): string
    {
        return self::dir() . '/' . $this->environment . ($_SERVER['TEST_SESSIONS'] ?? '') . '/cache';
    }

    public function getLogDir(): string
    {
        return self::dir() . '/' . $this->environment . '/log';
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $framework = ['secret' => 'not-a-secret-of-the-test', 'http_method_override' => false];
        // An app with sessions: PHP's own ("1"), or with the runtime's bundle ("bundle") their requests' own.
        if (($_SERVER['TEST_SESSIONS'] ?? '') !== '') {
            $framework['session'] = [
                'storage_factory_id' => 'session.storage.factory.native',
                'handler_id' => 'session.handler.native_file',
                'save_path' => self::dir() . '/sessions',
                'gc_probability' => 0,
                'cookie_secure' => 'auto',
            ];
            // The tests say which requests came over HTTPS, as a proxy would.
            $framework['trusted_proxies'] = '127.0.0.1';
            $framework['trusted_headers'] = ['x-forwarded-proto'];
        }
        $container->extension('framework', $framework);
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->add('hello', '/hello/{name}')->controller('kernel::hello');
        // config/cairo.php has this path too: Cairo answers it, and this route is never reached.
        $routes->add('beside', '/beside/{name}')->controller('kernel::hello');
        $routes->add('visit', '/visit/{name}')->controller('kernel::visit');
        $routes->add('form', '/form')->controller('kernel::form')->methods(['POST']);
        $routes->add('count', '/count')->controller('kernel::count');
        $routes->add('login', '/login/{user}')->controller('kernel::login');
        $routes->add('logout', '/logout')->controller('kernel::logout');
        $routes->add('slow', '/slow/{name}')->controller('kernel::slow');
        $routes->add('stream', '/stream/{name}')->controller('kernel::stream');
        $routes->add('locale', '/locale/{locale}')->controller('kernel::locale');
    }

    /** Where the tests' files are: caches, sessions, the marks of slow(). */
    public static function dir(): string
    {
        return sys_get_temp_dir() . '/cairo-symfony-runtime-test';
    }

    public function hello(string $name): Response
    {
        return new Response("Hello {$name} from Symfony\n");
    }

    /**
     * Keeps the visitor in the kernel while the request waits: with one
     * kernel for every request of a thread, another request would overwrite
     * it. sleep() suspends only this request's fiber under Cairo.
     */
    public function visit(string $name, Request $request): JsonResponse
    {
        $this->visitor = $name;
        usleep((int) $request->query->get('wait', '0'));
        return new JsonResponse(['visitor' => $this->visitor, 'kernel' => spl_object_id($this)]);
    }

    /** Counts the visits of a session, and holds the session while it waits. */
    public function count(Request $request): JsonResponse
    {
        $session = $request->getSession();
        $n = $session->get('n', 0) + 1;
        usleep((int) $request->query->get('wait', '0'));
        $session->set('n', $n);
        return new JsonResponse(['n' => $n, 'user' => $session->get('user'), 'id' => $session->getId()]);
    }

    /** What Symfony's security does at a login: a new id, and the old session destroyed. */
    public function login(string $user, Request $request): JsonResponse
    {
        $session = $request->getSession();
        $before = $session->getId();
        $session->migrate(true);
        $session->set('user', $user);
        return new JsonResponse(['before' => $before, 'id' => $session->getId()]);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->getSession()->invalidate();
        return new JsonResponse(['id' => $request->getSession()->getId()]);
    }

    /**
     * What a site in several languages does: the request's locale becomes
     * PHP's default one (Request::setLocale()), and after a wait a formatter
     * that names no locale reads it. "own" is the same number by the locale
     * named, to compare with: the form itself is the ICU library's.
     */
    public function locale(string $locale, Request $request): JsonResponse
    {
        $request->setLocale($locale);
        usleep((int) $request->query->get('wait', '0'));
        return new JsonResponse([
            'default' => \Locale::getDefault(),
            'number' => (new \NumberFormatter('', \NumberFormatter::DECIMAL))->format(1234.5),
            'own' => (new \NumberFormatter($locale, \NumberFormatter::DECIMAL))->format(1234.5),
        ]);
    }

    /** Leaves a mark when it has run to its end, for a request whose client left meanwhile. */
    public function slow(string $name, Request $request): Response
    {
        usleep((int) $request->query->get('wait', '0'));
        file_put_contents(self::dir() . '/' . basename($name) . '.done', 'done');
        return new Response("done\n");
    }

    /**
     * Ten pieces, one each 0.1 s, and a mark once the last one is out. The
     * count of the pieces that were written is in a file, for a stream
     * whose client left.
     */
    public function stream(string $name): StreamedResponse
    {
        $file = self::dir() . '/' . basename($name);
        return new StreamedResponse(static function () use ($file): void {
            for ($i = 1; $i <= 10; $i++) {
                echo "piece {$i}\n";
                flush();
                file_put_contents($file . '.pieces', (string) $i);
                usleep(100_000);
            }
            file_put_contents($file . '.done', 'done');
        });
    }

    public function form(Request $request): JsonResponse
    {
        return new JsonResponse(['name' => $request->request->get('name'), 'agent' => $request->headers->get('User-Agent')]);
    }
}
