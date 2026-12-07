<?php

namespace App\EventSubscriber;

use App\Entity\Business;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Corta el acceso de un negocio cuya cuenta queda suspendida o vencida a mitad de una
 * sesión ya activa. `BusinessUserChecker` (`user_checker` del firewall `main`) solo corre
 * en el momento de autenticar (login o re-login por `remember_me`); el `ContextListener`
 * que restaura el usuario desde la sesión PHP en cada request normal NO invoca ningún
 * `UserChecker`, así que sin este subscriber una suspensión decidida por el admin no
 * tendría efecto hasta que la sesión expirara por su cuenta.
 *
 * Prioridad explícita 0 (no 16, el valor usado por `PublicUrlSubscriber`): necesitamos
 * que `_route` ya esté resuelto, y `RouterListener` corre en prioridad 32; también
 * necesitamos ir después de `FirewallListener` (prioridad 8), que es quien resuelve el
 * usuario autenticado del token. 0 queda por debajo de ambos.
 */
class BusinessAccessSubscriber implements EventSubscriberInterface
{
    private const EXEMPT_ROUTES = [
        'app_business_suspended',
        'app_logout',
        'app_login',
        'app_home',
    ];

    public function __construct(
        private readonly Security $security,
        private readonly UrlGeneratorInterface $urlGenerator,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST => ['onKernelRequest', 0],
        ];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $business = $this->security->getUser();
        if (!$business instanceof Business || !$business->isAccessBlocked()) {
            return;
        }

        $route = $event->getRequest()->attributes->get('_route');
        if (in_array($route, self::EXEMPT_ROUTES, true)) {
            return;
        }

        $this->security->logout(false);
        $event->setResponse(new RedirectResponse($this->urlGenerator->generate('app_business_suspended')));
    }
}
