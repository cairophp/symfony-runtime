<?php

declare(strict_types=1);

namespace Cairo\Symfony;

use Cairo\Symfony\DependencyInjection\SessionPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\ExtensionInterface;
use Symfony\Component\HttpKernel\Bundle\Bundle;

/**
 * What the runtime needs inside the app's container: sessions that are
 * their requests' own, so an app with sessions is served in fiber mode.
 * An app registers it in config/bundles.php:
 *
 *     Cairo\Symfony\CairoSymfonyBundle::class => ['all' => true],
 *
 * Outside Cairo's fiber mode it changes nothing.
 */
final class CairoSymfonyBundle extends Bundle
{
    public function build(ContainerBuilder $container): void
    {
        $container->addCompilerPass(new SessionPass());
    }

    /**
     * The bundle has no configuration. Said here, so that Symfony does not
     * look for a class that is not there: under `cairo php` (bin/console,
     * Composer's scripts), Cairo up to 0.13.2 ends the script when a class
     * in the Cairo namespace is looked for and not found.
     */
    public function getContainerExtension(): ?ExtensionInterface
    {
        return null;
    }
}
