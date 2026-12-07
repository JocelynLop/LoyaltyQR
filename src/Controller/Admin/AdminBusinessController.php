<?php

namespace App\Controller\Admin;

use App\Entity\Business;
use App\Form\AdminBusinessType;
use App\Repository\BusinessRepository;
use App\Repository\RewardProgramRepository;
use App\Service\AccountMailerService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Panel de gestión de negocios del administrador (`/admin/*`, firewall `admin`).
 *
 * El registro público (`/register`) está cerrado: desde esta fase, todo negocio
 * nuevo lo da de alta el administrador aquí, con un límite de programas opcional
 * y un enlace de activación de un solo uso (reutiliza el mismo mecanismo de
 * `resetTokenHash`/`resetTokenExpiresAt` que ya usa la recuperación de contraseña,
 * ver `PasswordResetController`) para que el dueño del negocio fije su propia
 * contraseña, en vez de que el admin le dicte una.
 */
#[IsGranted('ROLE_ADMIN')]
#[Route('/admin')]
class AdminBusinessController extends AbstractController
{
    private const TOKEN_TTL_SECONDS = 3600;
    private const PER_PAGE = 20;

    #[Route('', name: 'app_admin_dashboard', methods: ['GET'])]
    public function index(
        Request $request,
        BusinessRepository $businessRepository,
        RewardProgramRepository $programRepository,
    ): Response {
        $search = trim($request->query->getString('q', ''));
        $page = max(1, $request->query->getInt('page', 1));

        $qb = $businessRepository->createQueryBuilder('b')->orderBy('b.businessName', 'ASC');
        if ($search !== '') {
            $qb->andWhere('LOWER(b.businessName) LIKE :q OR LOWER(b.email) LIKE :q')
                ->setParameter('q', '%' . mb_strtolower($search) . '%');
        }
        $allBusinesses = $qb->getQuery()->getResult();

        $total = count($allBusinesses);
        $totalPages = max(1, (int) ceil($total / self::PER_PAGE));
        if ($page > $totalPages) {
            $page = $totalPages;
        }
        $pagedBusinesses = array_slice($allBusinesses, ($page - 1) * self::PER_PAGE, self::PER_PAGE);

        $rows = array_map(
            static fn (Business $business) => [
                'business' => $business,
                'activePrograms' => $programRepository->countActiveByBusiness($business),
                'cardCount' => $business->getLoyaltyCards()->count(),
            ],
            $pagedBusinesses,
        );

        return $this->render('admin/businesses_index.html.twig', [
            'rows' => $rows,
            'search' => $search,
            'pagination' => ['page' => $page, 'totalPages' => $totalPages],
        ]);
    }

    #[Route('/negocios/nuevo', name: 'app_admin_business_new', methods: ['GET', 'POST'])]
    public function new(
        Request $request,
        EntityManagerInterface $em,
        UserPasswordHasherInterface $passwordHasher,
        AccountMailerService $accountMailer,
    ): Response {
        $business = new Business();
        $form = $this->createForm(AdminBusinessType::class, $business);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            // Password inutilizable: el negocio nunca podrá iniciar sesión con ella,
            // solo activará su cuenta fijando una propia a través del enlace de abajo.
            $business->setPassword($passwordHasher->hashPassword($business, bin2hex(random_bytes(32))));

            $em->persist($business);
            $em->flush();

            $activationUrl = $this->generateActivationLink($business, $em, $accountMailer);

            return $this->render('admin/business_created.html.twig', [
                'editedBusiness' => $business,
                'activationUrl' => $activationUrl,
            ]);
        }

