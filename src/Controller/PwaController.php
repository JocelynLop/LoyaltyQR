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
 * un icono genérico igual para todos. El manifest genérico (ruta `/manifest.webmanifest`, `genericManifest()`) y los
 * iconos `public/icons/*` se mantienen como respaldo para pantallas sin un negocio en contexto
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
        $color = $business->getBrandColor();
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

        return $this->manifestResponse($manifest);
    }

    /**
     * Manifest genérico de respaldo (pantallas sin un negocio en contexto). Antes era un
     * archivo estático `public/manifest.webmanifest`, que algunos servidores entregaban como
     * `text/plain`; como ruta siempre sale con `application/manifest+json`.
     */
    #[Route('/manifest.webmanifest', name: 'app_manifest', methods: ['GET'])]
    public function genericManifest(): JsonResponse
    {
        return $this->manifestResponse([
            'name' => 'Loyalty QR — Mi tarjeta',
            'short_name' => 'Loyalty QR',
            'description' => 'Consulta tus tarjetas digitales de sellos y tus códigos QR de recompensas.',
            'start_url' => $this->generateUrl('app_customer_lookup'),
            'scope' => '/',
            'display' => 'standalone',
            'background_color' => '#0f172a',
            'theme_color' => '#0f172a',
            'lang' => 'es-MX',
            'icons' => [
                ['src' => '/icons/icon-192.png', 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any maskable'],
                ['src' => '/icons/icon-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any maskable'],
            ],
        ]);
    }

    /** @param array<string, mixed> $manifest */
    private function manifestResponse(array $manifest): JsonResponse
    {
        $response = new JsonResponse($manifest);
        $response->headers->set('Content-Type', 'application/manifest+json');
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
}
