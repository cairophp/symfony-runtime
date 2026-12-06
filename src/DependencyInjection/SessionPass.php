<?php

declare(strict_types=1);

namespace Cairo\Symfony\DependencyInjection;

use Cairo\Symfony\Session\FileHandler;
use Cairo\Symfony\Session\SecureCookieListener;
use Cairo\Symfony\Session\StorageFactory;
use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\MarshallingSessionHandler;
use Symfony\Component\HttpFoundation\Session\Storage\MetadataBag;

/**
 * Puts Cairo's storage factory in front of Symfony's native one, and says
 * in a parameter which storage the app's sessions have, for the runner to
 * read: "cairo" (this one), "php" (PHP's own session, which a thread has
 * once) or "app" (a factory of the app's own, which the app answers for).
 */
final class SessionPass implements CompilerPassInterface
{
    public const STORAGE = 'cairo.session.storage';

    private const NATIVE = 'session.storage.factory.native';

    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasAlias('session.storage.factory') || !$container->hasAlias('session.handler')) {
            return;
        }
        $factory = (string) $container->getAlias('session.storage.factory');
        if ($factory !== self::NATIVE) {
            $container->setParameter(self::STORAGE, $factory === 'session.storage.factory.php_bridge' ? 'php' : 'app');
            return;
        }
        $container->setParameter(self::STORAGE, 'cairo');
        $container->register('cairo.session.storage_factory', StorageFactory::class)
            ->setDecoratedService(self::NATIVE)
            ->setArguments([
                new ServiceClosureArgument(new Reference('cairo.session.storage_factory.inner')),
                $this->handler($container),
                '%session.storage.options%',
                new Definition(MetadataBag::class, [
                    '%session.metadata.storage_key%',
                    '%session.metadata.update_threshold%',
                    '%session.metadata.cookie_lifetime%',
                ]),
            ]);
        $options = (array) $container->getParameter('session.storage.options');
        if (($options['cookie_secure'] ?? null) === 'auto') {
            $container->register('cairo.session.secure_cookie_listener', SecureCookieListener::class)
                ->addTag('kernel.event_subscriber');
        }
    }

    /**
     * The app's save handler. The two that are PHP's own files handler
     * (handler_id null, and session.handler.native_file) only work inside a
     * session that PHP started, so files of the same kind stand in for
     * them, behind the app's marshaller as every handler is.
     */
    private function handler(ContainerBuilder $container): Reference|Definition
    {
        $handler = (string) $container->getAlias('session.handler');
        if ($handler !== 'session.handler.native' && $handler !== 'session.handler.native_file') {
            return new Reference('session.handler');
        }
        $dir = $handler === 'session.handler.native_file' ? '%session.save_path%' : null;
        return new Definition(MarshallingSessionHandler::class, [
            new Definition(FileHandler::class, [$dir]),
            new Reference('session.marshaller'),
        ]);
    }
}
