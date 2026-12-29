<?php

namespace App\Controller;

use App\Entity\Business;
use App\Entity\LoyaltyCard;
use App\Entity\StampTransaction;
use App\Repository\LoyaltyCardRepository;
use App\Repository\RewardProgramRepository;
use App\Repository\StampTransactionRepository;
use App\Service\BrandThemeService;
use App\Service\PublicUrlService;
use App\Service\QrCodeService;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\Exception\FileException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Controlador principal del panel administrativo de negocios (`/dashboard/*`).
 *
 * Requiere rol `ROLE_BUSINESS` (cuenta `Business` autenticada) y centraliza:
 * - Resumen principal y generación de QR por programa (`index`).
 * - Endpoint JSON de actualización en tiempo real (`liveData`) basado en firma SHA-1.
 * - Personalización de marca, logotipo, tarjeta y plantilla de WhatsApp (`customization`).
 * - Historial de movimientos con filtros por día/mes/todo, tipo y programa (`movements`).
 * - Detección de clientes inactivos y seguimiento de envíos por WhatsApp (`inactiveCustomers`, `markWhatsappSent`).
 * - Escáner y verificación de tarjetas QR del cliente (`scan`).
 * - Otorgamiento de sellos (`addStamp`) y canje único de recompensas (`redeemCard`) con bloqueo pesimista.
 */
#[IsGranted('ROLE_BUSINESS')]
class BusinessDashboardController extends AbstractController
{
    /** Validez del código aleatorio de verificación enviado por WhatsApp (5 minutos). */
    public const REDEEM_CODE_TTL_SECONDS = 300;

    /** Intentos fallidos permitidos por código de canje antes de invalidarlo. */
    public const REDEEM_CODE_MAX_ATTEMPTS = 5;

    /** Tarjetas por página en la tabla del Resumen (misma cantidad que la paginación anterior). */
    public const DASHBOARD_CARDS_PER_PAGE = 10;

    /** Tarjetas por página en la pantalla de Inactivos. */
    public const INACTIVE_PER_PAGE = 50;
    /**
     * Pantalla principal del dashboard: KPIs (incluido el conteo de programas, con link a
     * `programs()`) y la tabla de tarjetas emitidas a clientes (con actualización en vivo).
     * La cuadrícula de programas con su QR ya NO vive aquí, ver `programs()` más abajo.
     *
     * La tabla se pagina en el servidor (`DASHBOARD_CARDS_PER_PAGE`) y `dashboard.js` pide las
     * demás páginas/búsquedas a `liveData()`. La carga inicial respeta `?q=` y `?page=`
     * (2026-12-28): el JS mantiene la URL sincronizada y las acciones de la tabla (+1 Sello,
     * canje) regresan a esa misma URL, así el negocio no pierde su búsqueda ni su página.
     */
    #[Route('/dashboard', name: 'app_business_dashboard')]
    public function index(
        Request $request,
        RewardProgramRepository $programRepository,
        LoyaltyCardRepository $cardRepository,
        StampTransactionRepository $transactionRepository,
        EntityManagerInterface $em,
    ): Response {
        /** @var Business $business */
        $business = $this->getUser();

        $snapshot = $this->buildDashboardSnapshot(
            $business,
            $this->readDashboardSearch($request),
            max(1, $request->query->getInt('page', 1)),
            $programRepository,
            $cardRepository,
            $transactionRepository,
            $em,
        );

        return $this->render('business/dashboard.html.twig', [
            'business' => $business,
            'programCount' => $snapshot['activeProgramCount'],
            'cardCount' => $snapshot['cardCount'],
            'cards' => $snapshot['cards'],
            'cardsPagination' => $snapshot['pagination'],
            'todayMovementsCount' => $snapshot['todayMovementsCount'],
            'inactiveCount' => $snapshot['inactiveCount'],
            'stampedTodayMap' => $snapshot['stampedTodayMap'],
            'dashboardSignature' => $snapshot['signature'],
        ]);
    }

    /** Texto buscado en la tabla del Resumen (`?q=`), recortado a 100 caracteres. */
    private function readDashboardSearch(Request $request): string
    {
        return mb_substr(trim($request->query->getString('q', '')), 0, 100);
    }

    /**
     * Programas de recompensa del negocio (`/dashboard/programas`), separado del resumen:
     * cuadrícula de 3 columnas con su QR público grande (antes vivía en `index`, mezclado
     * con la tabla operativa de tarjetas de clientes).
     */
    #[Route('/dashboard/programas', name: 'app_business_programs', methods: ['GET'])]
    public function programs(
        Request $request,
        RewardProgramRepository $programRepository,
        QrCodeService $qrCodeService,
        PublicUrlService $publicUrlService,
    ): Response {
        /** @var Business $business */
        $business = $this->getUser();

        $programs = $programRepository->findBy(['business' => $business], ['id' => 'DESC']);
        $programQrs = $this->buildProgramQrs($programs, $request, $qrCodeService, $publicUrlService);

        return $this->render('business/programs.html.twig', [
            'business' => $business,
            'programs' => $programs,
            'programQrs' => $programQrs,
        ]);
    }

    /** @param RewardProgram[] $programs */
    private function buildProgramQrs(
        array $programs,
        Request $request,
        QrCodeService $qrCodeService,
        PublicUrlService $publicUrlService,
    ): array {
        $programQrs = [];
        foreach ($programs as $program) {
            $relativePath = $this->generateUrl(
                'app_program_public',
                ['token' => $program->getQrToken()],
            );
            $url = $publicUrlService->buildPublicUrl($request, $relativePath);
            $programQrs[$program->getId()] = [
                'url' => $url,
                'svgDataUri' => $qrCodeService->generateSvgDataUri($url),
            ];
        }

        return $programQrs;
    }

    /**
     * Endpoint JSON consultado periódicamente por `dashboard.js` (cada 3.5 s) para refrescar
     * sin recargar la página cuando un cliente se registra, recibe un sello o canjea un premio.
     * También atiende la búsqueda y el cambio de página de la tabla (`?q=` y `?page=`).
     *
     * Compara la firma SHA-1 actual contra el parámetro `?since=` recibido; si no hay cambios,
     * responde `changed: false` sin re-renderizar la tabla HTML para ahorrar ancho de banda.
     */
    #[Route('/dashboard/live-data', name: 'app_business_dashboard_live', methods: ['GET'])]
    public function liveData(
        Request $request,
        RewardProgramRepository $programRepository,
        LoyaltyCardRepository $cardRepository,
        StampTransactionRepository $transactionRepository,
        EntityManagerInterface $em,
    ): JsonResponse {
        /** @var Business $business */
        $business = $this->getUser();

        $snapshot = $this->buildDashboardSnapshot(
            $business,
            $this->readDashboardSearch($request),
            max(1, $request->query->getInt('page', 1)),
            $programRepository,
            $cardRepository,
            $transactionRepository,
            $em,
        );

        $since = trim((string) $request->query->get('since', ''));
        if ($since !== '' && hash_equals($snapshot['signature'], $since)) {
            return $this->json([
                'ok' => true,
                'changed' => false,
                'signature' => $snapshot['signature'],
            ]);
        }

        $cardsHtml = $this->renderView('business/_cards_table.html.twig', [
            'cards' => $snapshot['cards'],
            'stampedTodayMap' => $snapshot['stampedTodayMap'],
            'search' => $snapshot['pagination']['search'],
            'page' => $snapshot['pagination']['page'],
        ]);

        return $this->json([
            'ok' => true,
            'changed' => true,
            'signature' => $snapshot['signature'],
            'stats' => [
                'programs' => $snapshot['activeProgramCount'],
                'cards' => $snapshot['cardCount'],
                'todayMovements' => $snapshot['todayMovementsCount'],
                'inactive' => $snapshot['inactiveCount'],
            ],
            'pagination' => $snapshot['pagination'],
            'cardsHtml' => $cardsHtml,
        ]);
    }

