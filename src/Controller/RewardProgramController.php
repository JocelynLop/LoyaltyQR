<?php

namespace App\Controller;

use App\Entity\Business;
use App\Entity\RewardProgram;
use App\Repository\RewardProgramRepository;
use App\Service\PublicUrlService;
use App\Service\QrCodeService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Controlador para gestionar los programas de recompensa de un negocio autenticado (`/program/*`).
 *
 * Permite:
 * - Crear un nuevo programa con meta de sellos y regla diaria (`/program/new`).
 * - Alternar la regla de frecuencia diaria (ilimitados vs 1 sello/día) (`/program/{id}/toggle-stamp-rule`).
 * - Descargar el código QR público del programa en PNG de alta resolución (`/program/{id}/qr/download`).
 */
#[IsGranted('ROLE_USER')]
#[Route('/program')]
class RewardProgramController extends AbstractController
{
    /**
     * Muestra el formulario de creación de programa (GET) y guarda el nuevo `RewardProgram` (POST).
     */
    #[Route('/new', name: 'app_program_new', methods: ['GET', 'POST'])]
    public function new(Request $request, EntityManagerInterface $em): Response
    {
        if ($request->isMethod('POST')) {
            // Valida token CSRF para proteger el alta del programa.
            if (!$this->isCsrfTokenValid('program_new', (string) $request->request->get('_token'))) {
                $this->addFlash('error', 'Token de seguridad inválido.');

                return $this->redirectToRoute('app_program_new');
            }

            /** @var Business $business */
            $business = $this->getUser();

            // Construye el programa (su constructor genera automáticamente el `qrToken` único).
            $program = new RewardProgram();
            $program->setBusiness($business);
            $program->setTitle(trim((string) $request->request->get('title')));
            $program->setRewardDescription(trim((string) $request->request->get('rewardDescription')));
            $program->setRequiredStamps(max(1, (int) $request->request->get('requiredStamps', 10)));
            $program->setOneStampPerDay($request->request->getString('stampRule', 'unlimited') === 'one_per_day');
            $program->setIsActive(true);

            $em->persist($program);
            $em->flush();

            $this->addFlash('success', sprintf('Programa "%s" creado correctamente.', $program->getTitle()));

            return $this->redirectToRoute('app_business_dashboard');
        }

        return $this->render('program/new.html.twig', [
            'business' => $this->getUser(),
        ]);
    }

    /**
     * Alterna la regla `oneStampPerDay` de un programa perteneciente al negocio autenticado.
     */
    #[Route('/{id}/toggle-stamp-rule', name: 'app_program_toggle_stamp_rule', methods: ['POST'])]
    public function toggleStampRule(
        RewardProgram $program,
        Request $request,
        EntityManagerInterface $em,
    ): Response {
        // Verifica propiedad estricta: ningún negocio puede modificar programas de otro.
        if ($program->getBusiness() !== $this->getUser()) {
            throw $this->createAccessDeniedException();
        }

        if (!$this->isCsrfTokenValid('program_rule_' . $program->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'Token de seguridad inválido.');

            return $this->redirectToRoute('app_business_dashboard');
        }

        $nextValue = !$program->isOneStampPerDay();
        $program->setOneStampPerDay($nextValue);
        $em->flush();

        $this->addFlash(
            'success',
            sprintf(
                'Regla de "%s" actualizada a: %s.',
                $program->getTitle(),
                $nextValue ? 'Solo 1 sello por día' : 'Sellos ilimitados por visita',
            ),
        );

        return $this->redirectToRoute('app_business_dashboard');
    }

    /**
     * Genera y devuelve como descarga adjunta el código QR en PNG (escala 12) del programa.
     * La URL codificada apunta a `/p/{qrToken}` usando el origen público resuelto por `PublicUrlService`.
     */
    #[Route('/{id}/qr/download', name: 'app_program_qr_download', methods: ['GET'])]
    public function downloadQr(
        int $id,
        Request $request,
        RewardProgramRepository $programRepository,
        QrCodeService $qrCodeService,
        PublicUrlService $publicUrlService,
    ): Response {
        $program = $programRepository->find($id);
        if (!$program || $program->getBusiness() !== $this->getUser()) {
            throw $this->createNotFoundException('Programa no encontrado.');
        }

        $relativePath = $this->generateUrl(
            'app_program_public',
            ['token' => $program->getQrToken()],
        );
        $publicUrl = $publicUrlService->buildPublicUrl($request, $relativePath);

        $pngBinary = $qrCodeService->generatePngBinary($publicUrl, 12);

        return new Response($pngBinary, Response::HTTP_OK, [
            'Content-Type' => 'image/png',
            'Content-Disposition' => sprintf('attachment; filename="qr-programa-%d.png"', $program->getId()),
        ]);
    }
}
