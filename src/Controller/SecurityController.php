<?php

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;

/**
 * Controlador de autenticación dedicado (`/login` y `/logout`).
 *
 * Renderiza el formulario de inicio de sesión de NEGOCIOS (usuario + contraseña; ver
 * `BusinessAuthenticator`) y define el punto de cierre de sesión interceptado
 * automáticamente por Symfony Security. Los clientes usan `/acceso`
 * (`CustomerAuthController`), sin contraseña.
 */
class SecurityController extends AbstractController
{
    /**
     * Muestra el formulario de inicio de sesión de negocios y gestiona errores previos.
     * Todos los envíos POST son interceptados por `BusinessAuthenticator`.
     */
    #[Route(path: '/login', name: 'app_login')]
    public function login(AuthenticationUtils $authenticationUtils): Response
    {
        $error = $authenticationUtils->getLastAuthenticationError();
        $lastUsername = $authenticationUtils->getLastUsername();

        $response = $this->render('security/login.html.twig', [
            'last_username' => $lastUsername,
            'error' => $error,
        ]);
        $response->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');

        return $response;
    }

    /**
     * Ruta de cierre de sesión para cuentas de negocio (interceptada por el firewall `main`).
     */
    #[Route(path: '/logout', name: 'app_logout')]
    public function logout(): void
    {
        throw new \LogicException('This method can be blank - it will be intercepted by the logout key on your firewall.');
    }

    /**
     * Página pública a la que `BusinessAccessSubscriber` y `BusinessUserChecker` redirigen
     * cuando un negocio está suspendido o su suscripción venció.
     */
    #[Route(path: '/negocio/suspendido', name: 'app_business_suspended')]
    public function businessSuspended(): Response
    {
        return $this->render('business/suspended.html.twig');
    }
}
