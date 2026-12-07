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
 * Presenta el formulario unificado de login (un solo campo identificador + contraseña,
 * sin distinguir Empresa/Cliente de antemano; ver `BusinessAuthenticator`):
 * - Si ya hay una sesión activa de `Business`, redirige directamente al dashboard.
 * - Al visitar `/` siempre limpia las sesiones de cliente y desactiva el caché HTTP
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

        CustomerPortalController::clearCustomerSessions($request->getSession());

        $response = $this->render('home/index.html.twig', [
            'last_username' => $lastUsername,
            'error' => $error,
        ]);
        // Evita caché del navegador en pantallas de autenticación.
        $response->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');

        return $response;
    }
}
