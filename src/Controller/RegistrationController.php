<?php

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Antiguo punto de alta pública de negocios (`/register`).
 *
 * Cerrado: desde la fase de panel admin, solo el administrador da de alta negocios
 * nuevos (`App\Controller\Admin\AdminBusinessController::new`), con enlace de
 * activación de un solo uso en vez de contraseña elegida libremente en el registro.
 * Se conserva la ruta (en vez de borrarla) para no dejar un 404 a quien tuviera el
 * enlace guardado, y por si se decide reabrir el registro público en el futuro.
 */
class RegistrationController extends AbstractController
{
    #[Route('/register', name: 'app_register')]
    public function register(): Response
    {
        $this->addFlash('error', 'El registro de negocios ahora lo gestiona el administrador. Contáctanos para darte de alta.');

        return $this->redirectToRoute('app_login');
    }
}
