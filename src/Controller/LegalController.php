<?php

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Documentos legales públicos (F8): Términos de Servicio y Aviso de Privacidad.
 *
 * Contenido genérico de referencia para un sistema SaaS multi-negocio operado por
 * jgorapx-sys (José Gilberto Villegas López), con domicilio en Veracruz, México.
 * NO sustituye una revisión por un abogado: antes de considerarlos definitivos, el
 * responsable debe completar el correo de contacto marcado como placeholder en ambos
 * textos y confirmar que el contenido refleja su operación real (ver nota en el reporte
 * final de esta sesión).
 */
class LegalController extends AbstractController
{
    #[Route('/terminos', name: 'app_legal_terms', methods: ['GET'])]
    public function terms(): Response
    {
        return $this->render('legal/terms.html.twig');
    }

    #[Route('/privacidad', name: 'app_legal_privacy', methods: ['GET'])]
    public function privacy(): Response
    {
        return $this->render('legal/privacy.html.twig');
    }
}
