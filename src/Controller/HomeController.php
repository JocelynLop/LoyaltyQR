<?php

namespace App\Controller;

use App\Entity\Business;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;

/**
 * Controlador de la pantalla principal de acceso (`/`).
 *
 * Presenta un selector segmentado (Empresa vs Cliente) para iniciar sesión:
 * - Si ya hay una sesión activa de `Business`, redirige directamente al dashboard.
 * - Al visitar `/` siempre limpia las sesiones de cliente (conservando únicamente el
 *   último identificador en caso de rebote por error de login) y desactiva el caché HTTP
 *   para evitar volver a ver sesiones previas al pulsar "Atrás" en el navegador.
 */
class HomeController extends AbstractController
{
    #[Route('/', name: 'app_home', methods: ['GET'])]
    public function index(
        Request $request,
        AuthenticationUtils $authenticationUtils,
    ): Response {
        // Si el usuario ya inició sesión como negocio, entra directo al panel.
        if ($this->getUser() instanceof Business) {
            return $this->redirectToRoute('app_business_dashboard');
        }

        $error = $authenticationUtils->getLastAuthenticationError();
        $lastUsername = $authenticationUtils->getLastUsername();
        $session = $request->getSession();

        // Conserva el último identificador solo si viene de un intento fallido y limpia sesiones de cliente.
        $lastCustomerIdentifier = (string) $session->get('lq_customer_last_identifier', '');
        CustomerPortalController::clearCustomerSessions($session);

        // Determina la pestaña activa: prioriza errores de empresa o el parámetro ?tab=cliente|empresa.
        $requestedTab = $request->query->getString('tab', '');
        if ($error !== null) {
            $activeSegment = 'empresa';
        } elseif ($requestedTab === 'cliente' || $requestedTab === 'empresa') {
            $activeSegment = $requestedTab;
        } else {
            $activeSegment = 'empresa';
        }

        $response = $this->render('home/index.html.twig', [
            'last_username' => $lastUsername,
            'error' => $error,
            'activeSegment' => $activeSegment,
            'lastCustomerIdentifier' => $lastCustomerIdentifier,
        ]);
        // Evita caché del navegador en pantallas de autenticación.
        $response->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');

        return $response;
    }
}