    /**
     * Construye una instantánea consistente del estado actual del negocio para `index()` y `liveData()`.
     *
     * Rendimiento (2026-12-27): antes cargaba TODAS las tarjetas del negocio y consultaba
     * "¿selló hoy?" tarjeta por tarjeta (con 20,000 clientes: ~10,000 consultas y 10 s cada
     * 3.5 s). Ahora todo son conteos o consultas acotadas a la página visible:
     * - Auto-sanación (healing): solo se cargan las tarjetas que ya alcanzaron sus sellos pero
     *   no tienen `status = 'reward_ready'` o `rewardToken` (normalmente ninguna).
     * - KPIs con `COUNT`: tarjetas, movimientos de hoy y clientes con 30+ días inactivos.
     * - Tabla: una página de `DASHBOARD_CARDS_PER_PAGE` tarjetas (más recientes primero), con
     *   la búsqueda aplicada en SQL.
     * - Mapa `stampedTodayMap` (programas de 1 sello por día) en UNA consulta para la página.
     * - Firma determinista `sha1` (KPIs + búsqueda/página + filas visibles) para el polling.
     *
     * @return array{
     *     activeProgramCount: int,
     *     cardCount: int,
     *     cards: list<LoyaltyCard>,
     *     pagination: array{page: int, totalPages: int, matched: int, perPage: int, search: string},
     *     todayMovementsCount: int,
     *     inactiveCount: int,
     *     stampedTodayMap: array<int, bool>,
     *     signature: string
     * }
     */
    private function buildDashboardSnapshot(
        Business $business,
        string $search,
        int $page,
        RewardProgramRepository $programRepository,
        LoyaltyCardRepository $cardRepository,
        StampTransactionRepository $transactionRepository,
        EntityManagerInterface $em,
    ): array {
        // Solo los activos cuentan en el resumen (los archivados no ocupan lugar del plan).
        $activeProgramCount = $programRepository->countActiveByBusiness($business);

        $toHeal = $cardRepository->findNeedingRewardHealing($business);
        foreach ($toHeal as $card) {
            $card->setStatus('reward_ready');
            if ($card->getRewardToken() === null) {
                $card->setRewardToken(bin2hex(random_bytes(16)));
            }
        }
        if ($toHeal !== []) {
            $em->flush();
        }

        $perPage = self::DASHBOARD_CARDS_PER_PAGE;
        $cardCount = $cardRepository->countForBusiness($business);
        $result = $cardRepository->findPageForBusiness($business, $search, $page, $perPage);
        $totalPages = max(1, (int) ceil($result['total'] / $perPage));
        if ($page > $totalPages) {
            // Página fuera de rango (p. ej. la búsqueda dejó menos resultados): la última válida.
            $page = $totalPages;
            $result = $cardRepository->findPageForBusiness($business, $search, $page, $perPage);
        }
        $cards = $result['cards'];

        $now = new \DateTimeImmutable();
        $todayStart = $now->setTime(0, 0, 0);
        $todayEnd = $todayStart->modify('+1 day');
        $todayMovementsCount = $transactionRepository->countForBusinessBetween($business, $todayStart, $todayEnd);
        $inactiveCount = $cardRepository->countInactiveForBusiness($business, 30);

        $oneStampPerDayIds = [];
        foreach ($cards as $card) {
            if ($card->getProgram()?->isOneStampPerDay()) {
                $oneStampPerDayIds[] = (int) $card->getId();
            }
        }
        $stampedIds = array_flip($transactionRepository->findCardIdsWithEarnBetween($oneStampPerDayIds, $todayStart, $todayEnd));
        $stampedTodayMap = [];
        foreach ($oneStampPerDayIds as $cardId) {
            $stampedTodayMap[$cardId] = isset($stampedIds[$cardId]);
        }

        $signatureParts = [
            'p:' . $activeProgramCount,
            'c:' . $cardCount,
            'tm:' . $todayMovementsCount,
            'in:' . $inactiveCount,
            'q:' . $search,
            'pg:' . $page . '/' . $totalPages . '/' . $result['total'],
        ];
        foreach ($cards as $card) {
            $signatureParts[] = sprintf(
                '%d:%d:%d:%s:%d:%d:%s',
                $card->getId() ?? 0,
                $card->getCurrentStamps() ?? 0,
                $card->getRedeemedCount() ?? 0,
                (string) $card->getStatus(),
                ($stampedTodayMap[$card->getId()] ?? false) ? 1 : 0,
                $card->hasActiveRedeemCode($now) ? ($card->getRedeemCodeExpiresAt()?->getTimestamp() ?? 0) : 0,
                (string) ($card->getCustomer()?->getName() ?? ''),
            );
        }

        return [
            'activeProgramCount' => $activeProgramCount,
            'cardCount' => $cardCount,
            'cards' => $cards,
            'pagination' => [
                'page' => $page,
                'totalPages' => $totalPages,
                'matched' => $result['total'],
                'perPage' => $perPage,
                'search' => $search,
            ],
            'todayMovementsCount' => $todayMovementsCount,
            'inactiveCount' => $inactiveCount,
            'stampedTodayMap' => $stampedTodayMap,
            'signature' => sha1(implode('|', $signatureParts)),
        ];
    }

