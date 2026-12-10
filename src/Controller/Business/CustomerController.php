<?php

namespace App\Controller\Business;

use App\Entity\Business;
use App\Entity\Customer;
use App\Repository\LoyaltyCardRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Módulo "Clientes" del panel de negocio (`/dashboard/clientes`), separado de la tabla
 * operativa de tarjetas del resumen: aquí se gestiona el PERFIL del cliente, no sus
 * sellos del día a día.
 *
 * Tres pestañas sobre la misma barra `.lq-tabs` (ver `_customer_tabs.html.twig`):
 * - `list` (por defecto): tabla de clientes distintos del negocio, con "Ver información".
 * - Gráficas: en realidad navega a `AnalyticsController` (`/dashboard/analiticas`), que
 *   ya existía y queda intacto; comparte la misma barra de pestañas para que se sienta
 *   como una sola sección.
 * - `settings`: qué datos pide el negocio al registrar (`Business::askEmail/askSex/askBirthdate`),
 *   ya soportado por el backend de registro pero sin ninguna pantalla para configurarlo.
 */
#[IsGranted('ROLE_BUSINESS')]
class CustomerController extends AbstractController
{
    /**
     * Pestaña `list`: agrupa todas las tarjetas del negocio por cliente (un cliente puede
     * tener varias tarjetas, de distintos programas). El buscador (`q`) filtra en PHP
     * sobre los datos ya agrupados, no en la consulta — es intencional: ya se cargó todo
     * en una sola query (`findAllForBusinessWithCustomerAndProgram`), así que filtrar
     * antes de agrupar no ahorraría ninguna consulta extra y complicaría el agrupado.
     */
    #[Route('/dashboard/clientes', name: 'app_business_clients', methods: ['GET'])]
    public function list(Request $request, LoyaltyCardRepository $cardRepository): Response
    {
        /** @var Business $business */
        $business = $this->getUser();

        $tab = $request->query->get('tab') === 'settings' ? 'settings' : 'list';

        if ($tab === 'settings') {
            return $this->render('business/customers.html.twig', [
                'business' => $business,
                'tab' => $tab,
            ]);
        }

        $search = trim((string) $request->query->get('q', ''));
        $cards = $cardRepository->findAllForBusinessWithCustomerAndProgram($business);

        /** @var array<int, array{customer: Customer, cardCount: int, programTitles: list<string>}> $byCustomer */
        $byCustomer = [];
        foreach ($cards as $card) {
            $customer = $card->getCustomer();
            if ($customer === null) {
                continue;
            }
            $id = $customer->getId();
            if (!isset($byCustomer[$id])) {
                $byCustomer[$id] = ['customer' => $customer, 'cardCount' => 0, 'programTitles' => []];
            }
            $byCustomer[$id]['cardCount']++;
            $byCustomer[$id]['programTitles'][] = (string) $card->getProgram()?->getTitle();
        }

        if ($search !== '') {
            $needle = mb_strtolower($search);
            $byCustomer = array_filter($byCustomer, static function (array $row) use ($needle): bool {
                $customer = $row['customer'];
                $haystack = mb_strtolower(
                    $customer->getName() . ' ' . $customer->getPhone() . ' ' . $customer->getEmail(),
                );

                return str_contains($haystack, $needle);
            });
        }

        return $this->render('business/customers.html.twig', [
            'business' => $business,
            'tab' => $tab,
            'rows' => array_values($byCustomer),
            'search' => $search,
            'totalCount' => count($byCustomer),
        ]);
    }

    /**
     * Guarda qué datos pide el negocio al registrar un cliente nuevo (pestaña `settings`).
     * Los tres campos (`askEmail`/`askSex`/`askBirthdate`) ya existían en `Business` y los
     * consulta el flujo de registro real del cliente; a esta pantalla solo le faltaba
     * existir para poder configurarlos sin tocar la base de datos a mano.
     */
    #[Route('/dashboard/clientes/configuracion', name: 'app_business_customer_settings_update', methods: ['POST'])]
    public function updateSettings(Request $request, EntityManagerInterface $em): Response
    {
        /** @var Business $business */
        $business = $this->getUser();

        if (!$this->isCsrfTokenValid('business_customer_settings', (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'Token de seguridad inválido.');

            return $this->redirectToRoute('app_business_clients', ['tab' => 'settings']);
        }

        $business->setAskEmail((string) $request->request->get('ask_email'));
        $business->setAskSex((string) $request->request->get('ask_sex'));
        $business->setAskBirthdate((string) $request->request->get('ask_birthdate'));
        $em->flush();

        $this->addFlash('success', 'Se actualizaron los datos que se piden al registrarse.');

        return $this->redirectToRoute('app_business_clients', ['tab' => 'settings']);
    }

    /**
     * Ficha de un cliente puntual del negocio: solo accesible si tiene al menos una
     * tarjeta con ESTE negocio (nunca un cliente ajeno, aunque exista globalmente).
     */
    #[Route('/dashboard/clientes/{id}', name: 'app_business_customer_detail', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function detail(Customer $customer, LoyaltyCardRepository $cardRepository): Response
    {
        /** @var Business $business */
        $business = $this->getUser();

        $cards = array_filter(
            $cardRepository->findBy(['customer' => $customer], ['id' => 'DESC']),
            static fn ($card) => $card->getBusiness()?->getId() === $business->getId(),
        );

        if ($cards === []) {
            throw $this->createNotFoundException('Ese cliente no tiene tarjetas en este negocio.');
        }

        return $this->render('business/customer_detail.html.twig', [
            'business' => $business,
            'customer' => $customer,
            'cards' => array_values($cards),
        ]);
    }
}
