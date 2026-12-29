<?php

namespace App\Controller\Admin;

use App\Entity\Business;
use App\Form\AdminBusinessType;
use App\Repository\BusinessRepository;
use App\Repository\LoyaltyCardRepository;
use App\Repository\RewardProgramRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Panel de gestión de negocios del administrador (`/admin/*`, firewall `admin`).
 *
 * Alta sin contraseña ni clave temporal: el admin nunca fija ni conoce ninguna
 * credencial del negocio (ver nota de diseño en `Business`). Tras crearlo, solo le
 * entrega su usuario; en su primera entrada el propio negocio configura su contraseña
 * y su clave de recuperación (`BusinessSecurityController::setup()`). Si el negocio
 * pierde ambas, "Reiniciar acceso" (`resetAccess()`) lo regresa a ese mismo estado
 * inicial, nunca genera ni entrega una clave nueva en su lugar.
 */
#[IsGranted('ROLE_ADMIN')]
#[Route('/admin')]
class AdminBusinessController extends AbstractController
{
    private const PER_PAGE = 20;

    /**
     * Listado de negocios (20 por página, orden alfabético, búsqueda por nombre/usuario/correo
     * o número de cuenta `LQ-00001`, que se muestra bajo el nombre).
     *
     * Rendimiento (2026-12-27): la página se corta en SQL (`COUNT` + `LIMIT`), ya no cargando
     * todos los negocios para hacer `array_slice`, y los conteos de programas activos y
     * tarjetas salen en dos consultas agrupadas para los negocios visibles (antes eran dos
     * consultas por fila). Sin `LOWER()`: la collation ya ignora mayúsculas.
     */
    #[Route('', name: 'app_admin_dashboard', methods: ['GET'])]
    public function index(
        Request $request,
        BusinessRepository $businessRepository,
        RewardProgramRepository $programRepository,
        LoyaltyCardRepository $cardRepository,
    ): Response {
        $search = trim($request->query->getString('q', ''));
        $page = max(1, $request->query->getInt('page', 1));

        $qb = $businessRepository->createQueryBuilder('b');
        if ($search !== '') {
            // También por número de cuenta (`LQ-00001`): es la referencia que el negocio pone en
            // sus transferencias, así el admin lo ubica directo al revisar un pago.
            $qb->andWhere('b.businessName LIKE :q OR b.username LIKE :q OR b.email LIKE :q OR b.customerNumber LIKE :q')
                ->setParameter('q', '%' . addcslashes($search, '%_') . '%');
        }

        $total = (int) (clone $qb)->select('COUNT(b.id)')->getQuery()->getSingleScalarResult();
        $totalPages = max(1, (int) ceil($total / self::PER_PAGE));
        if ($page > $totalPages) {
            $page = $totalPages;
        }

        /** @var list<Business> $pagedBusinesses */
        $pagedBusinesses = $qb
            ->orderBy('b.businessName', 'ASC')
            ->addOrderBy('b.id', 'ASC')
            ->setFirstResult(($page - 1) * self::PER_PAGE)
            ->setMaxResults(self::PER_PAGE)
            ->getQuery()
            ->getResult();

        $ids = array_map(static fn (Business $business): int => (int) $business->getId(), $pagedBusinesses);
        $activePrograms = $programRepository->countActiveByBusinessIds($ids);
        $cardCounts = $cardRepository->countByBusinessIds($ids);

        $rows = array_map(
            static fn (Business $business) => [
                'business' => $business,
                'activePrograms' => $activePrograms[(int) $business->getId()] ?? 0,
                'cardCount' => $cardCounts[(int) $business->getId()] ?? 0,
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
    public function new(Request $request, EntityManagerInterface $em): Response
    {
        $business = new Business();
        $form = $this->createForm(AdminBusinessType::class, $business);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            // Sin contraseña ni clave: el negocio configura ambas en su primera entrada.
            $em->persist($business);
            $em->flush();

            // El número de cuenta usa el id autoincremental, se asigna justo después del primer flush.
            $business->setCustomerNumber(sprintf('LQ-%05d', $business->getId()));
            $em->flush();

            return $this->render('admin/business_created.html.twig', [
                'editedBusiness' => $business,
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

    #[Route('/negocios/{id}/suspender', name: 'app_admin_business_toggle_suspend', methods: ['POST'])]
    public function toggleSuspend(Business $business, Request $request, EntityManagerInterface $em): RedirectResponse
    {
        if (!$this->isCsrfTokenValid('admin_business_suspend_' . $business->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'Token de seguridad inválido.');

            return $this->redirectToRoute('app_admin_dashboard');
        }

        $next = !$business->isSuspended();
        $business->setSuspended($next);

        if ($next) {
            $reason = trim((string) $request->request->get('reason'));
            $business->setDeactivation(new \DateTimeImmutable(), $reason !== '' ? $reason : null);
        } else {
            $business->setDeactivation(null, null);
        }

        $em->flush();

        $this->addFlash('success', sprintf(
            'Negocio "%s" %s.',
            $business->getBusinessName(),
            $next ? 'suspendido' : 'reactivado',
        ));

        return $this->redirectToRoute('app_admin_dashboard');
    }

    /**
     * "Reiniciar acceso": borra contraseña y clave de recuperación del negocio y lo
     * regresa al estado de "primera vez". Nunca genera ni entrega una clave nueva: el
     * negocio vuelve a configurar las suyas por sí mismo al entrar solo con su usuario.
     */
    #[Route('/negocios/{id}/reiniciar-acceso', name: 'app_admin_business_reset_access', methods: ['POST'])]
    public function resetAccess(Business $business, Request $request, EntityManagerInterface $em): RedirectResponse
    {
        if (!$this->isCsrfTokenValid('admin_business_reset_access_' . $business->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'Token de seguridad inválido.');

            return $this->redirectToRoute('app_admin_business_edit', ['id' => $business->getId()]);
        }

        $business->resetAccess();
        $em->flush();

        $this->addFlash('success', sprintf(
            'Acceso de "%s" reiniciado: deberá entrar solo con su usuario para configurar una nueva contraseña y clave de recuperación.',
            $business->getBusinessName(),
        ));

        return $this->redirectToRoute('app_admin_business_edit', ['id' => $business->getId()]);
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
        // clientes. La única vía para darlo de baja es suspenderlo. Programas y tarjetas
        // tienen FK a `business` sin cascade, así que cualquiera haría fallar el DELETE
        // con un 500 si no se revisa aquí.
        if ($business->getRewardPrograms()->count() > 0 || $business->getLoyaltyCards()->count() > 0) {
            $this->addFlash('error', 'No se puede eliminar un negocio con programas, clientes o tarjetas registradas. Suspéndelo en su lugar.');

            return $this->redirectToRoute('app_admin_dashboard');
        }

        $name = $business->getBusinessName();
        $em->remove($business);
        $em->flush();

        $this->addFlash('success', sprintf('Negocio "%s" eliminado.', $name));

        return $this->redirectToRoute('app_admin_dashboard');
    }
}
