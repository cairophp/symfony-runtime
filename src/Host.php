<?php

declare(strict_types=1);

namespace Cairo\Symfony;

use Cairo\App;
use Cairo\Config;
use Cairo\Http\Server;

/**
 * What the front controller's settings and its server belong to. Under
 * `cairo serve` that is an App, and every PHP thread runs the front
 * controller. Under `cairo run` (Cairo 0.21) the front controller is a
 * program: it runs once, its settings are Cairo\Config's, and the threads
 * that answer requests get copies of its handlers.
 *
 * @internal
 */
final class Host
{
    private readonly ?App $app;

    public function __construct()
    {
        // Either starts from the app's cairo.yml, when Cairo reads one (0.18): what the file sets is the file's.
        $this->app = self::isProgram() ? null : new App();
    }

    /** Whether Cairo runs this script as a program, which can start servers. */
    public static function isProgram(): bool
    {
        if (PHP_SAPI !== 'cli' || !class_exists(Config::class)) {
            return false;
        }
        try {
            Config::mode();
            return true;
        } catch (\LogicException) {
            return false;   // `cairo php`: a script that serves nothing
        }
    }

    /** Whether each PHP thread runs this front controller, and so has the kernel that it returned. */
    public function onEveryThread(): bool
    {
        return $this->app !== null;
    }

    /** Whether the app's cairo.yml sets what $setter sets (a Cairo before 0.18 reads no such file). */
    public function configured(string $setter): bool
    {
        if ($this->app === null) {
            return Config::configured($setter);
        }
        return method_exists($this->app, 'configured') && $this->app->configured($setter);
    }

    /** Sets what cairo.yml does not. */
    public function set(string $setter, mixed $value): void
    {
        if ($this->configured($setter)) {
            return;
        }
        if ($this->app === null) {
            Config::$setter($value);
        } else {
            $this->app->$setter($value);
        }
    }

    public function fibers(): bool
    {
        return $this->app === null ? Config::mode() === 'fibers' : !$this->app->isolated() && !$this->app->classic();
    }

    /** The HTTP server of cairo.yml, which says where it listens, or one on $listen. */
    public function http(string $listen): Server
    {
        $address = $this->configured('http') ? [] : [$listen];
        return $this->app === null ? new Server(...$address) : $this->app->http(...$address);
    }

    /** Serves, until the server is told to stop. */
    public function serve(Server $http): void
    {
        $this->app === null ? $http->serve() : $this->app->serve();
    }
}