    /**
     * Módulo de personalización visual y de marca (`/dashboard/personalizacion`).
     *
     * Permite configurar:
     * - Datos del comercio: nombre, subtítulo de tarjeta, descripción y contacto.
     * - Logotipo y franja de fotos (estilo `photo`): subida segura validando MIME
     *   (`png`, `jpg`, `webp`) y tamaño máximo, renombrado aleatorio
     *   (`biz-{id}-{hex}.{ext}`) y borrado del archivo anterior al reemplazar o quitar.
     * - Diseño: color principal/secundario (hex válidos), estilo de tarjeta, icono y forma de sellos.
     * - WhatsApp: código de país y plantilla por defecto para reactivación.
     *
     * Autoguardado: no hay botón "Guardar" (ver `customization.html.twig`); el formulario
     * se envía solo vía `fetch()` (`dashboard.js`) cada vez que el negocio edita un campo,
     * identificado por el header `X-Requested-With: XMLHttpRequest`. Para esas peticiones
     * se responde JSON (`ok`/`error`) en vez de flash + redirect, para no interrumpir con
     * una recarga de página mientras el negocio sigue ajustando su diseño.
     */
    #[Route('/dashboard/personalizacion', name: 'app_business_customization', methods: ['GET', 'POST'])]
    public function customization(
        Request $request,
        EntityManagerInterface $em,
        BrandThemeService $brandThemeService,
    ): Response {
        /** @var Business $business */
        $business = $this->getUser();
        $isAjax = $request->isXmlHttpRequest();

        if ($request->isMethod('POST')) {
            $fail = function (string $message) use ($isAjax): Response {
                if ($isAjax) {
                    return $this->json(['ok' => false, 'error' => $message], 422);
                }
                $this->addFlash('error', $message);

                return $this->redirectToRoute('app_business_customization');
            };

            if (!$this->isCsrfTokenValid('business_customization', (string) $request->request->get('_token'))) {
                return $fail('Token de seguridad inválido. Intenta nuevamente.');
            }

            $businessName = trim((string) $request->request->get('businessName'));
            if ($businessName !== '') {
                $business->setBusinessName(mb_substr($businessName, 0, 255));
            }

            $cardSubtitle = trim((string) $request->request->get('cardSubtitle'));
            $business->setCardSubtitle($cardSubtitle !== '' ? mb_substr($cardSubtitle, 0, 120) : null);

            $description = trim((string) $request->request->get('description'));
            $business->setDescription($description !== '' ? $description : null);

            $contactInfo = trim((string) $request->request->get('contactInfo'));
            $business->setContactInfo($contactInfo !== '' ? mb_substr($contactInfo, 0, 255) : null);

            $primaryColor = trim((string) $request->request->get('primaryColor'));
            if ($brandThemeService->isValidHexColor($primaryColor)) {
                $business->setPrimaryColor(strtolower($primaryColor));
            }

            $secondaryColor = trim((string) $request->request->get('secondaryColor'));
            if ($secondaryColor === '') {
                $business->setSecondaryColor(null);
            } elseif ($brandThemeService->isValidHexColor($secondaryColor)) {
                $business->setSecondaryColor(strtolower($secondaryColor));
            }

            $cardStyle = trim((string) $request->request->get('cardStyle', 'gradient'));
            if (array_key_exists($cardStyle, BrandThemeService::CARD_STYLES)) {
                $business->setCardStyle($cardStyle);
            }

            $stampIcon = trim((string) $request->request->get('stampIcon', 'check'));
            if (array_key_exists($stampIcon, BrandThemeService::STAMP_ICONS)) {
                $business->setStampIcon($stampIcon);
            }

            $stampShape = trim((string) $request->request->get('stampShape', 'circle'));
            if (array_key_exists($stampShape, BrandThemeService::STAMP_SHAPES)) {
                $business->setStampShape($stampShape);
            }

            $countryCode = preg_replace('/\D+/', '', (string) $request->request->get('whatsappCountryCode', '52')) ?? '52';
            $business->setWhatsappCountryCode($countryCode !== '' ? substr($countryCode, 0, 6) : '52');

            $whatsappTemplate = trim((string) $request->request->get('whatsappTemplate'));
            $business->setWhatsappTemplate($whatsappTemplate !== '' ? $whatsappTemplate : null);

            if ($request->request->getBoolean('remove_logo')) {
                $this->deleteLocalLogoIfExists($business->getLogoPath());
                $business->setLogoPath(null);
            }

            /** @var UploadedFile|null $logoFile */
            $logoFile = $request->files->get('logoFile');
            if ($logoFile instanceof UploadedFile) {
                if (!$logoFile->isValid()) {
                    return $fail('Error al subir el archivo del logotipo. Verifica que no supere el tamaño permitido.');
                }

                $allowedMimes = [
                    'image/png' => 'png',
                    'image/jpeg' => 'jpg',
                    'image/webp' => 'webp',
                ];
                $mime = $logoFile->getMimeType();
                if (!isset($allowedMimes[$mime])) {
                    return $fail('El logotipo debe ser una imagen PNG, JPG o WEBP.');
                }
                if ($logoFile->getSize() > 2 * 1024 * 1024) {
                    return $fail('El logotipo no debe pesar más de 2 MB.');
                }

                $uploadDir = $this->getParameter('kernel.project_dir') . '/public/uploads/logos';
                if (!is_dir($uploadDir)) {
                    mkdir($uploadDir, 0775, true);
                }

                $newFilename = sprintf('biz-%d-%s.%s', $business->getId(), bin2hex(random_bytes(8)), $allowedMimes[$mime]);
                try {
                    $logoFile->move($uploadDir, $newFilename);
                    $this->deleteLocalLogoIfExists($business->getLogoPath());
                    $business->setLogoPath('/uploads/logos/' . $newFilename);
                } catch (FileException) {
                    return $fail('No pudimos guardar el archivo del logotipo.');
                }
            }

            if ($request->request->getBoolean('remove_cover_image')) {
                $this->deleteLocalCoverImageIfExists($business->getCoverImagePath());
                $business->setCoverImagePath(null);
            }

            /** @var UploadedFile|null $coverImageFile */
            $coverImageFile = $request->files->get('coverImageFile');
            if ($coverImageFile instanceof UploadedFile) {
                if (!$coverImageFile->isValid()) {
                    return $fail('Error al subir la imagen de la franja. Verifica que no supere el tamaño permitido.');
                }

                $allowedMimes = [
                    'image/png' => 'png',
                    'image/jpeg' => 'jpg',
                    'image/webp' => 'webp',
                ];
                $mime = $coverImageFile->getMimeType();
                if (!isset($allowedMimes[$mime])) {
                    return $fail('La imagen de la franja debe ser PNG, JPG o WEBP.');
                }
                if ($coverImageFile->getSize() > 3 * 1024 * 1024) {
                    return $fail('La imagen de la franja no debe pesar más de 3 MB.');
                }

                $uploadDir = $this->getParameter('kernel.project_dir') . '/public/uploads/covers';
                if (!is_dir($uploadDir)) {
                    mkdir($uploadDir, 0775, true);
                }

                $newFilename = sprintf('biz-%d-%s.%s', $business->getId(), bin2hex(random_bytes(8)), $allowedMimes[$mime]);
                try {
                    $coverImageFile->move($uploadDir, $newFilename);
                    $this->deleteLocalCoverImageIfExists($business->getCoverImagePath());
                    $business->setCoverImagePath('/uploads/covers/' . $newFilename);
                } catch (FileException) {
                    return $fail('No pudimos guardar la imagen de la franja.');
                }
            }

            $em->flush();

            if ($isAjax) {
                return $this->json([
                    'ok' => true,
                    'logoPath' => $business->getLogoPath(),
                    'coverImagePath' => $business->getCoverImagePath(),
                ]);
            }

            $this->addFlash('success', 'Personalización guardada. Tus tarjetas y portal ya reflejan el nuevo diseño.');

            return $this->redirectToRoute('app_business_customization');
        }

        return $this->render('business/customization.html.twig', [
            'business' => $business,
            'cardStyles' => BrandThemeService::CARD_STYLES,
            'stampIcons' => BrandThemeService::STAMP_ICONS,
            'stampShapes' => BrandThemeService::STAMP_SHAPES,
            'colorPresets' => BrandThemeService::COLOR_PRESETS,
            'effectiveWhatsappTemplate' => $brandThemeService->resolveEffectiveWhatsappTemplate($business),
        ]);
    }

