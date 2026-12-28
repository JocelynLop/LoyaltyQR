<?php

namespace App\Controller;

use App\Entity\Business;
use App\Entity\Customer;
use App\Entity\LoyaltyCard;
use App\Entity\RewardProgram;
use App\Repository\CustomerRepository;
use App\Repository\LoyaltyCardRepository;
use App\Repository\RewardProgramRepository;
use App\Repository\StampTransactionRepository;
use App\Security\CustomerDeviceAuthenticator;
use App\Service\CustomerDeviceService;
use App\Service\CustomerLoginThrottle;
use App\Service\PlanLimitService;
use App\Service\PublicUrlService;
use App\Service\QrCodeService;
use App\Util\PhoneNumber;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Controlador público del portal de clientes y visualización de tarjetas digitales.
 *
 * Desde F3, el cliente es un principal real de Symfony Security SIN contraseña (ver
 * `Customer`, `CustomerDeviceAuthenticator`, `CustomerAuthController`): aquí ya no se lee
 * ni escribe ningún arreglo de sesión manual, solo `$this->getUser()`.
 *
 * Gestiona las cuatro experiencias principales orientadas al cliente final:
 * 1. `/p/{token}` (`programPortal`): entrada al escanear el QR de un negocio. Identidad
 *    por teléfono (global, no por negocio; únicamente 10 dígitos sin código de país, ver
 *    `App\Util\PhoneNumber`): si el teléfono ya existe se reutiliza esa
 *    cuenta SOLO si el nombre coincide con el registrado (`CustomerRepository::nameMatches`,
 *    misma regla que `/acceso`); sus datos nunca se sobrescriben, solo se completan los
 *    vacíos. Antes de emitir tarjeta se valida `PlanLimitService` (límite del plan y
 *    negocio suspendido/vencido).
 * 2. `/mi-tarjeta` (`lookup`): "Mis negocios y tarjetas" del cliente autenticado.
 * 3. `/negocio/{id}/cliente` (`businessCustomerLookup`): igual pero acotado a un negocio.
 * 4. `/tarjeta/{cardToken}` (`showCard`) y `/tarjeta/{cardToken}/historial` (`cardHistory`):
 *    tarjeta digital (rediseño F6: QR grande, últimos 5 movimientos + "ver todo" paginado,
 *    un solo botón "Volver" arriba, sin enlaces a otros establecimientos).
 */
class CustomerPortalController extends AbstractController
{
    /** Mensaje al cliente cuando el plan del negocio llegó a su límite (sin exponer detalles del plan). */
    private const CUSTOMER_LIMIT_MESSAGE = 'Este negocio no está aceptando clientes nuevos en este momento. Si ya tienes una tarjeta aquí, usa el mismo WhatsApp con el que te registraste.';

