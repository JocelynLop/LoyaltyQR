<?php

namespace App\Controller;

use App\Entity\Business;
use App\Entity\Customer;
use App\Entity\LoyaltyCard;
use App\Repository\CustomerRepository;
use App\Repository\LoyaltyCardRepository;
use App\Repository\RewardProgramRepository;
use App\Repository\StampTransactionRepository;
use App\Service\PublicUrlService;
use App\Service\QrCodeService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Controlador público del portal de clientes y visualización de tarjetas digitales.
 *
 * Gestiona las cuatro experiencias principales orientadas al cliente final:
 * 1. `/p/{token}` (`programPortal`): entrada al escanear el QR de un negocio; permite
 *    registrarse con contraseña o iniciar sesión para obtener/abrir su tarjeta del programa.
 * 2. `/mi-tarjeta` (`lookup`): portal global donde el cliente inicia sesión con correo/teléfono
 *    y contraseña para ver todos los negocios donde está registrado agrupados con sus tarjetas.
 * 3. `/negocio/{id}/cliente` (`businessCustomerLookup`): portal acotado a un solo negocio
 *    con su branding propio.
 * 4. `/tarjeta/{cardToken}` (`showCard`): tarjeta digital personalizada del cliente con
 *    cuadrícula de sellos, QR único (y `?r={rewardToken}` al completar meta), historial reciente
 *    y barra de control rápido ("Modo negocio") cuando la abre el dueño autenticado.
 *
 * Nota sobre sesiones de cliente:
 * A diferencia de `Business` (que usa Symfony Security), la autenticación de clientes se maneja
 * mediante claves de sesión explícitas (`lq_customer_auth` y `lq_biz_customer_auth_{id}`) para
 * permitir que un negocio y una vista de cliente coexistan sin conflicto y para agrupar
 * cuentas del mismo cliente en múltiples negocios que compartan contraseña.
 */
class CustomerPortalController extends AbstractController
{
    /** Clave de sesión PHP que almacena las cuentas `Customer` verificadas globalmente. */
    public const SESSION_CUSTOMER_AUTH = 'lq_customer_auth';

    /** Longitud mínima exigida para la contraseña de clientes al registrarse. */
    private const MIN_PASSWORD_LENGTH = 6;

    /**
     * Limpia completamente cualquier sesión de cliente (global y por negocio).
     * Se invoca al cerrar sesión de cliente y al regresar a `/` o `/login`.
     */
    public static function clearCustomerSessions(SessionInterface $session): void
    {
        $session->remove(self::SESSION_CUSTOMER_AUTH);
        $session->remove('lq_customer_identifier');
        $session->remove('lq_customer_last_identifier');

        foreach (array_keys($session->all()) as $key) {
            if (is_string($key) && str_starts_with($key, 'lq_biz_customer_')) {
                $session->remove($key);
            }
        }
    }