    /**
     * Historial de movimientos de sellos y canjes (`/dashboard/movimientos`).
     *
     * Soporta tres modos de periodo (`day`, `month`, `all`) combinables con filtro por tipo
     * (`all`, `earn`, `redeem`) y por programa específico. Agrupa los resultados por fecha
     * para mostrar tanto un resumen diario como el listado detallado de transacciones.
     *
     * Rendimiento (2026-12-27): los totales por día y del periodo se calculan en SQL
     * (`findDailySummaryForBusiness`) y solo se cargan como entidades los movimientos de los
     * días de la página actual (7 días). Antes se hidrataban todos los movimientos del periodo
     * (en "Todo" podían ser cientos de miles) para luego mostrar solo una página.
     */
    #[Route('/dashboard/movimientos', name: 'app_business_movements', methods: ['GET'])]
    public function movements(
        Request $request,
        StampTransactionRepository $transactionRepository,
        RewardProgramRepository $programRepository,
    ): Response {
        /** @var Business $business */
        $business = $this->getUser();

        $now = new \DateTimeImmutable();
        $mode = $request->query->getString('mode', 'day');
        if (!in_array($mode, ['day', 'month', 'all'], true)) {
            $mode = 'day';
        }

        $dayParam = $request->query->getString('day', $now->format('Y-m-d'));
        $monthParam = $request->query->getString('month', $now->format('Y-m'));
        $typeParam = $request->query->getString('type', 'all');
        if (!in_array($typeParam, ['all', 'earn', 'redeem'], true)) {
            $typeParam = 'all';
        }
        $programId = max(0, $request->query->getInt('program', 0));
        $search = trim($request->query->getString('q', ''));
        $page = max(1, $request->query->getInt('page', 1));
        $daysPerPage = 7;

        $start = null;
        $end = null;

        if ($mode === 'day') {
            $parsedDay = \DateTimeImmutable::createFromFormat('!Y-m-d', $dayParam);
            if ($parsedDay === false) {
                $parsedDay = $now->setTime(0, 0);
                $dayParam = $parsedDay->format('Y-m-d');
            }
            $start = $parsedDay;
            $end = $parsedDay->modify('+1 day');
        } elseif ($mode === 'month') {
            $parsedMonth = \DateTimeImmutable::createFromFormat('!Y-m', $monthParam);
            if ($parsedMonth === false) {
                $parsedMonth = $now->modify('first day of this month')->setTime(0, 0);
                $monthParam = $parsedMonth->format('Y-m');
            }
            $start = $parsedMonth;
            $end = $parsedMonth->modify('+1 month');
        }

        $typeFilter = $typeParam === 'all' ? null : $typeParam;
        $programFilter = $programId > 0 ? $programId : null;
        $searchFilter = $search !== '' ? $search : null;

        // 1) Totales por día (una fila por día con actividad, más recientes primero).
        $daySummaries = $transactionRepository->findDailySummaryForBusiness(
            $business,
            $start,
            $end,
            $typeFilter,
            $programFilter,
            $searchFilter,
        );

        $summary = [
            'totalMovements' => 0,
            'earnCount' => 0,
            'redeemCount' => 0,
            'stampsAdded' => 0,
            'activeDays' => count($daySummaries),
        ];
        foreach ($daySummaries as $day) {
            $summary['totalMovements'] += $day['totalMovements'];
            $summary['earnCount'] += $day['earnCount'];
            $summary['redeemCount'] += $day['redeemCount'];
            $summary['stampsAdded'] += $day['stampsAdded'];
        }

        // 2) Pagina por día (no por transacción individual) para que cada tarjeta de día
        // en la vista siempre muestre su resumen y movimientos completos, sin cortes a mitad de día.
        $totalDays = count($daySummaries);
        $totalPages = max(1, (int) ceil($totalDays / $daysPerPage));
        if ($page > $totalPages) {
            $page = $totalPages;
        }
        $pageDays = array_slice($daySummaries, ($page - 1) * $daysPerPage, $daysPerPage);

        // 3) Detalle: solo los movimientos de los días de esta página.
        $dailyGroups = [];
        foreach ($pageDays as $day) {
            $date = new \DateTimeImmutable($day['dateKey']);
            $dailyGroups[$day['dateKey']] = $day + [
                'dateLabel' => $date->format('d/m/Y'),
                'items' => [],
            ];
        }

        if ($pageDays !== []) {
            $rangeStart = new \DateTimeImmutable($pageDays[count($pageDays) - 1]['dateKey']);
            $rangeEnd = (new \DateTimeImmutable($pageDays[0]['dateKey']))->modify('+1 day');
            if ($start !== null && $start > $rangeStart) {
                $rangeStart = $start;
            }
            if ($end !== null && $end < $rangeEnd) {
                $rangeEnd = $end;
            }

            $pageTransactions = $transactionRepository->findByBusinessFiltered(
                $business,
                $rangeStart,
                $rangeEnd,
                $typeFilter,
                $programFilter,
                $searchFilter,
            );
            foreach ($pageTransactions as $tx) {
                $dateKey = ($tx->getCreatedAt() ?? $now)->format('Y-m-d');
                if (isset($dailyGroups[$dateKey])) {
                    $dailyGroups[$dateKey]['items'][] = $tx;
                }
            }
        }

        $programs = $programRepository->findBy(['business' => $business], ['title' => 'ASC']);

        return $this->render('business/movements.html.twig', [
            'business' => $business,
            'programs' => $programs,
            'dailyGroups' => array_values($dailyGroups),
            'filters' => [
                'mode' => $mode,
                'day' => $dayParam,
                'month' => $monthParam,
                'type' => $typeParam,
                'program' => $programId,
                'q' => $search,
            ],
            'pagination' => [
                'page' => $page,
                'totalPages' => $totalPages,
            ],
            'summary' => $summary,
        ]);
    }

    /**
     * Módulo de reactivación de clientes inactivos (`/dashboard/inactivos`).
     *
     * - GET: lista las tarjetas con al menos `$days` días (1..365, por defecto 30) sin actividad,
     *   con enlace directo `wa.me` y vista previa del mensaje personalizado. Paginado en el
     *   servidor (`INACTIVE_PER_PAGE`, más inactivos primero): el filtro y el orden se resuelven
     *   en SQL y solo se hidratan las tarjetas de la página visible.
     * - POST: guarda cambios rápidos en el código de país y la plantilla de WhatsApp del negocio.
     */
    #[Route('/dashboard/inactivos', name: 'app_business_inactive', methods: ['GET', 'POST'])]
    public function inactiveCustomers(
        Request $request,
        LoyaltyCardRepository $cardRepository,
        RewardProgramRepository $programRepository,
        BrandThemeService $brandThemeService,
        EntityManagerInterface $em,
    ): Response {
        /** @var Business $business */
        $business = $this->getUser();

        $days = $request->query->getInt('days', 30);
        $days = max(1, min(365, $days));
        $programId = max(0, $request->query->getInt('program', 0));
        $page = max(1, $request->query->getInt('page', 1));

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('whatsapp_template', (string) $request->request->get('_token'))) {
                $this->addFlash('error', 'Token de seguridad inválido.');

                return $this->redirectToRoute('app_business_inactive', [
                    'days' => $days,
                    'program' => $programId,
                ]);
            }