        return $this->render('admin/business_new.html.twig', [
            'form' => $form,
        ]);
    }

    #[Route('/negocios/{id}/editar', name: 'app_admin_business_edit', methods: ['GET', 'POST'])]
    public function edit(Business $business, Request $request, EntityManagerInterface $em): Response
    {
        $form = $this->createForm(AdminBusinessType::class, $business);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $em->flush();
            $this->addFlash('success', sprintf('Negocio "%s" actualizado.', $business->getBusinessName()));

            return $this->redirectToRoute('app_admin_dashboard');
        }

        // Nombrada `editedBusiness` (no `business`): `base.html.twig` usa una variable
        // llamada justo `business` para personalizar --lq-brand-color con SU color de
        // marca en las vistas del propio negocio; aquí re-skinearía el panel admin.
        return $this->render('admin/business_edit.html.twig', [
            'form' => $form,
            'editedBusiness' => $business,
        ]);
    }

    #[Route('/negocios/{id}/notas', name: 'app_admin_business_notes', methods: ['POST'])]
    public function updateNotes(Business $business, Request $request, EntityManagerInterface $em): Response
    {
        if (!$this->isCsrfTokenValid('admin_business_notes_' . $business->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'Token de seguridad inválido.');

            return $this->redirectToRoute('app_admin_business_edit', ['id' => $business->getId()]);
        }

        $business->setAdminNotes(trim((string) $request->request->get('adminNotes')) ?: null);
        $em->flush();

        $this->addFlash('success', 'Notas actualizadas.');

        return $this->redirectToRoute('app_admin_business_edit', ['id' => $business->getId()]);
    }

    #[Route('/negocios/{id}/suspender', name: 'app_admin_business_toggle_suspend', methods: ['POST'])]
    public function toggleSuspend(Business $business, Request $request, EntityManagerInterface $em): RedirectResponse
    {
        if (!$this->isCsrfTokenValid('admin_business_suspend_' . $business->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'Token de seguridad inválido.');

            return $this->redirectToRoute('app_admin_dashboard');
        }

        $next = !$business->isSuspended();
        $business->setSuspended($next);
        $em->flush();

        $this->addFlash('success', sprintf(
            'Negocio "%s" %s.',
            $business->getBusinessName(),
            $next ? 'suspendido' : 'reactivado',
        ));

        return $this->redirectToRoute('app_admin_dashboard');
    }

    #[Route('/negocios/{id}/regenerar-enlace', name: 'app_admin_business_regenerate_link', methods: ['POST'])]
    public function regenerateLink(
        Business $business,
        Request $request,
        EntityManagerInterface $em,
        AccountMailerService $accountMailer,
    ): Response {
        if (!$this->isCsrfTokenValid('admin_business_regen_' . $business->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'Token de seguridad inválido.');

            return $this->redirectToRoute('app_admin_business_edit', ['id' => $business->getId()]);
        }

        $activationUrl = $this->generateActivationLink($business, $em, $accountMailer);

        return $this->render('admin/business_created.html.twig', [
            'editedBusiness' => $business,
            'activationUrl' => $activationUrl,
            'regenerated' => true,
        ]);
    }

    #[Route('/negocios/{id}/eliminar', name: 'app_admin_business_delete', methods: ['POST'])]
    public function delete(
        Business $business,
        Request $request,
        EntityManagerInterface $em,
    ): RedirectResponse {
        if (!$this->isCsrfTokenValid('admin_business_delete_' . $business->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'Token de seguridad inválido.');

            return $this->redirectToRoute('app_admin_dashboard');
        }

        // Nunca se borra un negocio con actividad real: se conserva el historial de sus
        // clientes. La única vía para darlo de baja es suspenderlo. Los tres tipos de
        // registro (programas, clientes, tarjetas) tienen FK a `business` sin cascade,
        // así que cualquiera de ellos haría fallar el DELETE con un 500 si no se revisa aquí.
        if ($business->getRewardPrograms()->count() > 0 || $business->getCustomers()->count() > 0 || $business->getLoyaltyCards()->count() > 0) {
            $this->addFlash('error', 'No se puede eliminar un negocio con programas, clientes o tarjetas registradas. Suspéndelo en su lugar.');

            return $this->redirectToRoute('app_admin_dashboard');
        }

        $name = $business->getBusinessName();
        $em->remove($business);
        $em->flush();

        $this->addFlash('success', sprintf('Negocio "%s" eliminado.', $name));

        return $this->redirectToRoute('app_admin_dashboard');
    }

    /** Genera (o regenera) el token de activación y devuelve la URL completa de `/recuperar/{token}`. */
    private function generateActivationLink(Business $business, EntityManagerInterface $em, AccountMailerService $accountMailer): string
    {
        $plainToken = bin2hex(random_bytes(32));
        $business->setResetToken(
            hash('sha256', $plainToken),
            new \DateTimeImmutable('+' . self::TOKEN_TTL_SECONDS . ' seconds'),
        );
        $em->flush();

        $activationUrl = $this->generateUrl('app_business_reset_confirm', ['token' => $plainToken]);

        // Se intenta igual por correo (por si en producción sí hay un mailer real
        // configurado); la pantalla de confirmación del admin siempre muestra el
        // enlace también, porque en este entorno MAILER_DSN=null://null no entrega nada.
        $accountMailer->sendResetLinkEmail(
            $business->getEmail(),
            $business->getBusinessName() ?? $business->getEmail(),
            'Activa el acceso a tu panel de Loyalty QR',
            $activationUrl,
            self::TOKEN_TTL_SECONDS,
        );

        return $activationUrl;
    }
}
