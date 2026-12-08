<?php

namespace App\Controller;

use App\Entity\Business;
use App\Service\PwaIconService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Manifest e iconos PWA personalizados por negocio (F8 → personalización visual).
 *
 * Cada negocio obtiene su propio manifest (color y nombre de marca) y su propio icono
 * (logotipo centrado sobre su color de marca, o sus iniciales si no subió logotipo), para
 * que "Agregar a pantalla de inicio" desde la tarjeta de UN negocio muestre su marca, no
 * un icono genérico igual para todos. El manifest/icono genérico (`public/manifest.webmanifest`,
 * `public/icons/*`) se mantiene como respaldo para pantallas sin un negocio en contexto
 * (`/acceso`, `/mi-tarjeta` global con varios negocios).
 *
 * Público (sin `IsGranted`): el navegador los pide sin sesión al evaluar la instalación.
 */
class PwaController extends AbstractController
{
    #[Route('/negocio/{id}/manifest.webmanifest', name: 'app_business_manifest', methods: ['GET'])]
    public function manifest(Business $business, PwaIconService $iconService): JsonResponse
    {
        $name = $business->getBusinessName() ?? 'Loyalty QR';
        $color = $this->isValidHex($business->getPrimaryColor()) ? $business->getPrimaryColor() : '#0f172a';
        $version = $iconService->fingerprint($business);

        $manifest = [
            'name' => $name . ' — Mi tarjeta',
            'short_name' => mb_substr($name, 0, 12),
            'description' => 'Tu tarjeta digital de lealtad en ' . $name . '.',
            'start_url' => $this->generateUrl('app_business_customer_portal', ['id' => $business->getId()]),
            'scope' => '/',
            'display' => 'standalone',
            'background_color' => $color,
            'theme_color' => $color,
            'lang' => 'es-MX',
            'icons' => [
                [
                    'src' => $this->generateUrl('app_business_pwa_icon', ['id' => $business->getId(), 'size' => 192]) . '?v=' . $version,
                    'sizes' => '192x192',
                    'type' => 'image/png',
                    'purpose' => 'any maskable',
                ],
                [
                    'src' => $this->generateUrl('app_business_pwa_icon', ['id' => $business->getId(), 'size' => 512]) . '?v=' . $version,
                    'sizes' => '512x512',
                    'type' => 'image/png',
                    'purpose' => 'any maskable',
                ],
            ],
        ];

        $response = new JsonResponse($manifest);
        $response->headers->set('Cache-Control', 'public, max-age=3600');

        return $response;
    }

    #[Route('/negocio/{id}/icon-{size}.png', name: 'app_business_pwa_icon', requirements: ['size' => '192|512'], methods: ['GET'])]
    public function icon(Business $business, int $size, Request $request, PwaIconService $iconService): Response
    {
        $etag = '"' . $iconService->fingerprint($business) . '-' . $size . '"';
        if ($etag === $request->headers->get('If-None-Match')) {
            return new Response(status: Response::HTTP_NOT_MODIFIED, headers: ['ETag' => $etag]);
        }

        $png = $iconService->generatePng($business, $size);

        $response = new Response($png, Response::HTTP_OK, ['Content-Type' => 'image/png']);
        $response->headers->set('Cache-Control', 'public, max-age=86400');
        $response->headers->set('ETag', $etag);

        return $response;
    }

    private function isValidHex(?string $hex): bool
    {
        return $hex !== null && preg_match('/^#[0-9a-fA-F]{6}$/', $hex) === 1;
    }
}
