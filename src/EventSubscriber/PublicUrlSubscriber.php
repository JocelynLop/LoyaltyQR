<?php

namespace App\EventSubscriber;

use App\Service\PublicUrlService;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Suscriptor de eventos del Kernel que detecta automáticamente el dominio público.
 *
 * Cada vez que la aplicación recibe una petición principal por un host público
 * (por ejemplo, un túnel de Cloudflare/ngrok o un dominio de producción), guarda
 * ese origen mediante `PublicUrlService`. Así, los códigos QR generados después
 * desde `localhost` o una IP local siguen apuntando a una URL alcanzable desde celulares.
 */
class PublicUrlSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly PublicUrlService $publicUrlService,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            // Prioridad 16: se ejecuta temprano en el ciclo de petición HTTP.
            KernelEvents::REQUEST => ['onKernelRequest', 16],
        ];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $this->publicUrlService->rememberIfPublic($event->getRequest());
    }
}
