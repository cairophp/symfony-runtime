<?php

declare(strict_types=1);

namespace Cairo\Symfony\Session;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Storage\MetadataBag;
use Symfony\Component\HttpFoundation\Session\Storage\SessionStorageFactoryInterface;
use Symfony\Component\HttpFoundation\Session\Storage\SessionStorageInterface;

/**
 * Stands in front of Symfony's native session storage factory
 * (CairoSymfonyBundle puts it there). On a thread that serves its requests
 * side by side it makes a session that is the request's own; anywhere else
 * (isolated mode, the console, PHP-FPM) the storage is Symfony's native one.
 */
final class StorageFactory implements SessionStorageFactoryInterface
{
    /** Whether this thread runs requests side by side: the runner says so before the first request. */
    private static bool $fibers = false;

    /**
     * @param \Closure(): SessionStorageFactoryInterface $native Symfony's factory, made when it is first needed: making it sets PHP's session up
     * @param array<string, mixed> $options framework.session's options
     */
    public function __construct(
        private readonly \Closure $native,
        private readonly \SessionHandlerInterface $handler,
        private readonly array $options = [],
        private readonly ?MetadataBag $metadata = null,
    ) {
    }

    /** From here on this thread's sessions are their requests' own. */
    public static function sideBySide(): void
    {
        self::$fibers = true;
    }

    /** Whether this thread's sessions are their requests' own. */
    public static function isSideBySide(): bool
    {
        return self::$fibers;
    }

    public function createStorage(?Request $request): SessionStorageInterface
    {
        if (!self::$fibers) {
            return ($this->native)()->createStorage($request);
        }
        // A bag of its own: the metadata is the session's, and the factory is every request's.
        return new Storage($this->handler, $this->options, $this->metadata === null ? null : clone $this->metadata);
    }
}