    /**
     * Portal público de un programa de recompensa (`/p/{token}`), destino del QR del negocio.
     *
     * Soporta dos modos en el mismo formulario por pestañas:
     * - `register`: crea el `Customer` aislado para ese negocio (o actualiza con contraseña una
     *   cuenta legacy sin contraseña), crea su `LoyaltyCard` si no existía y autentica la sesión.
     * - `lookup`: valida correo/teléfono + contraseña dentro de ese negocio, emite la tarjeta del
     *   programa si el cliente aún no participaba en él y redirige a `/tarjeta/{cardToken}`.
     */
    #[Route('/p/{token}', name: 'app_program_public', methods: ['GET', 'POST'])]
    public function programPortal(
        string $token,
        Request $request,
        RewardProgramRepository $programRepository,
        CustomerRepository $customerRepository,
        LoyaltyCardRepository $cardRepository,
        UserPasswordHasherInterface $passwordHasher,
        EntityManagerInterface $em,
    ): Response {
        $program = $programRepository->findOneBy(['qrToken' => $token]);
        if (!$program || !$program->isActive()) {
            throw $this->createNotFoundException('Programa de recompensa no disponible.');
        }

        $business = $program->getBusiness();
        $activeTab = $request->query->getString('tab', 'register');
        if (!in_array($activeTab, ['register', 'lookup'], true)) {
            $activeTab = 'register';
        }

        $error = null;
        $formData = [
            'name' => '',
            'phone' => '',
            'email' => '',
            'identifier' => '',
        ];

        $portalPath = $this->generateUrl('app_program_public', ['token' => $token]);

        if ($request->isMethod('POST')) {
            $mode = $request->request->getString('mode', 'register');
            $activeTab = $mode === 'lookup' ? 'lookup' : 'register';

            if (!$this->isCsrfTokenValid('customer_portal_' . $token, (string) $request->request->get('_token'))) {
                $error = 'La sesión del formulario expiró. Por favor intenta de nuevo.';
            } elseif ($activeTab === 'lookup') {
                $identifier = trim((string) $request->request->get('identifier'));
                $plainPassword = (string) $request->request->get('password');
                $formData['identifier'] = $identifier;

                if ($identifier === '' || $plainPassword === '') {
                    $error = 'Ingresa tu correo electrónico o teléfono y tu contraseña.';
                } else {
                    $customer = $customerRepository->findOneByBusinessAndEmailOrPhone($business, $identifier);

                    if (!$customer) {
                        $error = 'No encontramos una cuenta registrada con esos datos en este negocio. Regístrate en la pestaña "Registrarme".';
                    } elseif ($customer->getPassword() === null) {
                        $error = 'Tu cuenta aún no tiene contraseña registrada. Crea tu contraseña desde la pestaña "Registrarme" usando el mismo correo y teléfono.';
                    } elseif (!$passwordHasher->isPasswordValid($customer, $plainPassword)) {
                        $error = 'Contraseña incorrecta. Verifica tus datos e intenta de nuevo.';
                    } else {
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

                        $this->authenticateCustomerSession(
                            $request->getSession(),
                            $identifier,
                            $plainPassword,
                            $customerRepository,
                            $passwordHasher,
                            $customer,
                        );

                        return $this->redirectToRoute('app_customer_card', [
                            'cardToken' => $card->getCardToken(),
                            'back' => $portalPath,
                        ]);
                    }
                }
            } else {
                $name = trim((string) $request->request->get('name'));
                $phone = trim((string) $request->request->get('phone'));
                $email = mb_strtolower(trim((string) $request->request->get('email')));
                $plainPassword = (string) $request->request->get('password');
                $confirmPassword = (string) $request->request->get('password_confirm');

                $formData['name'] = $name;
                $formData['phone'] = $phone;
                $formData['email'] = $email;

                if ($name === '' || $phone === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    $error = 'Completa tu nombre, teléfono y un correo electrónico válido.';
                } elseif (mb_strlen($plainPassword) < self::MIN_PASSWORD_LENGTH) {
                    $error = sprintf('La contraseña debe tener al menos %d caracteres.', self::MIN_PASSWORD_LENGTH);
                } elseif ($plainPassword !== $confirmPassword) {
                    $error = 'Las contraseñas no coinciden. Verifica ambos campos.';
                } else {
                    // Strictly isolate customer records per business so no data is shared across businesses
                    $customer = $customerRepository->findOneByBusinessAndEmailOrPhone($business, $email)
                        ?? $customerRepository->findOneByBusinessAndEmailOrPhone($business, $phone);

                    if ($customer) {
                        if ($customer->getPassword() !== null && !$passwordHasher->isPasswordValid($customer, $plainPassword)) {
                            $error = 'Ya existe una cuenta registrada con ese correo o teléfono en este negocio. Si es tu cuenta, inicia sesión en la pestaña "Ya tengo tarjeta" con tu contraseña.';
                        } elseif ($customer->getPassword() === null) {
                            // Upgrade legacy passwordless account safely
                            $customer->setPassword($passwordHasher->hashPassword($customer, $plainPassword));
                        }
                    } else {
                        $customer = new Customer();
                        $customer->setBusiness($business);
                        $customer->setName($name);
                        $customer->setPhone($phone);
                        $customer->setEmail($email);
                        $customer->setPassword($passwordHasher->hashPassword($customer, $plainPassword));
                        $em->persist($customer);
                    }

                    if ($error === null) {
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
                        }

                        $em->flush();

                        $this->authenticateCustomerSession(
                            $request->getSession(),
                            $email,
                            $plainPassword,
                            $customerRepository,
                            $passwordHasher,
                            $customer,
                        );

                        return $this->redirectToRoute('app_customer_card', [
                            'cardToken' => $card->getCardToken(),
                            'back' => $portalPath,
                        ]);
                    }
                }
            }
        }

