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
#[IsGranted('ROLE_BUSINESS')]
#[Route('/program')]
class RewardProgramController extends AbstractController
{
    /**
     * Muestra el formulario de creación de programa (GET) y guarda el nuevo `RewardProgram` (POST).
     *
     * Validación en servidor (no basta el `required` del HTML, que se salta con un POST directo):
     * nombre y recompensa son obligatorios. Si falta alguno, o si el plan ya llegó a su límite de
     * programas activos, se vuelve a pintar el formulario con lo que el negocio escribió
     * (HTTP 422) en lugar de redirigir, para que no tenga que capturarlo de nuevo.
     */
    #[Route('/new', name: 'app_program_new', methods: ['GET', 'POST'])]
    public function new(Request $request, EntityManagerInterface $em, RewardProgramRepository $programRepository): Response
    {
        // Valores con los que se pinta el formulario: los por defecto en GET, lo enviado en POST.
        $formData = [
            'title' => '',
            'rewardDescription' => '',
            'requiredStamps' => 10,
            'stampRule' => 'unlimited',
        ];

        if ($request->isMethod('POST')) {
            // Valida token CSRF para proteger el alta del programa.
            if (!$this->isCsrfTokenValid('program_new', (string) $request->request->get('_token'))) {
                $this->addFlash('error', 'Token de seguridad inválido.');

                return $this->redirectToRoute('app_program_new');
            }

            /** @var Business $business */
            $business = $this->getUser();

            $formData = [
                'title' => trim((string) $request->request->get('title')),
                'rewardDescription' => trim((string) $request->request->get('rewardDescription')),
                'requiredStamps' => max(1, (int) $request->request->get('requiredStamps', 10)),
                'stampRule' => $request->request->getString('stampRule', 'unlimited') === 'one_per_day' ? 'one_per_day' : 'unlimited',
            ];

            $error = null;
            $limit = $business->getProgramLimit();
            if ($limit !== null && $programRepository->countActiveByBusiness($business) >= $limit) {
                $error = sprintf('Alcanzaste el límite de %d programa(s) activo(s) de tu plan. Contacta al administrador para ampliarlo.', $limit);
            } elseif ($formData['title'] === '' || $formData['rewardDescription'] === '') {
                // Mismo mensaje que en edit(): un programa sin nombre o sin premio no es usable.
                $error = 'Completa el nombre del programa y la recompensa.';
            }

            if ($error !== null) {
                $this->addFlash('error', $error);

                return $this->render('program/new.html.twig', [
                    'business' => $business,
                    'formData' => $formData,
                ], new Response(null, Response::HTTP_UNPROCESSABLE_ENTITY));
            }

            // Construye el programa (su constructor genera automáticamente el `qrToken` único).
            $program = new RewardProgram();
            $program->setBusiness($business);
            $program->setTitle($formData['title']);
            $program->setRewardDescription($formData['rewardDescription']);
            $program->setRequiredStamps($formData['requiredStamps']);
            $program->setOneStampPerDay($formData['stampRule'] === 'one_per_day');
            $program->setIsActive(true);

            $em->persist($program);
            $em->flush();

            $this->addFlash('success', sprintf('Programa "%s" creado correctamente.', $program->getTitle()));

            return $this->redirectToRoute('app_business_dashboard');
        }

        return $this->render('program/new.html.twig', [
            'business' => $this->getUser(),
            'formData' => $formData,
        ]);
    }

    /**
     * Muestra el formulario de edición (GET) y guarda los cambios (POST) de un programa existente.
     * Permite editar nombre, recompensa, meta de sellos y la regla diaria; el estado activo/archivado
     * se gestiona por separado en {@see toggleActive()}.
     */
    #[Route('/{id}/edit', name: 'app_program_edit', methods: ['GET', 'POST'])]
    public function edit(RewardProgram $program, Request $request, EntityManagerInterface $em): Response
    {
        if ($program->getBusiness() !== $this->getUser()) {
            throw $this->createAccessDeniedException();
        }

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('program_edit_' . $program->getId(), (string) $request->request->get('_token'))) {
                $this->addFlash('error', 'Token de seguridad inválido.');

                return $this->redirectToRoute('app_program_edit', ['id' => $program->getId()]);
            }

            $title = trim((string) $request->request->get('title'));
            $rewardDescription = trim((string) $request->request->get('rewardDescription'));

            if ($title === '' || $rewardDescription === '') {
                $this->addFlash('error', 'Completa el nombre del programa y la recompensa.');

                return $this->redirectToRoute('app_program_edit', ['id' => $program->getId()]);
            }

            $program->setTitle($title);
            $program->setRewardDescription($rewardDescription);
            $program->setRequiredStamps(max(1, (int) $request->request->get('requiredStamps', $program->getRequiredStamps())));
            $program->setOneStampPerDay($request->request->getString('stampRule', 'unlimited') === 'one_per_day');

            $em->flush();

            $this->addFlash('success', sprintf('Programa "%s" actualizado correctamente.', $program->getTitle()));

            return $this->redirectToRoute('app_business_dashboard');
        }

        return $this->render('program/edit.html.twig', [
            'business' => $this->getUser(),
            'program' => $program,
        ]);
    }

    /**
     * Archiva o reactiva un programa perteneciente al negocio autenticado.
     *
     * Un programa archivado (`isActive = false`) deja de ser accesible desde su URL/QR
     * público (`app_program_public` rechaza el acceso), pero conserva su historial,
     * tarjetas y datos intactos: archivar nunca borra información.
     */
    #[Route('/{id}/archive', name: 'app_program_archive', methods: ['POST'])]
    public function toggleActive(RewardProgram $program, Request $request, EntityManagerInterface $em, RewardProgramRepository $programRepository): Response
    {
        /** @var Business $business */
        $business = $this->getUser();
        if ($program->getBusiness() !== $business) {
            throw $this->createAccessDeniedException();
        }

        if (!$this->isCsrfTokenValid('program_archive_' . $program->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'Token de seguridad inválido.');

            return $this->redirectToRoute('app_business_dashboard');
        }

        $nextValue = !$program->isActive();

        // Reactivar también cuenta contra el límite de programas: sin este chequeo, un
        // negocio en el límite podría archivar y reactivar otro programa para esquivarlo.
        $limit = $business->getProgramLimit();
        if ($nextValue === true && $limit !== null && $programRepository->countActiveByBusiness($business) >= $limit) {
            $this->addFlash('error', sprintf('No puedes reactivar "%s": alcanzaste el límite de %d programa(s) activo(s) de tu plan.', $program->getTitle(), $limit));

            return $this->redirectToRoute('app_business_dashboard');
        }

        $program->setIsActive($nextValue);
        $em->flush();

        $this->addFlash(
            'success',
            sprintf(
                'Programa "%s" %s.',
                $program->getTitle(),
                $nextValue ? 'reactivado' : 'archivado: ya no es accesible desde su QR público',
            ),
        );

        return $this->redirectToRoute('app_business_dashboard');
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
