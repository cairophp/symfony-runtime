<?php

declare(strict_types=1);

namespace Cairo\Symfony\Session;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * framework.session.cookie_secure "auto": the session's cookie is Secure
 * when its request came over HTTPS. Symfony has its native storage write
 * that into PHP's session.cookie_secure, which its listener then reads; the
 * setting is a thread's, so for requests side by side the answer is given
 * here instead, for each response from its own request, right after
 * Symfony's listener has written the cookie.
 */
final class SecureCookieListener implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        // Symfony's session listener runs at -1000.
        return [KernelEvents::RESPONSE => ['onKernelResponse', -1001]];
    }

    public function onKernelResponse(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || !StorageFactory::isSideBySide() || !$request->isSecure() || !$request->hasSession(true)) {
            return;
        }
        $name = $request->getSession()->getName();
        $headers = $event->getResponse()->headers;
        foreach ($headers->getCookies() as $cookie) {
            if ($cookie->getName() === $name && !$cookie->isSecure()) {
                $headers->setCookie($cookie->withSecure(true));
            }
        }
    }
}
