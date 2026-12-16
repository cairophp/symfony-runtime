<?php

declare(strict_types=1);

namespace Cairo\Symfony;

use Cairo\Http\Server;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * The app's config/cairo.php: routes declared on Cairo's HTTP server beside
 * the kernel's. The file returns a function of the server, as Symfony's own
 * PHP configuration files return a function of their configurator:
 *
 *     return static function (Server $http): void {
 *         $http->get('/api/posts', new GoRoute('posts.feed'));
 *     };
 *
 * Cairo answers those routes before the kernel's fallback. A route that Go
 * or Rust answers runs no PHP; a PHP handler there is Cairo's own (Request,
 * Context) and runs outside the kernel. Neither reaches the firewall, the
 * listeners or the sessions, and a Symfony route with the same method and
 * path is never reached: that is logged as the thread starts.
 */
final class CairoRoutes
{
    public static function load(Server $http, string $projectDir, HttpKernelInterface $kernel): void
    {
        $file = $projectDir . '/config/cairo.php';
        if (!is_file($file)) {
            return;
        }
        $declare = (static fn (): mixed => require $file)();
        if (!is_callable($declare)) {
            throw new \LogicException("Cairo\\Symfony\\Runtime: {$file} returns no function: it returns static function (Cairo\\Http\\Server \$http): void");
        }
        $before = count($http->spec()['routes']);
        $declare($http);
        $symfonyRoutes = null;
        foreach (array_slice($http->spec()['routes'], $before) as $route) {
            $symfonyRoutes ??= self::symfonyRoutes($kernel);
            $shape = self::shape($route['path']);
            if (isset($symfonyRoutes[$route['method'] . ' ' . $shape]) || isset($symfonyRoutes['ANY ' . $shape])) {
                error_log("Cairo\\Symfony\\Runtime: {$route['method']} {$route['path']} is answered by config/cairo.php" . self::by($route)
                    . ': the Symfony route of the same path, with its firewall and listeners, is never reached');
            }
        }
    }

    /** @param array<string, mixed> $route */
    private static function by(array $route): string
    {
        return match (true) {
            isset($route['go']) => " in Go ({$route['go']})",
            isset($route['rust']) => " in Rust ({$route['rust']})",
            default => ' in PHP',
        };
    }

    /**
     * The kernel's routes by method (ANY for a route of every method) and
     * the shape of their path.
     *
     * @return array<string, true>
     */
    private static function symfonyRoutes(HttpKernelInterface $kernel): array
    {
        if (!$kernel instanceof KernelInterface) {
            return [];
        }
        $kernel->boot();
        $container = $kernel->getContainer();
        if (!$container->has('router')) {
            return [];
        }
        $shapes = [];
        foreach ($container->get('router')->getRouteCollection() as $route) {
            foreach ($route->getMethods() ?: ['ANY'] as $method) {
                $shapes[$method . ' ' . self::shape($route->getPath())] = true;
            }
        }
        return $shapes;
    }

    /** A path with its parameters unnamed, as Symfony and Go both match it: /posts/{} for /posts/{slug}. */
    private static function shape(string $path): string
    {
        return '/' . trim((string) preg_replace('/\{[^}]*\}/', '{}', $path), '/');
    }
}