    #[Route('/p/{token}', name: 'app_program_public', methods: ['GET', 'POST'])]
    public function programPortal(
        string $token,
        Request $request,
        RewardProgramRepository $programRepository,
        CustomerRepository $customerRepository,
        LoyaltyCardRepository $cardRepository,
        EntityManagerInterface $em,
        CustomerDeviceService $deviceService,
        Security $security,
        PlanLimitService $planLimitService,
        CustomerLoginThrottle $loginThrottle,
    ): Response {
        $program = $programRepository->findOneBy(['qrToken' => $token]);
        if (!$program || !$program->isActive()) {
            throw $this->createNotFoundException('Programa de recompensa no disponible.');
        }

        $business = $program->getBusiness();

        // Ya autenticado (dispositivo recordado u otra sesión activa): solo abre/emite su tarjeta.
        $existingCustomer = $this->getUser();
        if ($existingCustomer instanceof Customer) {
            if (!$planLimitService->canAcceptCustomer($business, $existingCustomer)) {
                return $this->render('customer/program_portal.html.twig', [
                    'business' => $business,
                    'program' => $program,
                    'error' => self::CUSTOMER_LIMIT_MESSAGE,
                    'formData' => ['name' => '', 'phone' => '', 'email' => '', 'sex' => '', 'birthMonth' => '', 'birthDay' => ''],
                    'limitReached' => true,
                ]);
            }

            $card = $this->findOrCreateCard($em, $cardRepository, $business, $existingCustomer, $program);

            return $this->redirectToRoute('app_customer_card', ['cardToken' => $card->getCardToken()]);
        }

        $error = null;
        $formData = ['name' => '', 'phone' => '', 'email' => '', 'sex' => '', 'birthMonth' => '', 'birthDay' => ''];

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('customer_portal_' . $token, (string) $request->request->get('_token'))) {
                $error = 'La sesión del formulario expiró. Intenta de nuevo.';
            } else {
                $name = trim((string) $request->request->get('name'));
                // WhatsApp: únicamente 10 dígitos, sin signos ni código de país (`PhoneNumber::isValid`).
                // No se "limpia" lo escrito: si no son exactamente 10 números se rechaza.
                // `$phoneInput` solo sirve para volver a mostrar lo que escribió si hay error.
                $phoneInput = trim((string) $request->request->get('phone'));
                $phone = PhoneNumber::isValid($phoneInput) ? $phoneInput : '';
                $email = mb_strtolower(trim((string) $request->request->get('email')));
                // Solo `F`/`M`/`O` (ver `Customer::SEX_LABELS`); cualquier otro valor se ignora.
                $sex = Customer::normalizeSex((string) $request->request->get('sex')) ?? '';
                $birthMonth = max(0, (int) $request->request->get('birthMonth', 0));
                $birthDay = max(0, (int) $request->request->get('birthDay', 0));

                $formData = [
                    'name' => $name, 'phone' => $phone !== '' ? $phone : $phoneInput, 'email' => $email, 'sex' => $sex,
                    'birthMonth' => $birthMonth ?: '', 'birthDay' => $birthDay ?: '',
                ];

                if ($name === '' || $phoneInput === '') {
                    $error = 'Completa tu nombre y tu WhatsApp.';
                } elseif ($phone === '') {
                    $error = 'Tu WhatsApp debe tener únicamente 10 dígitos, sin código de país (ej. 2291234567).';
                } elseif ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    $error = 'El correo electrónico no es válido.';
                } elseif ($business->getAskEmail() === 'required' && $email === '') {
                    $error = 'Este negocio requiere un correo electrónico.';
                } elseif ($business->getAskSex() === 'required' && $sex === '') {
                    $error = 'Este negocio requiere indicar el sexo.';
                } elseif ($business->getAskBirthdate() === 'required' && ($birthMonth < 1 || $birthDay < 1)) {
                    $error = 'Este negocio requiere tu fecha de nacimiento.';
                } else {
                    $customer = $customerRepository->findOneByPhone($phone);

                    // WhatsApp ya registrado: el nombre es la prueba de identidad (misma regla que
                    // `/acceso`). Sin esto, conocer el teléfono de alguien bastaba para entrar a su
                    // cuenta y sobrescribirle el nombre. Los fallos gastan el mismo límite que
                    // `/acceso` (`CustomerLoginThrottle`); un nombre correcto no gasta nada.
                    if ($customer !== null && !$customerRepository->nameMatches($customer, $name)) {
                        if ($loginThrottle->isBlocked($request, $phone)) {
                            $error = 'Demasiados intentos. Espera unos minutos e inténtalo de nuevo.';
                        } else {
                            $loginThrottle->registerFailure($request, $phone);
                            $error = 'Este WhatsApp ya está registrado con otro nombre. Escribe tu nombre tal como lo registraste, o entra desde "¿Ya tienes cuenta?".';
                        }
                    }

                    if ($error === null && $email !== '') {
                        $emailOwner = $customerRepository->findOneByEmailCaseInsensitive($email);
                        if ($emailOwner !== null && ($customer === null || $emailOwner->getId() !== $customer->getId())) {
                            $error = 'Ese correo ya está registrado con otro WhatsApp. Usa el WhatsApp con el que te registraste originalmente.';
                        }
                    }

                    // Antes de crear/actualizar nada: si es cliente nuevo para el negocio y el plan
                    // ya está lleno, no se crea ni el `Customer` ni la tarjeta.
                    if ($error === null && !$planLimitService->canAcceptCustomer($business, $customer)) {
                        $error = self::CUSTOMER_LIMIT_MESSAGE;
                    }

                    if ($error === null) {
                        // Cliente existente: nunca se sobrescriben sus datos, solo se completan los
                        // que estén vacíos (el nombre ya coincide, así que tampoco se toca).
                        if ($customer === null) {
                            $customer = new Customer();
                            $customer->setPhone($phone);
                            $customer->setName($name);
                        }
                        if ($email !== '' && $customer->getEmail() === null) {
                            $customer->setEmail($email);
                        }
                        if ($sex !== '' && $customer->getSex() === null) {
                            $customer->setSex($sex);
                        }
                        if ($birthMonth >= 1 && $birthDay >= 1 && $customer->getBirthMonth() === null) {
                            $customer->setBirthDate($birthMonth, $birthDay);
                        }

                        $em->persist($customer);
                        $em->flush();

                        $card = $this->findOrCreateCard($em, $cardRepository, $business, $customer, $program);

                        // Navegador con sesión de NEGOCIO activa (p. ej. el dueño probando su QR o
                        // registrando a un cliente desde su equipo): se emite la tarjeta, pero NO se
                        // inicia la sesión del cliente ni se deja su cookie de dispositivo. Negocio y
                        // cliente comparten el firewall `main`, así que iniciarla reemplazaría la
                        // sesión del negocio (antes lo sacaba del panel con un 403).
                        if ($this->getUser() instanceof Business) {
                            $this->addFlash('info', 'Cliente registrado. Tu sesión de negocio sigue activa en este navegador, así que no se inició la sesión del cliente aquí.');

                            return $this->redirectToRoute('app_customer_card', ['cardToken' => $card->getCardToken()]);
                        }

                        $cookie = $deviceService->issueCookie($customer, $request);
                        $security->login($customer, CustomerDeviceAuthenticator::class, 'main');

                        $response = $this->redirectToRoute('app_customer_card', ['cardToken' => $card->getCardToken()]);
                        $response->headers->setCookie($cookie);

                        return $response;
                    }
                }
            }
        }

        return $this->render('customer/program_portal.html.twig', [
            'business' => $business,
            'program' => $program,
            'error' => $error,
            'formData' => $formData,
            'businessSessionActive' => $this->getUser() instanceof Business,
        ]);
    }

    /**
     * Portal global de clientes (`/mi-tarjeta`): "Mis negocios y tarjetas".
     * Sin autenticación propia aquí: si no hay `Customer` logueado, remite a `/acceso`.
     */
    #[Route('/mi-tarjeta', name: 'app_customer_lookup', methods: ['GET'])]
    public function lookup(LoyaltyCardRepository $cardRepository): Response
    {
        $customer = $this->getUser();
        if (!$customer instanceof Customer) {
            return $this->render('customer/lookup.html.twig', [
                'authenticated' => false,
                'scopedBusiness' => null,
                'customer' => null,
                'businessGroups' => [],
                'summary' => ['businesses' => 0, 'cards' => 0, 'readyRewards' => 0],
            ]);
        }

        $cards = $cardRepository->findBy(['customer' => $customer], ['id' => 'DESC']);

        $businessGroups = [];
        $readyRewardsCount = 0;
        foreach ($cards as $card) {
            $biz = $card->getBusiness();
            if (!$biz || $biz->getId() === null) {
                continue;
            }
            $bizId = $biz->getId();
            if (!isset($businessGroups[$bizId])) {
                $businessGroups[$bizId] = ['business' => $biz, 'cards' => [], 'readyCount' => 0];
            }
            $businessGroups[$bizId]['cards'][] = $card;

            $required = max(1, $card->getProgram()?->getRequiredStamps() ?? 1);
            if (($card->getCurrentStamps() ?? 0) >= $required) {
                $businessGroups[$bizId]['readyCount']++;
                $readyRewardsCount++;
            }
        }

        return $this->render('customer/lookup.html.twig', [
            'authenticated' => true,
            'scopedBusiness' => null,
            'customer' => $customer,
            'businessGroups' => array_values($businessGroups),
            'summary' => [
                'businesses' => count($businessGroups),
                'cards' => count($cards),
                'readyRewards' => $readyRewardsCount,
            ],
        ]);
    }

    /** Portal de consulta de tarjetas acotado a un único negocio (`/negocio/{id}/cliente`). */
    #[Route('/negocio/{id}/cliente', name: 'app_business_customer_portal', methods: ['GET'])]
    public function businessCustomerLookup(Business $business, LoyaltyCardRepository $cardRepository): Response
    {
        $customer = $this->getUser();
        if (!$customer instanceof Customer) {
            return $this->render('customer/lookup.html.twig', [
                'authenticated' => false,
                'business' => $business,
                'scopedBusiness' => $business,
                'customer' => null,
                'cards' => [],
            ]);
        }

        $cards = $cardRepository->findBy(['business' => $business, 'customer' => $customer], ['id' => 'DESC']);

        return $this->render('customer/lookup.html.twig', [
            'authenticated' => true,
            'business' => $business,
            'scopedBusiness' => $business,
            'customer' => $customer,
            'cards' => $cards,
        ]);
    }

    /**
     * Muestra la tarjeta digital individual de un cliente (`/tarjeta/{cardToken}`).
     * Rediseño F6: QR grande y visible, últimos 5 movimientos + "ver todo" paginado,
     * un único botón "Volver" arriba, sin enlaces a otros establecimientos.
     */
    #[Route('/tarjeta/{cardToken}', name: 'app_customer_card', methods: ['GET'])]
    public function showCard(
        string $cardToken,
        Request $request,
        LoyaltyCardRepository $cardRepository,
        StampTransactionRepository $transactionRepository,
        QrCodeService $qrCodeService,
        PublicUrlService $publicUrlService,
        EntityManagerInterface $em,
    ): Response {
        $card = $cardRepository->findOneBy(['cardToken' => $cardToken]);
        if (!$card) {
            throw $this->createNotFoundException('Tarjeta de lealtad no encontrada.');
        }

        $business = $card->getBusiness();
        $program = $card->getProgram();
        $customer = $card->getCustomer();

        $required = max(1, $program?->getRequiredStamps() ?? 1);
        $current = $card->getCurrentStamps() ?? 0;
        $readyToRedeem = $current >= $required;

        if ($readyToRedeem && ($card->getRewardToken() === null || $card->getStatus() !== 'reward_ready')) {
            $card->setStatus('reward_ready');
            if ($card->getRewardToken() === null) {
                $card->setRewardToken(bin2hex(random_bytes(16)));
            }
            $em->flush();
        }

        $cardDirectUrl = $publicUrlService->buildPublicUrl(
            $request,
            $this->generateUrl('app_customer_card', ['cardToken' => $card->getCardToken()]),
        );

        $cardUrlParams = ['cardToken' => $card->getCardToken()];
        if ($readyToRedeem && $card->getRewardToken() !== null) {
            $cardUrlParams['r'] = $card->getRewardToken();
        }

        $cardQrUrl = $publicUrlService->buildPublicUrl(
            $request,
            $this->generateUrl('app_customer_card', $cardUrlParams),
        );

        $scannedRewardToken = trim((string) $request->query->get('r', ''));
        $rewardCodeStatus = null;
        if ($scannedRewardToken !== '') {
            $expected = $card->getRewardToken();
            if ($readyToRedeem && $expected !== null && hash_equals($expected, $scannedRewardToken)) {
                $rewardCodeStatus = 'valid_reward';
            } else {
                $rewardCodeStatus = 'already_claimed';
            }
        }

        $loggedUser = $this->getUser();
        $isBusinessOwner = $loggedUser instanceof Business && $business && $loggedUser->getId() === $business->getId();
        $stampedToday = $program !== null
            && $program->isOneStampPerDay()
            && $transactionRepository->hasEarnedStampToday($card, new \DateTimeImmutable());

        $transactions = $transactionRepository->findBy(
            ['loyaltyCard' => $card],
            ['createdAt' => 'DESC', 'id' => 'DESC'],
            5,
        );
        $hasMoreHistory = count($transactionRepository->findBy(['loyaltyCard' => $card], null, 6)) > 5;

        $backUrl = $isBusinessOwner
            ? $this->generateUrl('app_business_dashboard')
            : $this->generateUrl('app_customer_lookup');

        return $this->render('customer/card.html.twig', [
            'business' => $business,
            'program' => $program,
            'customer' => $customer,
            'card' => $card,
            'cardQrSvg' => $qrCodeService->generateSvgDataUri($cardQrUrl),
            'cardDirectUrl' => $cardDirectUrl,
            'transactions' => $transactions,
            'hasMoreHistory' => $hasMoreHistory,
            'isBusinessOwner' => $isBusinessOwner,
            'rewardCodeStatus' => $rewardCodeStatus,
            'scannedRewardToken' => $scannedRewardToken,
            'stampedToday' => $stampedToday,
            'backUrl' => $backUrl,
        ]);
    }

    /** Historial completo paginado de una tarjeta (botón "Ver todo" de `showCard`). */
    #[Route('/tarjeta/{cardToken}/historial', name: 'app_customer_card_history', methods: ['GET'])]
    public function cardHistory(
        string $cardToken,
        Request $request,
        LoyaltyCardRepository $cardRepository,
        StampTransactionRepository $transactionRepository,
    ): Response {
        $card = $cardRepository->findOneBy(['cardToken' => $cardToken]);
        if (!$card) {
            throw $this->createNotFoundException('Tarjeta de lealtad no encontrada.');
        }

        $perPage = 20;
        // COUNT en SQL (antes cargaba todos los movimientos de la tarjeta solo para contarlos).
        $total = $transactionRepository->count(['loyaltyCard' => $card]);
        $totalPages = max(1, (int) ceil($total / $perPage));
        $page = min($totalPages, max(1, $request->query->getInt('page', 1)));

        $transactions = $transactionRepository->findBy(
            ['loyaltyCard' => $card],
            ['createdAt' => 'DESC', 'id' => 'DESC'],
            $perPage,
            ($page - 1) * $perPage,
        );

        return $this->render('customer/card_history.html.twig', [
            'card' => $card,
            'business' => $card->getBusiness(),
            'transactions' => $transactions,
            'pagination' => ['page' => $page, 'totalPages' => $totalPages],
        ]);
    }

    private function findOrCreateCard(
        EntityManagerInterface $em,
        LoyaltyCardRepository $cardRepository,
        Business $business,
        Customer $customer,
        RewardProgram $program,
    ): LoyaltyCard {
        $card = $cardRepository->findOneBy([
            'business' => $business,
            'customer' => $customer,
            'program' => $program,
        ]);

        if (!$card) {
            $card = new LoyaltyCard();
            $card->setBusiness($business);
            $card->setCustomer($customer);
            $card->setProgram($program);
            $em->persist($card);
            $em->flush();
        }

        return $card;
    }
}