            $template = trim((string) $request->request->get('whatsappTemplate'));
            $business->setWhatsappTemplate($template !== '' ? $template : null);

            $countryCode = preg_replace('/\D+/', '', (string) $request->request->get('whatsappCountryCode', '52')) ?? '52';
            $business->setWhatsappCountryCode($countryCode !== '' ? substr($countryCode, 0, 6) : '52');

            $em->flush();
            $this->addFlash('success', 'Mensaje predefinido de WhatsApp actualizado.');

            return $this->redirectToRoute('app_business_inactive', [
                'days' => $days,
                'program' => $programId,
            ]);
        }

        $programFilter = $programId > 0 ? $programId : null;
        $perPage = self::INACTIVE_PER_PAGE;
        $total = $cardRepository->countInactiveForBusiness($business, $days, $programFilter);
        $totalPages = max(1, (int) ceil($total / $perPage));
        $page = min($page, $totalPages);
        $inactiveRows = $cardRepository->findInactivePageForBusiness($business, $days, $programFilter, $page, $perPage);

        $entries = [];
        foreach ($inactiveRows as $row) {
            /** @var LoyaltyCard $card */
            $card = $row['card'];
            $whatsapp = $brandThemeService->buildWhatsappPayload($business, $card);
            $entries[] = [
                'card' => $card,
                'lastUsedAt' => $row['lastUsedAt'],
                'daysInactive' => $row['daysInactive'],
                'whatsapp' => $whatsapp,
                'previewMessage' => $brandThemeService->formatWhatsappMessage($business, $card),
            ];
        }

        $programs = $programRepository->findBy(['business' => $business], ['title' => 'ASC']);

        return $this->render('business/inactive_customers.html.twig', [
            'business' => $business,
            'entries' => $entries,
            'programs' => $programs,
            'days' => $days,
            'programId' => $programId,
            'pagination' => [
                'page' => $page,
                'totalPages' => $totalPages,
                'total' => $total,
                'perPage' => $perPage,
            ],
            'effectiveTemplate' => $brandThemeService->resolveEffectiveWhatsappTemplate($business),
        ]);
    }

    /**
     * Registra vía AJAX (fetch `keepalive`) la fecha en que el negocio hizo clic en
     * "Enviar WhatsApp" para un cliente inactivo, evitando enviarle mensajes duplicados.
     */
    #[Route('/dashboard/card/{id}/whatsapp-sent', name: 'app_business_card_whatsapp_sent', methods: ['POST'])]
    public function markWhatsappSent(
        LoyaltyCard $card,
        Request $request,
        EntityManagerInterface $em,
    ): JsonResponse {
        if ($card->getBusiness() !== $this->getUser()) {
            return $this->json(['ok' => false, 'error' => 'Acceso denegado'], Response::HTTP_FORBIDDEN);
        }

        if (!$this->isCsrfTokenValid('whatsapp_sent_' . $card->getId(), (string) $request->request->get('_token'))) {
            return $this->json(['ok' => false, 'error' => 'CSRF inválido'], Response::HTTP_BAD_REQUEST);
        }

        $now = new \DateTimeImmutable();
        $card->setLastWhatsappSentAt($now);
        $em->flush();

        return $this->json([
            'ok' => true,
            'sentAt' => $now->format('d/m/Y'),
        ]);
    }

    /**
     * Escáner y verificador de tarjetas de clientes (`/dashboard/escanear`).
     *
     * Acepta un código QR completo (`/tarjeta/{cardToken}?r={rewardToken}`), un token hexadecimal
     * directo, un correo electrónico o un teléfono. Valida que la tarjeta y el cliente pertenezcan
     * estrictamente al negocio autenticado y calcula el estado resultante (`not_found`,
     * `reward_ready`, `already_claimed`, `daily_limit` o `can_stamp`).
     *
     * Por correo o teléfono, si el cliente tiene varias tarjetas en el negocio (una por
     * programa) el estado es `choose_card` y la vista lista `cardChoices` para elegir.
     */
    #[Route('/dashboard/escanear', name: 'app_business_scan', methods: ['GET'])]
    public function scan(
        Request $request,
        LoyaltyCardRepository $cardRepository,
        StampTransactionRepository $transactionRepository,
        EntityManagerInterface $em,
    ): Response {
        /** @var Business $business */
        $business = $this->getUser();

        $rawCode = trim((string) $request->query->get('code', ''));
        $scannedRewardToken = trim((string) $request->query->get('r', ''));
        $card = null;
        /** @var list<LoyaltyCard> $cardChoices varias tarjetas del mismo cliente (búsqueda por correo/teléfono) */
        $cardChoices = [];
        $scanStatus = null;
        $stampedToday = false;

        if ($rawCode !== '') {
            $parsed = $this->extractCardAndRewardFromInput($rawCode);
            $lookupToken = $parsed['cardToken'];
            if ($scannedRewardToken === '' && $parsed['rewardToken'] !== '') {
                $scannedRewardToken = $parsed['rewardToken'];
            }

            if ($lookupToken !== '') {
                $candidate = $cardRepository->findOneBy(['cardToken' => $lookupToken]);
                if ($candidate && $candidate->getBusiness() === $business) {
                    $card = $candidate;
                }
            }

            if (!$card) {
                // Correo o teléfono: el cliente puede tener una tarjeta por programa. Con una sola
                // se abre directo; con varias se muestra la lista para elegir cuál sellar/canjear
                // (cada opción vuelve a este escáner con el token exacto de esa tarjeta).
                $matches = $cardRepository->findByBusinessAndCustomerIdentifier($business, $rawCode);
                if (count($matches) === 1) {
                    $card = $matches[0];
                } elseif (count($matches) > 1) {
                    $cardChoices = $matches;
                }
            }

            if ($cardChoices !== []) {
                $scanStatus = [
                    'type' => 'choose_card',
                    'title' => 'Este cliente tiene varias tarjetas',
                    'message' => sprintf(
                        'Encontramos %d tarjetas de %s en tu negocio. Elige la que quieres sellar o canjear.',
                        count($cardChoices),
                        (string) $cardChoices[0]->getCustomer()?->getName(),
                    ),
                ];
            } elseif (!$card) {
                $scanStatus = [
                    'type' => 'not_found',
                    'title' => 'Tarjeta no encontrada',
                    'message' => 'El código escaneado no corresponde a ninguna tarjeta activa de tu negocio.',
                ];
            } else {
                $program = $card->getProgram();
                $required = max(1, $program?->getRequiredStamps() ?? 1);
                $current = $card->getCurrentStamps() ?? 0;

                if ($current >= $required && ($card->getRewardToken() === null || $card->getStatus() !== 'reward_ready')) {
                    $card->setStatus('reward_ready');
                    if ($card->getRewardToken() === null) {
                        $card->setRewardToken(bin2hex(random_bytes(16)));
                    }
                    $em->flush();
                }

                $stampedToday = $program !== null
                    && $program->isOneStampPerDay()
                    && $transactionRepository->hasEarnedStampToday($card, new \DateTimeImmutable());

                if ($scannedRewardToken !== '') {
                    $validReward = $current >= $required
                        && $card->getStatus() === 'reward_ready'
                        && $card->getRewardToken() !== null
                        && hash_equals($card->getRewardToken(), $scannedRewardToken);

                    if ($validReward) {
                        $scanStatus = [
                            'type' => 'reward_ready',
                            'title' => '¡Premio listo para cobrar!',
                            'message' => 'El cliente completó todos sus sellos. Puedes cobrar su recompensa una sola vez.',
                        ];
                    } else {
                        $scanStatus = [
                            'type' => 'already_claimed',
                            'title' => 'Premio ya cobrado o código inválido',
                            'message' => 'Este código de recompensa ya fue canjeado anteriormente y no se puede volver a cobrar.',
                        ];
                    }
                } elseif ($current >= $required) {
                    $scanStatus = [
                        'type' => 'reward_ready',
                        'title' => 'Tarjeta completa (sellos al máximo)',
                        'message' => 'El cliente ya tiene todos los sellos necesarios. No se pueden sumar más sellos; canjea el premio.',
                    ];
                } elseif ($stampedToday) {
                    $scanStatus = [
                        'type' => 'daily_limit',
                        'title' => 'Límite diario alcanzado (1 sello/día)',
                        'message' => 'Este programa solo permite 1 sello por día y el cliente ya recibió el suyo hoy.',
                    ];
                } else {
                    $scanStatus = [
                        'type' => 'can_stamp',
                        'title' => 'Tarjeta válida',
                        'message' => sprintf('Actualmente tiene %d de %d sellos. Puedes sumar +1 sello.', $current, $required),
                    ];
                }
            }
        }

        return $this->render('business/scan.html.twig', [
            'business' => $business,
            'rawCode' => $rawCode,
            'card' => $card,
            'cardChoices' => $cardChoices,
            'scannedRewardToken' => $scannedRewardToken,
            'scanStatus' => $scanStatus,
            'stampedToday' => $stampedToday,
        ]);
    }

    /**
     * Agrega +1 sello a una tarjeta de lealtad del negocio autenticado.
     *
     * Seguridad y consistencia:
     * - Verifica propiedad de la tarjeta y token CSRF (`card_action_{id}`).
     * - Ejecuta toda la operación dentro de una transacción con bloqueo pesimista
     *   (`LockMode::PESSIMISTIC_WRITE`) para impedir condiciones de carrera o doble clic.
     * - Impide superar la meta (`requiredStamps`) y valida la regla `oneStampPerDay`.
     * - Si el sello completa la meta, marca `status = 'reward_ready'` y emite un `rewardToken` único.
     * - Registra la auditoría correspondiente en `StampTransaction` (`type = 'earn'`, `delta = +1`).
     */
    #[Route('/dashboard/card/{id}/stamp', name: 'app_business_card_stamp', methods: ['POST'])]
    public function addStamp(
        LoyaltyCard $card,
        Request $request,
        EntityManagerInterface $em,
    ): Response {
        if ($card->getBusiness() !== $this->getUser()) {
            throw $this->createAccessDeniedException();
        }

        $redirectUrl = $this->resolveSafeRedirect($request->request->get('redirect_to'));

        if (!$this->isCsrfTokenValid('card_action_' . $card->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'Token de seguridad inválido.');

            return $redirectUrl ? $this->redirect($redirectUrl) : $this->redirectToRoute('app_business_dashboard');
        }

        $cardId = $card->getId();
        $result = $em->wrapInTransaction(static function (EntityManagerInterface $txEm) use ($cardId): array {
            /** @var LoyaltyCard|null $lockedCard */
            $lockedCard = $txEm->find(LoyaltyCard::class, $cardId, LockMode::PESSIMISTIC_WRITE);
            if (!$lockedCard) {
                return ['ok' => false, 'message' => 'Tarjeta no encontrada.'];
            }

            $required = max(1, $lockedCard->getProgram()?->getRequiredStamps() ?? 1);
            $current = $lockedCard->getCurrentStamps() ?? 0;

            if ($current >= $required) {
                if ($lockedCard->getStatus() !== 'reward_ready') {
                    $lockedCard->setStatus('reward_ready');
                }
                if ($lockedCard->getRewardToken() === null) {
                    $lockedCard->setRewardToken(bin2hex(random_bytes(16)));
                }

                return [
                    'ok' => false,
                    'message' => sprintf(
                        'La tarjeta ya tiene todos los sellos (%d/%d). Canjea el premio antes de agregar más sellos.',
                        $current,
                        $required,
                    ),
                ];
            }

            $now = new \DateTimeImmutable();
            $program = $lockedCard->getProgram();
            if ($program !== null && $program->isOneStampPerDay()) {
                $todayStart = $now->setTime(0, 0, 0);
                $tomorrowStart = $todayStart->modify('+1 day');
                $todayEarnCount = (int) $txEm->createQuery(
                    'SELECT COUNT(s.id) FROM App\Entity\StampTransaction s WHERE s.loyaltyCard = :card AND s.type = :type AND s.createdAt >= :start AND s.createdAt < :end'
                )
                    ->setParameter('card', $lockedCard)
                    ->setParameter('type', 'earn')
                    ->setParameter('start', $todayStart)
                    ->setParameter('end', $tomorrowStart)
                    ->getSingleScalarResult();

                if ($todayEarnCount > 0) {
                    return [
                        'ok' => false,
                        'message' => 'Este programa solo permite 1 sello por día. El cliente ya recibió su sello el día de hoy.',
                    ];
                }
            }

            $newStamps = min($required, $current + 1);
            $lockedCard->setCurrentStamps($newStamps);
            $lockedCard->setLastActivityAt($now);

            if ($newStamps >= $required) {
                $lockedCard->setStatus('reward_ready');
                if ($lockedCard->getRewardToken() === null) {
                    $lockedCard->setRewardToken(bin2hex(random_bytes(16)));
                }
            } else {
                $lockedCard->setStatus('active');
            }

            $transaction = new StampTransaction();
            $transaction->setLoyaltyCard($lockedCard);
            $transaction->setStampsDelta(1);
            $transaction->setType('earn');
            $transaction->setNote($newStamps >= $required ? 'Sello agregado (meta completada)' : 'Sello agregado desde el panel');
            $transaction->setCreatedAt($now);

            $txEm->persist($transaction);

            return [
                'ok' => true,
                'message' => sprintf(
                    'Se agregó 1 sello a %s (%d/%d).',
                    $lockedCard->getCustomer()?->getName() ?? 'la tarjeta',
                    $newStamps,
                    $required,
                ),
            ];
        });

        $this->addFlash($result['ok'] ? 'success' : 'error', $result['message']);

        return $redirectUrl ? $this->redirect($redirectUrl) : $this->redirectToRoute('app_business_dashboard');
    }

    /**
     * Genera un código aleatorio de 6 dígitos con validez de 5 minutos para autorizar el
     * canje de una tarjeta completa, y construye el enlace `wa.me` con el mensaje
     * predeterminado dirigido al WhatsApp registrado del cliente.
     *
     * Límite anti-abuso: máximo 5 códigos por tarjeta cada 15 minutos (limitador
     * `redeem_code_generation`, clave `card_{id}`); al excederlo responde `429` en JSON o un
     * flash de error. Cada código nuevo reinicia el contador de intentos fallidos.
     */
    #[Route('/dashboard/card/{id}/redeem-code', name: 'app_business_card_redeem_code', methods: ['POST'])]
    public function generateRedeemCode(
        LoyaltyCard $card,
        Request $request,
        EntityManagerInterface $em,
        BrandThemeService $brandThemeService,
        RateLimiterFactory $redeemCodeGenerationLimiter,
    ): Response {
        $isJson = $request->isXmlHttpRequest()
            || str_contains((string) $request->headers->get('Accept', ''), 'application/json');

        /** @var Business $business */
        $business = $this->getUser();

        if ($card->getBusiness() !== $business) {
            if ($isJson) {
                return $this->json(['ok' => false, 'error' => 'Acceso denegado.'], Response::HTTP_FORBIDDEN);
            }
            throw $this->createAccessDeniedException();
        }

        $redirectUrl = $this->resolveSafeRedirect($request->request->get('redirect_to'));

        if (!$this->isCsrfTokenValid('card_action_' . $card->getId(), (string) $request->request->get('_token'))) {
            if ($isJson) {
                return $this->json(['ok' => false, 'error' => 'Token de seguridad inválido.'], Response::HTTP_BAD_REQUEST);
            }
            $this->addFlash('error', 'Token de seguridad inválido.');

            return $redirectUrl ? $this->redirect($redirectUrl) : $this->redirectToRoute('app_business_dashboard');
        }

        $cardId = $card->getId();
        $ttlSeconds = self::REDEEM_CODE_TTL_SECONDS;

        if (!$redeemCodeGenerationLimiter->create('card_' . $cardId)->consume(1)->isAccepted()) {
            $message = 'Generaste demasiados códigos para esta tarjeta. Espera unos minutos antes de generar otro.';
            if ($isJson) {
                return $this->json(['ok' => false, 'error' => $message], Response::HTTP_TOO_MANY_REQUESTS);
            }
            $this->addFlash('error', $message);

            return $redirectUrl ? $this->redirect($redirectUrl) : $this->redirectToRoute('app_business_dashboard');
        }

        $result = $em->wrapInTransaction(static function (EntityManagerInterface $txEm) use ($cardId, $ttlSeconds, $business, $brandThemeService): array {
            /** @var LoyaltyCard|null $lockedCard */
            $lockedCard = $txEm->find(LoyaltyCard::class, $cardId, LockMode::PESSIMISTIC_WRITE);
            if (!$lockedCard) {
                return ['ok' => false, 'message' => 'Tarjeta no encontrada.'];
            }

            $required = max(1, $lockedCard->getProgram()?->getRequiredStamps() ?? 1);
            $current = $lockedCard->getCurrentStamps() ?? 0;

            if ($current < $required) {
                return [
                    'ok' => false,
                    'message' => 'La tarjeta aún no completa los sellos necesarios para canjear el premio.',
                ];
            }

            if ($lockedCard->getStatus() !== 'reward_ready') {
                $lockedCard->setStatus('reward_ready');
            }
            if ($lockedCard->getRewardToken() === null) {
                $lockedCard->setRewardToken(bin2hex(random_bytes(16)));
            }

            $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
            $now = new \DateTimeImmutable();
            $expiresAt = $now->modify('+' . $ttlSeconds . ' seconds');

            $lockedCard->setRedeemCode($code);
            $lockedCard->setRedeemCodeExpiresAt($expiresAt);
            $lockedCard->resetRedeemCodeAttempts();

            $whatsapp = $brandThemeService->buildRedeemCodeWhatsappPayload($business, $lockedCard, $code);

            return [
                'ok' => true,
                'expiresAt' => $expiresAt,
                'whatsapp' => $whatsapp,
                'rewardToken' => $lockedCard->getRewardToken(),
            ];
        });

        if (!$result['ok']) {
            if ($isJson) {
                return $this->json(['ok' => false, 'error' => $result['message']], Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $this->addFlash('error', $result['message']);

            return $redirectUrl ? $this->redirect($redirectUrl) : $this->redirectToRoute('app_business_dashboard');
        }

        if ($isJson) {
            /** @var \DateTimeImmutable $expiresAt */
            $expiresAt = $result['expiresAt'];
            $whatsapp = $result['whatsapp'];

            return $this->json([
                'ok' => true,
                'cardId' => $card->getId(),
                'rewardToken' => $result['rewardToken'],
                'expiresAt' => $expiresAt->format(\DateTimeInterface::ATOM),
                'expiresAtTimestamp' => $expiresAt->getTimestamp(),
                'expiresAtLabel' => $expiresAt->format('H:i'),
                'ttlSeconds' => $ttlSeconds,
                'hasValidPhone' => $whatsapp !== null,
                'whatsappUrl' => $whatsapp['url'] ?? null,
                'whatsappPhone' => $whatsapp['phone'] ?? null,
                'whatsappMessage' => $whatsapp['message'] ?? null,
            ]);
        }

        $this->addFlash('success', 'Código de verificación generado (válido por 5 minutos). Envíalo por WhatsApp al cliente y captúralo para completar el canje.');

        return $redirectUrl ? $this->redirect($redirectUrl) : $this->redirectToRoute('app_business_dashboard');
    }

    /**
     * Canjea la recompensa de una tarjeta completa e invalida inmediatamente su código de premio.
     *
     * Medidas anti-fraude:
     * - Bloqueo pesimista (`LockMode::PESSIMISTIC_WRITE`) dentro de transacción SQL.
     * - Comparación en tiempo constante (`hash_equals`) del `reward_token` enviado contra el activo.
     * - Validación obligatoria del código aleatorio de 6 dígitos enviado por WhatsApp al cliente,
     *   verificando que coincida y que no haya superado su ventana de 5 minutos.
     * - Máximo `REDEEM_CODE_MAX_ATTEMPTS` (5) códigos incorrectos: al llegar al límite el código
     *   se invalida y el negocio debe generar y enviar uno nuevo (impide adivinarlo por fuerza bruta).
     * - Al canjear: reinicia `currentStamps = 0`, suma 1 a `redeemedCount`, limpia `rewardToken`
     *   y `redeemCode`/`redeemCodeExpiresAt`, vuelve `status = 'active'`, actualiza fechas y
     *   registra `StampTransaction` (`type = 'redeem'`).
     */
    #[Route('/dashboard/card/{id}/redeem', name: 'app_business_card_redeem', methods: ['POST'])]
    public function redeemCard(
        LoyaltyCard $card,
        Request $request,
        EntityManagerInterface $em,
    ): Response {
        if ($card->getBusiness() !== $this->getUser()) {
            throw $this->createAccessDeniedException();
        }

        $redirectUrl = $this->resolveSafeRedirect($request->request->get('redirect_to'));

        if (!$this->isCsrfTokenValid('card_action_' . $card->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'Token de seguridad inválido.');

            return $redirectUrl ? $this->redirect($redirectUrl) : $this->redirectToRoute('app_business_dashboard');
        }

        $submittedRewardToken = trim((string) $request->request->get('reward_token', ''));
        $submittedRedeemCode = preg_replace('/\s+/', '', (string) $request->request->get('redeem_code', '')) ?? '';
        $cardId = $card->getId();

        $result = $em->wrapInTransaction(static function (EntityManagerInterface $txEm) use ($cardId, $submittedRewardToken, $submittedRedeemCode): array {
            /** @var LoyaltyCard|null $lockedCard */
            $lockedCard = $txEm->find(LoyaltyCard::class, $cardId, LockMode::PESSIMISTIC_WRITE);
            if (!$lockedCard) {
                return ['ok' => false, 'message' => 'Tarjeta no encontrada.'];
            }

            $required = max(1, $lockedCard->getProgram()?->getRequiredStamps() ?? 1);
            $current = $lockedCard->getCurrentStamps() ?? 0;
            $expectedRewardToken = $lockedCard->getRewardToken();

            if ($current < $required || $lockedCard->getStatus() !== 'reward_ready' || $expectedRewardToken === null) {
                return [
                    'ok' => false,
                    'message' => 'Este premio ya fue cobrado o la tarjeta aún no completa los sellos necesarios.',
                ];
            }

            if ($submittedRewardToken === '' || !hash_equals($expectedRewardToken, $submittedRewardToken)) {
                return [
                    'ok' => false,
                    'message' => 'Este código de recompensa ya fue utilizado y no se puede volver a cobrar.',
                ];
            }

            $now = new \DateTimeImmutable();
            $expectedRedeemCode = $lockedCard->getRedeemCode();
            $redeemCodeExpiresAt = $lockedCard->getRedeemCodeExpiresAt();

            if ($expectedRedeemCode === null || $redeemCodeExpiresAt === null) {
                return [
                    'ok' => false,
                    'message' => 'Primero genera el código aleatorio y envíalo al WhatsApp del cliente para confirmar el canje.',
                ];
            }

            if ($redeemCodeExpiresAt <= $now) {
                $lockedCard->clearRedeemCode();

                return [
                    'ok' => false,
                    'message' => 'El código de verificación expiró (validez de 5 minutos). Genera un nuevo código y envíalo por WhatsApp.',
                ];
            }

            if ($submittedRedeemCode === '' || !hash_equals($expectedRedeemCode, $submittedRedeemCode)) {
                // Cada fallo cuenta; al llegar al máximo el código se invalida (la transacción
                // se confirma igual, así que el contador y la invalidación persisten).
                $attempts = $lockedCard->registerFailedRedeemAttempt();
                if ($attempts >= self::REDEEM_CODE_MAX_ATTEMPTS) {
                    $lockedCard->clearRedeemCode();

                    return [
                        'ok' => false,
                        'message' => sprintf('Código incorrecto %d veces: el código quedó invalidado. Genera uno nuevo y envíalo por WhatsApp.', self::REDEEM_CODE_MAX_ATTEMPTS),
                    ];
                }

                return [
                    'ok' => false,
                    'message' => sprintf(
                        'Código de verificación incorrecto. Confirma el código que recibió el cliente en su WhatsApp (te quedan %d intento(s)).',
                        self::REDEEM_CODE_MAX_ATTEMPTS - $attempts,
                    ),
                ];
            }

            $lockedCard->setCurrentStamps(0);
            $lockedCard->setRedeemedCount(($lockedCard->getRedeemedCount() ?? 0) + 1);
            $lockedCard->setStatus('active');
            $lockedCard->setRewardToken(null);
            $lockedCard->clearRedeemCode();
            $lockedCard->setLastRedeemedAt($now);
            $lockedCard->setLastActivityAt($now);

            $transaction = new StampTransaction();
            $transaction->setLoyaltyCard($lockedCard);
            $transaction->setStampsDelta(-$required);
            $transaction->setType('redeem');
            $transaction->setNote('Recompensa canjeada (código WhatsApp verificado)');
            $transaction->setCreatedAt($now);

            $txEm->persist($transaction);

            return [
                'ok' => true,
                'message' => sprintf(
                    'Premio canjeado para %s. El código quedó invalidado y la tarjeta inició un nuevo ciclo.',
                    $lockedCard->getCustomer()?->getName() ?? 'el cliente',
                ),
            ];
        });

        $this->addFlash($result['ok'] ? 'success' : 'error', $result['message']);

        return $redirectUrl ? $this->redirect($redirectUrl) : $this->redirectToRoute('app_business_dashboard');
    }

    /**
     * Extrae `cardToken` y opcionalmente `rewardToken` (`?r=...`) desde una URL escaneada
     * o desde un token hexadecimal ingresado manualmente.
     *
     * @return array{cardToken: string, rewardToken: string}
     */
    private function extractCardAndRewardFromInput(string $raw): array
    {
        $cardToken = '';
        $rewardToken = '';

        if (str_contains($raw, '/tarjeta/')) {
            $parts = parse_url($raw);
            $path = $parts['path'] ?? '';
            if (preg_match('#/tarjeta/([a-fA-F0-9]+)#', $path, $matches)) {
                $cardToken = $matches[1];
            }
            if (!empty($parts['query'])) {
                parse_str($parts['query'], $query);
                if (isset($query['r']) && is_string($query['r'])) {
                    $rewardToken = trim($query['r']);
                }
            }
        } elseif (preg_match('/^[a-fA-F0-9]{16,64}$/', $raw)) {
            $cardToken = $raw;
        }

        return [
            'cardToken' => $cardToken,
            'rewardToken' => $rewardToken,
        ];
    }

    /**
     * Valida que una URL de redirección post-acción sea una ruta interna relativa
     * (evita vulnerabilidades de Open Redirect rechazando URLs externas o `//...`).
     */
    private function resolveSafeRedirect(mixed $target): ?string
    {
        if (!is_string($target)) {
            return null;
        }
        $target = trim($target);
        if ($target === '' || !str_starts_with($target, '/') || str_starts_with($target, '//')) {
            return null;
        }

        return $target;
    }

    /**
     * Elimina del disco el logotipo anterior del negocio si reside dentro de `/uploads/logos/`.
     * Utiliza `basename()` para evitar ataques de Path Traversal.
     */
    private function deleteLocalLogoIfExists(?string $logoPath): void
    {
        if ($logoPath === null || !str_starts_with($logoPath, '/uploads/logos/')) {
            return;
        }

        $filename = basename($logoPath);
        $fullPath = $this->getParameter('kernel.project_dir') . '/public/uploads/logos/' . $filename;
        if (is_file($fullPath)) {
            @unlink($fullPath);
        }
    }

    /**
     * Elimina del disco la imagen de portada anterior del negocio si reside dentro de
     * `/uploads/covers/`. Mismo patrón que `deleteLocalLogoIfExists()` (`basename()` evita
     * Path Traversal).
     */
    private function deleteLocalCoverImageIfExists(?string $coverImagePath): void
    {
        if ($coverImagePath === null || !str_starts_with($coverImagePath, '/uploads/covers/')) {
            return;
        }

        $filename = basename($coverImagePath);
        $fullPath = $this->getParameter('kernel.project_dir') . '/public/uploads/covers/' . $filename;
        if (is_file($fullPath)) {
            @unlink($fullPath);
        }
    }
}
