<?php

namespace App\EventSubscriber;

use App\Entity\Customer;
use App\Repository\CustomerDeviceRepository;
use App\Service\CustomerDeviceService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Security\Http\Event\LogoutEvent;

/**
 * Al cerrar sesión un `Customer`, además de la sesión PHP hay que invalidar su
 * "dispositivo recordado": si no se borra, `CustomerDeviceAuthenticator` lo volvería a
 * autenticar solo en la siguiente visita con la misma cookie. Revoca el registro en BD
 * (no solo la cookie del navegador) para que "cerrar sesión" sea real incluso si alguien
 * conserva la cookie.
 */
class CustomerLogoutSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly CustomerDeviceRepository $deviceRepository,
        private readonly CustomerDeviceService $deviceService,
        private readonly EntityManagerInterface $em,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [LogoutEvent::class => 'onLogout'];
    }

    public function onLogout(LogoutEvent $event): void
    {
        if (!$event->getToken()?->getUser() instanceof Customer) {
            return;
        }

        $request = $event->getRequest();
        $cookieValue = (string) $request->cookies->get(CustomerDeviceService::COOKIE_NAME, '');
        $selector = explode(':', $cookieValue, 2)[0] ?? '';

        if ($selector !== '') {
            $device = $this->deviceRepository->findOneBySelector($selector);
            if ($device !== null) {
                $this->em->remove($device);
                $this->em->flush();
            }
        }

        $event->getResponse()?->headers->setCookie($this->deviceService->expiredCookie());
    }
}
