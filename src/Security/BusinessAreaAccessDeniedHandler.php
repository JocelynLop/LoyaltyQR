<?php

namespace App\Security;

use App\Entity\Business;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Http\Authorization\AccessDeniedHandlerInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * `access_denied_handler` del firewall `main` (negocio + cliente).
 *
 * Si quien recibe el "acceso denegado" NO es un negocio (en la práctica, un `Customer`
 * autenticado con su cookie de dispositivo que abrió `/dashboard` o `/program/...`), se le
 * manda al login con un aviso en vez de mostrarle la página de error 403: para él esa
 * sección simplemente requiere entrar con la cuenta del negocio.
 *
 * Un negocio autenticado que intenta abrir algo que no es suyo (p. ej. editar el programa
 * de otro negocio) sigue recibiendo el 403 normal: se devuelve `null` y Symfony continúa
 * con su manejo por defecto.
 */
final class BusinessAreaAccessDeniedHandler implements AccessDeniedHandlerInterface
{
    public function __construct(
        private readonly Security $security,
        private readonly UrlGeneratorInterface $urlGenerator,
    ) {
    }

    public function handle(Request $request, AccessDeniedException $accessDeniedException): ?Response
    {
        if ($this->security->getUser() instanceof Business) {
            return null;
        }

        if ($request->hasSession()) {
            $session = $request->getSession();
            if (method_exists($session, 'getFlashBag')) {
                $session->getFlashBag()->add('info', 'Esa sección es del panel de negocio. Inicia sesión con la cuenta del negocio para continuar.');
            }
        }

        return new RedirectResponse($this->urlGenerator->generate('app_login'));
    }
}
