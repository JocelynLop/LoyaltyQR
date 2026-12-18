<?php

namespace App\Controller\Business;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Ruta legada de vinculación en mostrador (`/dashboard/vincular-cliente`).
 *
 * Ya no se utiliza desde que los clientes acceden directamente con su nombre y correo o
 * teléfono (`/acceso`); se conserva únicamente como redirección hacia la sección Clientes
 * para no romper marcadores antiguos.
 */
#[IsGranted('ROLE_BUSINESS')]
class CustomerLinkController extends AbstractController
{
    #[Route('/dashboard/vincular-cliente', name: 'app_business_customer_link', methods: ['GET', 'POST'])]
    public function generate(): Response
    {
        return $this->redirectToRoute('app_business_clients');
    }
}
