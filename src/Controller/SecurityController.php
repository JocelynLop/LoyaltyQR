<?php

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;

/**
 * Controlador de autenticación dedicado (`/login` y `/logout`).
 *
 * Renderiza la pantalla dividida de inicio de sesión (Empresa y Cliente) y define
 * el punto de cierre de sesión interceptado automáticamente por Symfony Security.
 */
class SecurityController extends AbstractController
{
    /**
     * Muestra el formulario de inicio de sesión (Empresa / Cliente) y gestiona errores previos.
     * Los envíos POST de empresa son interceptados por `BusinessAuthenticator`.
     */
    #[Route(path: '/login', name: 'app_login')]
    public function login(Request $request, AuthenticationUtils $authenticationUtils): Response
    {
        $error = $authenticationUtils->getLastAuthenticationError();
        $lastUsername = $authenticationUtils->getLastUsername();
        $session = $request->getSession();

        // Conserva el último identificador en caso de fallo previo y limpia sesiones de cliente.
        $lastCustomerIdentifier = (string) $session->get('lq_customer_last_identifier', '');
        CustomerPortalController::clearCustomerSessions($session);

        // Selecciona la pestaña inicial respetando errores de empresa o el parámetro `?tab=`.
        $requestedTab = $request->query->getString('tab', '');
        if ($error !== null) {
            $activeSegment = 'empresa';
        } elseif ($requestedTab === 'cliente' || $requestedTab === 'empresa') {
            $activeSegment = $requestedTab;
        } else {
            $activeSegment = 'empresa';
        }

        $response = $this->render('security/login.html.twig', [
            'last_username' => $lastUsername,
            'error' => $error,
            'activeSegment' => $activeSegment,
            'lastCustomerIdentifier' => $lastCustomerIdentifier,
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
}
