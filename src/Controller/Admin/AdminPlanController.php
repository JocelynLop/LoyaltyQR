<?php

namespace App\Controller\Admin;

use App\Entity\Plan;
use App\Repository\PlanRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * CRUD de planes de suscripción (`/admin/planes`). Solo el admin los crea/edita/retira;
 * un negocio no puede cambiar su propio límite de programas/clientes, viene siempre del
 * plan que el admin le asignó (`Business::getProgramLimit()`/`getCustomerLimit()`).
 * Un plan con negocios asignados nunca se borra: se "retira" (`active = false`), así los
 * negocios que ya lo tienen lo conservan y solo deja de ofrecerse para negocios nuevos.
 */
#[IsGranted('ROLE_ADMIN')]
#[Route('/admin/planes')]
class AdminPlanController extends AbstractController
{
    #[Route('', name: 'app_admin_plans', methods: ['GET'])]
    public function index(PlanRepository $planRepository): Response
    {
        return $this->render('admin/plans_index.html.twig', [
            'plans' => $planRepository->findAllOrderedByCost(),
        ]);
    }

    #[Route('/nuevo', name: 'app_admin_plan_new', methods: ['GET', 'POST'])]
    public function new(Request $request, EntityManagerInterface $em): Response
    {
        $plan = new Plan();

        if ($request->isMethod('POST')) {
            $error = $this->applyRequestToPlan($plan, $request);
            if ($error === null) {
                $em->persist($plan);
                $em->flush();
                $this->addFlash('success', sprintf('Plan "%s" creado.', $plan->getName()));

                return $this->redirectToRoute('app_admin_plans');
            }
            $this->addFlash('error', $error);
        }

        return $this->render('admin/plan_form.html.twig', ['plan' => $plan, 'isNew' => true]);
    }

    #[Route('/{id}/editar', name: 'app_admin_plan_edit', methods: ['GET', 'POST'])]
    public function edit(Plan $plan, Request $request, EntityManagerInterface $em): Response
    {
        if ($request->isMethod('POST')) {
            $error = $this->applyRequestToPlan($plan, $request);
            if ($error === null) {
                $em->flush();
                $this->addFlash('success', sprintf('Plan "%s" actualizado.', $plan->getName()));

                return $this->redirectToRoute('app_admin_plans');
            }
            $this->addFlash('error', $error);
        }

        return $this->render('admin/plan_form.html.twig', ['plan' => $plan, 'isNew' => false]);
    }

    #[Route('/{id}/retirar', name: 'app_admin_plan_toggle_active', methods: ['POST'])]
    public function toggleActive(Plan $plan, Request $request, EntityManagerInterface $em): RedirectResponse
    {
        if (!$this->isCsrfTokenValid('admin_plan_toggle_' . $plan->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'Token de seguridad inválido.');

            return $this->redirectToRoute('app_admin_plans');
        }

        $plan->setActive(!$plan->isActive());
        $em->flush();

        $this->addFlash('success', sprintf('Plan "%s" %s.', $plan->getName(), $plan->isActive() ? 'reactivado' : 'retirado'));

        return $this->redirectToRoute('app_admin_plans');
    }

    private function applyRequestToPlan(Plan $plan, Request $request): ?string
    {
        if (!$this->isCsrfTokenValid('admin_plan_form', (string) $request->request->get('_token'))) {
            return 'Token de seguridad inválido.';
        }

        $name = trim((string) $request->request->get('name'));
        if ($name === '') {
            return 'Ingresa el nombre del plan.';
        }

        $cost = (string) $request->request->get('monthlyCost', '0');
        if (!is_numeric($cost) || (float) $cost < 0) {
            return 'El costo mensual debe ser un número válido.';
        }

        $programLimitRaw = trim((string) $request->request->get('programLimit'));
        $customerLimitRaw = trim((string) $request->request->get('customerLimit'));

        $plan->setName($name);
        $plan->setDescription(trim((string) $request->request->get('description')) ?: null);
        $plan->setMonthlyCost(number_format((float) $cost, 2, '.', ''));
        $plan->setProgramLimit($programLimitRaw !== '' ? max(1, (int) $programLimitRaw) : null);
        $plan->setCustomerLimit($customerLimitRaw !== '' ? max(1, (int) $customerLimitRaw) : null);

        return null;
    }
}
