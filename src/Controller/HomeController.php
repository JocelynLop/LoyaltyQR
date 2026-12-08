<?php

namespace App\Controller;

use App\Entity\Business;
use App\Entity\Customer;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Punto de entrada `/`: nunca muestra contenido propio, solo redirige.
 *
 * - Negocio ya autenticado (sesión o `_remember_me`): redirige directo al panel.
 * - Cliente ya autenticado (su cookie de "dispositivo recordado" lo autenticó solo, sin
 *   ver ningún formulario): redirige directo a `/mi-tarjeta`.
 * - Nadie autenticado: redirige al login de negocios (`/login` —
 *   `SecurityController::login`), que a su vez enlaza a `/acceso` para clientes.
 */
class HomeController extends AbstractController
{
    #[Route('/', name: 'app_home', methods: ['GET'])]
    public function index(): RedirectResponse
    {
        if ($this->getUser() instanceof Business) {
            return $this->redirectToRoute('app_business_dashboard');
        }

        if ($this->getUser() instanceof Customer) {
            return $this->redirectToRoute('app_customer_lookup');
        }

        return $this->redirectToRoute('app_login');
    }
}