        return $this->render('customer/program_portal.html.twig', [
            'business' => $business,
            'program' => $program,
            'activeTab' => $activeTab,
            'error' => $error,
            'formData' => $formData,
            'portalPath' => $portalPath,
        ]);
    }

    /**
     * Portal global de clientes (`/mi-tarjeta`): "Mis negocios y tarjetas".
     *
     * - Recibe logins tanto desde su propia vista como desde `/` (`origin = home`) y `/login` (`origin = login`).
     * - Busca todos los registros `Customer` con el mismo correo o teléfono y verifica la contraseña
     *   contra cada uno; solo desbloquea los negocios cuya contraseña coincida.
     * - Agrupa las tarjetas por negocio (`businessGroups`) y calcula el resumen global
     *   (negocios registrados, tarjetas activas y premios listos para canje).
     * - Soporta `?logout=1` o `?reset=1` para cerrar sesión de cliente y volver a `/?tab=cliente`.
     */
    #[Route('/mi-tarjeta', name: 'app_customer_lookup', methods: ['GET', 'POST'])]
    public function lookup(
        Request $request,
        CustomerRepository $customerRepository,
        LoyaltyCardRepository $cardRepository,
        UserPasswordHasherInterface $passwordHasher,
    ): Response {
        $session = $request->getSession();
        $currentPath = $this->generateUrl('app_customer_lookup');

        if ($request->query->getBoolean('reset') || $request->query->getBoolean('logout')) {
            self::clearCustomerSessions($session);

            $response = $this->redirectToRoute('app_home', ['tab' => 'cliente']);
            $response->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');

            return $response;
        }

        $backNav = $this->resolveBackNavigation(
            $request,
            'lq_back_lookup',
            $currentPath,
            ['/tarjeta/'],
        );

        $identifier = '';
        $customers = [];
        $cards = [];
        $businessGroups = [];
        $authenticated = false;
        $error = null;

        if ($request->isMethod('POST')) {
            $origin = $request->request->getString('origin', '');
            $identifier = trim((string) $request->request->get('identifier'));
            $plainPassword = (string) $request->request->get('password');

            if (!$this->isCsrfTokenValid('customer_lookup', (string) $request->request->get('_token'))) {
                $error = 'La sesión del formulario expiró. Intenta nuevamente.';
            } elseif ($identifier === '' || $plainPassword === '') {
                $error = 'Ingresa tu correo electrónico o teléfono y tu contraseña.';
            } else {
                $candidates = $customerRepository->findAllByEmailOrPhone($identifier);
                $verified = [];
                $hasLegacyWithoutPassword = false;

                foreach ($candidates as $candidate) {
                    if ($candidate->getPassword() === null) {
                        $hasLegacyWithoutPassword = true;
                        continue;
                    }
                    if ($passwordHasher->isPasswordValid($candidate, $plainPassword)) {
                        $verified[] = $candidate;
                    }
                }

                if ($verified !== []) {
                    $this->storeCustomerAuth($session, $identifier, $verified);

                    return $this->redirectToRoute('app_customer_lookup');
                }

                if ($candidates === []) {
                    $error = 'No encontramos una cuenta con ese correo o teléfono.';
                } elseif ($hasLegacyWithoutPassword) {
                    $error = 'Esta cuenta fue creada antes de activar contraseñas. Escanea el QR del negocio para configurar tu contraseña y proteger tu acceso.';
                } else {
                    $error = 'Correo/teléfono o contraseña incorrectos.';
                }
            }

            if ($error !== null && in_array($origin, ['home', 'login'], true)) {
                $this->addFlash('customer_login_error', $error);
                $session->set('lq_customer_last_identifier', $identifier);

                return $this->redirectToRoute($origin === 'login' ? 'app_login' : 'app_home', [
                    'tab' => 'cliente',
                ]);
            }
        }

        $authData = $session->get(self::SESSION_CUSTOMER_AUTH);
        if (is_array($authData) && !empty($authData['customer_ids'])) {
            $customerIds = array_values(array_filter(array_map('intval', (array) $authData['customer_ids'])));
            if ($customerIds !== []) {
                $customers = $customerRepository->findBy(['id' => $customerIds], ['id' => 'DESC']);
                if ($customers !== []) {
                    $authenticated = true;
                    $identifier = (string) ($authData['identifier'] ?? $customers[0]->getEmail());
                    $foundCards = $cardRepository->findBy(['customer' => $customers], ['id' => 'DESC']);
                    foreach ($foundCards as $card) {
                        $cardBusiness = $card->getBusiness();
                        if ($cardBusiness && $cardBusiness === $card->getCustomer()?->getBusiness()) {
                            $cards[] = $card;
                        }
                    }

                    // Build grouped businesses list (including registered businesses even if card list is empty)
                    foreach ($customers as $cust) {
                        $biz = $cust->getBusiness();
                        if (!$biz || $biz->getId() === null) {
                            continue;
                        }
                        $bizId = $biz->getId();
                        if (!isset($businessGroups[$bizId])) {
                            $businessGroups[$bizId] = [
                                'business' => $biz,
                                'customer' => $cust,
                                'cards' => [],
                                'readyCount' => 0,
                                'totalRedeemed' => 0,
                            ];
                        }
                    }

                    foreach ($cards as $card) {
                        $biz = $card->getBusiness();
                        if (!$biz || $biz->getId() === null) {
                            continue;
                        }
                        $bizId = $biz->getId();
                        if (!isset($businessGroups[$bizId])) {
                            $businessGroups[$bizId] = [
                                'business' => $biz,
                                'customer' => $card->getCustomer(),
                                'cards' => [],
                                'readyCount' => 0,
                                'totalRedeemed' => 0,
                            ];
                        }
                        $businessGroups[$bizId]['cards'][] = $card;
                        $required = max(1, $card->getProgram()?->getRequiredStamps() ?? 1);
                        if (($card->getCurrentStamps() ?? 0) >= $required) {
                            $businessGroups[$bizId]['readyCount']++;
                        }
                        $businessGroups[$bizId]['totalRedeemed'] += ($card->getRedeemedCount() ?? 0);
                    }
                } else {
                    $session->remove(self::SESSION_CUSTOMER_AUTH);
                }
            }
        }

        $readyRewardsCount = 0;
        foreach ($cards as $card) {
            $required = max(1, $card->getProgram()?->getRequiredStamps() ?? 1);
            if (($card->getCurrentStamps() ?? 0) >= $required) {
                $readyRewardsCount++;
            }
        }

        $response = $this->render('customer/lookup.html.twig', [
            'identifier' => $identifier,
            'customer' => $customers[0] ?? null,
            'cards' => $cards,
            'businessGroups' => array_values($businessGroups),
            'summary' => [
                'businesses' => count($businessGroups),
                'cards' => count($cards),
                'readyRewards' => $readyRewardsCount,
            ],
            'authenticated' => $authenticated,
            'searched' => $authenticated,
            'error' => $error,
            'scopedBusiness' => null,
            'backUrl' => $backNav['url'],
            'backLabel' => $backNav['label'],
            'currentPath' => $currentPath,
        ]);
        $response->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');

        return $response;
    }

    /**
     * Portal de consulta de tarjetas acotado a un único negocio (`/negocio/{id}/cliente`).
     *
     * Reutiliza la vista `customer/lookup.html.twig` aplicando la identidad visual de `$business`.
     * Primero revisa si existe sesión acotada a este negocio (`lq_biz_customer_auth_{id}`) y,
     * si no, aprovecha la sesión global (`lq_customer_auth`) si el cliente ya está autenticado
     * en este comercio.
     */
    #[Route('/negocio/{id}/cliente', name: 'app_business_customer_portal', methods: ['GET', 'POST'])]
    public function businessCustomerLookup(
        Business $business,
        Request $request,
        CustomerRepository $customerRepository,
        LoyaltyCardRepository $cardRepository,
        UserPasswordHasherInterface $passwordHasher,
    ): Response {
        $session = $request->getSession();
        $sessionKey = 'lq_biz_customer_auth_' . $business->getId();
        $currentPath = $this->generateUrl('app_business_customer_portal', ['id' => $business->getId()]);

        if ($request->query->getBoolean('reset') || $request->query->getBoolean('logout')) {
            self::clearCustomerSessions($session);

            $response = $this->redirectToRoute('app_business_customer_portal', ['id' => $business->getId()]);
            $response->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');

            return $response;
        }

        $backNav = $this->resolveBackNavigation(
            $request,
            'lq_back_biz_' . $business->getId(),
            $currentPath,
            ['/mi-tarjeta', '/tarjeta/'],
        );

        $identifier = '';
        $customer = null;
        $cards = [];
        $authenticated = false;
        $error = null;

        if ($request->isMethod('POST')) {
            $identifier = trim((string) $request->request->get('identifier'));
            $plainPassword = (string) $request->request->get('password');

            if (!$this->isCsrfTokenValid('customer_lookup', (string) $request->request->get('_token'))) {
                $error = 'La sesión del formulario expiró. Intenta nuevamente.';
            } elseif ($identifier === '' || $plainPassword === '') {
                $error = 'Ingresa tu correo electrónico o teléfono y tu contraseña.';
            } else {
                $candidate = $customerRepository->findOneByBusinessAndEmailOrPhone($business, $identifier);
                if (!$candidate) {
                    $error = 'No encontramos una cuenta con ese correo o teléfono en ' . $business->getBusinessName() . '.';
                } elseif ($candidate->getPassword() === null) {
                    $error = 'Tu cuenta aún no tiene contraseña registrada. Escanea el código QR del negocio y regístrate para crear tu contraseña.';
                } elseif (!$passwordHasher->isPasswordValid($candidate, $plainPassword)) {
                    $error = 'Contraseña incorrecta. Verifica tus datos e intenta de nuevo.';
                } else {
                    $session->set($sessionKey, [
                        'customer_id' => $candidate->getId(),
                        'identifier' => $identifier,
                    ]);
                    $this->authenticateCustomerSession(
                        $session,
                        $identifier,
                        $plainPassword,
                        $customerRepository,
                        $passwordHasher,
                        $candidate,
                    );

                    return $this->redirectToRoute('app_business_customer_portal', ['id' => $business->getId()]);
                }
            }
        }

        // Check business-scoped auth first, then fall back to global authenticated customer session if matching this business
        $bizAuth = $session->get($sessionKey);
        if (is_array($bizAuth) && !empty($bizAuth['customer_id'])) {
            $found = $customerRepository->find((int) $bizAuth['customer_id']);
            if ($found && $found->getBusiness() === $business) {
                $customer = $found;
                $identifier = (string) ($bizAuth['identifier'] ?? $found->getEmail());
                $authenticated = true;
            } else {
                $session->remove($sessionKey);
            }
        }

        if (!$authenticated) {
            $globalAuth = $session->get(self::SESSION_CUSTOMER_AUTH);
            if (is_array($globalAuth) && !empty($globalAuth['customer_ids'])) {
                $customerIds = array_values(array_filter(array_map('intval', (array) $globalAuth['customer_ids'])));
                if ($customerIds !== []) {
                    $found = $customerRepository->findOneBy([
                        'id' => $customerIds,
                        'business' => $business,
                    ]);
                    if ($found) {
                        $customer = $found;
                        $identifier = (string) ($globalAuth['identifier'] ?? $found->getEmail());
                        $authenticated = true;
                    }
                }
            }
        }

        if ($authenticated && $customer) {
            $cards = $cardRepository->findBy([
                'business' => $business,
                'customer' => $customer,
            ], ['id' => 'DESC']);
        }

        $response = $this->render('customer/lookup.html.twig', [
            'business' => $business,
            'scopedBusiness' => $business,
            'identifier' => $identifier,
            'customer' => $customer,
            'cards' => $cards,
            'businessGroups' => [],
            'summary' => [
                'businesses' => $customer ? 1 : 0,
                'cards' => count($cards),
                'readyRewards' => 0,
            ],
            'authenticated' => $authenticated,
            'searched' => $authenticated,
            'error' => $error,
            'backUrl' => $backNav['url'],
            'backLabel' => $backNav['label'],
            'currentPath' => $currentPath,
        ]);
        $response->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');

        return $response;
    }

    /**
     * Muestra la tarjeta digital individual de un cliente (`/tarjeta/{cardToken}`).
     *
     * Funciones clave:
     * - Valida la integridad entre tarjeta, negocio y cliente (aislamiento estricto).
     * - Auto-sana el estado `reward_ready` y genera `rewardToken` si ya se alcanzó la meta.
     * - Construye el QR de la tarjeta: mientras acumula sellos apunta a `/tarjeta/{cardToken}`;
     *   al completar la meta añade `?r={rewardToken}` para que el canje sea de un solo uso.
     * - Si llega con `?r=...`, evalúa si el premio es válido (`valid_reward`) o ya fue cobrado (`already_claimed`).
     * - Detecta si quien abre la URL es el dueño del negocio (`$isBusinessOwner`) para mostrar
     *   la barra superior de acciones rápidas (+1 Sello / Cobrar premio) directamente al escanear.
     * - Carga los últimos 10 movimientos de la tarjeta (`StampTransaction`).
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

        if ($customer && $business && $customer->getBusiness() !== $business) {
            throw $this->createNotFoundException('Tarjeta de lealtad no válida.');
        }

        $currentPath = $this->generateUrl('app_customer_card', ['cardToken' => $card->getCardToken()]);
        $backNav = $this->resolveBackNavigation(
            $request,
            'lq_back_card_' . $card->getId(),
            $currentPath,
            [],
        );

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
            10,
        );

        return $this->render('customer/card.html.twig', [
            'business' => $business,
            'program' => $program,
            'customer' => $customer,
            'card' => $card,
            'cardQrSvg' => $qrCodeService->generateSvgDataUri($cardQrUrl),
            'cardDirectUrl' => $cardDirectUrl,
            'transactions' => $transactions,
            'isBusinessOwner' => $isBusinessOwner,
            'rewardCodeStatus' => $rewardCodeStatus,
            'scannedRewardToken' => $scannedRewardToken,
            'stampedToday' => $stampedToday,
            'backUrl' => $backNav['url'],
            'backLabel' => $backNav['label'],
            'currentPath' => $currentPath,
        ]);
    }

    /**
     * Autentica en sesión al cliente en todos los negocios donde tenga cuenta con el mismo
     * correo/teléfono y la misma contraseña verificada (experiencia unificada sin mezclar datos).
     */
    private function authenticateCustomerSession(
        SessionInterface $session,
        string $identifier,
        string $plainPassword,
        CustomerRepository $customerRepository,
        UserPasswordHasherInterface $passwordHasher,
        Customer $primaryCustomer,
    ): void {
        $verified = [$primaryCustomer->getId() => $primaryCustomer];

        $lookupKeys = array_unique(array_filter([
            trim($identifier),
            trim((string) $primaryCustomer->getEmail()),
            trim((string) $primaryCustomer->getPhone()),
        ]));

        foreach ($lookupKeys as $key) {
            foreach ($customerRepository->findAllByEmailOrPhone($key) as $candidate) {
                if ($candidate->getId() === null || isset($verified[$candidate->getId()])) {
                    continue;
                }
                if ($candidate->getPassword() !== null && $passwordHasher->isPasswordValid($candidate, $plainPassword)) {
                    $verified[$candidate->getId()] = $candidate;
                }
            }
        }

        $this->storeCustomerAuth($session, $identifier, array_values($verified));
    }

    /**
     * Persiste en sesión los IDs de las cuentas `Customer` verificadas para el usuario actual.
     *
     * @param Customer[] $customers
     */
    private function storeCustomerAuth(SessionInterface $session, string $identifier, array $customers): void
    {
        $ids = [];
        $name = '';
        foreach ($customers as $customer) {
            if ($customer->getId() !== null) {
                $ids[] = $customer->getId();
                if ($name === '') {
                    $name = (string) $customer->getName();
                }
            }
        }

        $session->set(self::SESSION_CUSTOMER_AUTH, [
            'identifier' => $identifier,
            'customer_ids' => array_values(array_unique($ids)),
            'name' => $name,
        ]);
        $session->remove('lq_customer_identifier');
    }

    /**
     * Resuelve de forma segura la URL y etiqueta del enlace "Volver" evitando bucles ping-pong.
     *
     * Prioridad:
     * 1. Parámetro explícito `?back=...` si es una ruta interna válida y no está en `$ignorePrefixes`.
     * 2. Cabecera HTTP `Referer` del mismo host si es una ruta interna válida.
     * 3. Último destino válido guardado en sesión bajo `$sessionKey`.
     * 4. Respaldo seguro: ruta de inicio (`/`).
     *
     * @param list<string> $ignorePrefixes Prefijos de rutas que no deben usarse como destino "Volver".
     * @return array{url: string, label: string}
     */
    private function resolveBackNavigation(
        Request $request,
        string $sessionKey,
        string $currentPath,
        array $ignorePrefixes,
    ): array {
        $session = $request->getSession();
        $homeUrl = $this->generateUrl('app_home');

        $candidate = null;
        $explicitBack = $request->query->get('back');
        if (is_string($explicitBack) && $explicitBack !== '') {
            $candidate = $this->sanitizeInternalUrl($explicitBack, $currentPath, $ignorePrefixes);
        }

        if ($candidate === null) {
            $referer = $request->headers->get('referer');
            if (is_string($referer) && $referer !== '') {
                $parts = parse_url($referer);
                $refererHost = $parts['host'] ?? null;
                if ($refererHost === null || strcasecmp($refererHost, $request->getHost()) === 0) {
                    $refPath = ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
                    $candidate = $this->sanitizeInternalUrl($refPath, $currentPath, $ignorePrefixes);
                }
            }
        }

        if ($candidate !== null) {
            $session->set($sessionKey, $candidate);
        }

        $saved = $session->get($sessionKey);
        if (is_string($saved) && $saved !== '') {
            $savedPath = parse_url($saved, PHP_URL_PATH) ?: '/';
            if ($savedPath !== $currentPath && $savedPath !== '/' && $savedPath !== '/login') {
                return [
                    'url' => $saved,
                    'label' => 'Volver',
                ];
            }
        }

        return [
            'url' => $homeUrl,
            'label' => 'Volver al inicio',
        ];
    }

    /**
     * Sanitiza una URL interna de retorno: exige que empiece con `/` (sin `//`), que sea distinta
     * a la ruta actual y que no coincida con prefijos ignorados (evita Open Redirect y bucles).
     *
     * @param list<string> $ignorePrefixes
     */
    private function sanitizeInternalUrl(string $rawUrl, string $currentPath, array $ignorePrefixes): ?string
    {
        $trimmed = trim($rawUrl);
        if ($trimmed === '' || !str_starts_with($trimmed, '/') || str_starts_with($trimmed, '//')) {
            return null;
        }

        $path = parse_url($trimmed, PHP_URL_PATH) ?: '/';
        if ($path === $currentPath) {
            return null;
        }

        foreach ($ignorePrefixes as $prefix) {
            if ($path === $prefix || str_starts_with($path, $prefix)) {
                return null;
            }
        }

        return $trimmed;
    }
}
