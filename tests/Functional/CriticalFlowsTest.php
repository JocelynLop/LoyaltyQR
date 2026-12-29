<?php

namespace App\Tests\Functional;

use App\Entity\Business;
use App\Entity\Customer;
use App\Entity\LoyaltyCard;
use App\Entity\RewardProgram;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Pruebas funcionales de los flujos críticos de LoyaltyQR, ejecutadas contra una base
 * de datos dedicada (`loyalty_qr_test`, ver `config/packages/doctrine.yaml` `when@test`),
 * nunca la de desarrollo. Cada prueba limpia las tablas relevantes en `setUp()` para
 * quedar aislada y poder re-ejecutarse de forma determinista.
 *
 * Cubre: registro de negocio, creación de programa, registro/login de cliente,
 * la regla "1 sello por día", el bloqueo de doble canje con un `rewardToken` obsoleto
 * y el aislamiento de datos entre negocios distintos.
 */
class CriticalFlowsTest extends WebTestCase
{
    private \Symfony\Bundle\FrameworkBundle\KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);

        $conn = $this->em->getConnection();
        $conn->executeStatement('SET FOREIGN_KEY_CHECKS=0');
        foreach (['stamp_transaction', 'loyalty_card', 'reward_program', 'customer', 'business'] as $table) {
            $conn->executeStatement("TRUNCATE TABLE {$table}");
        }
        $conn->executeStatement('SET FOREIGN_KEY_CHECKS=1');

        // El limitador de intentos de login de cliente usa caché en disco por IP y, al ser
        // todas las peticiones de prueba de la misma IP, su estado persistiría entre pruebas
        // (y entre ejecuciones) si no se limpia aquí.
        static::getContainer()->get('cache.rate_limiter')->clear();
    }

    public function testPublicRegistrationIsClosedAndCreatesNoBusiness(): void
    {
        // Desde la fase de panel admin, `/register` ya no da de alta negocios: solo el
        // administrador lo hace desde `/admin` (ver `AdminPanelTest`). La ruta se
        // conserva para no dejar un 404, pero redirige sin persistir nada.
        $this->client->request('GET', '/register');

        $this->assertResponseRedirects('/login');
        $this->client->followRedirect();
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString(
            'El registro de negocios ahora lo gestiona el administrador',
            (string) $this->client->getResponse()->getContent(),
        );

        $business = $this->em->getRepository(Business::class)->findOneBy(['email' => 'registro@example.com']);
        $this->assertNull($business, 'La ruta /register ya no debe crear ningún negocio.');
    }

    public function testProgramCreationPersistsConfiguredProgram(): void
    {
        $business = $this->createBusiness('programas@example.com', 'password123');
        $this->client->loginUser($business);

        $crawler = $this->client->request('GET', '/program/new');
        $this->assertResponseIsSuccessful();

        $form = $crawler->selectButton('Guardar programa')->form([
            'title' => 'Café Frecuente',
            'rewardDescription' => '1 café americano gratis',
            'requiredStamps' => '5',
            'stampRule' => 'one_per_day',
        ]);
        $this->client->submit($form);

        $this->assertResponseRedirects('/dashboard');

        $program = $this->em->getRepository(RewardProgram::class)->findOneBy(['business' => $business, 'title' => 'Café Frecuente']);
        $this->assertNotNull($program);
        $this->assertSame(5, $program->getRequiredStamps());
        $this->assertTrue($program->isOneStampPerDay());
        $this->assertTrue($program->isActive());
    }

    public function testCustomerCanRegisterAndIsRecognizedAutomaticallyAfterward(): void
    {
        $business = $this->createBusiness('negocio@example.com', 'password123');
        $program = $this->createProgram($business, requiredStamps: 3);

        $crawler = $this->client->request('GET', '/p/' . $program->getQrToken());
        $this->assertResponseIsSuccessful();

        // Desde F3 no hay contraseña: el registro solo pide nombre y WhatsApp (el correo
        // es opcional según la configuración del negocio) y autentica de inmediato con
        // una cookie de "dispositivo recordado".
        $form = $crawler->selectButton('Obtener mi tarjeta')->form();
        $form['name'] = 'Cliente Automatizado';
        $form['phone'] = '5511112222';
        $this->client->submit($form);

        $this->assertResponseRedirects();
        $this->client->followRedirect();
        $this->assertResponseIsSuccessful();

        $customer = $this->em->getRepository(Customer::class)->findOneBy(['phone' => '5511112222']);
        $this->assertNotNull($customer, 'El cliente debe quedar persistido tras registrarse desde el QR.');

        $card = $this->em->getRepository(LoyaltyCard::class)->findOneBy(['customer' => $customer, 'program' => $program]);
        $this->assertNotNull($card, 'Debe emitirse una tarjeta para el programa escaneado.');

        // Sin cerrar sesión (misma cookie de dispositivo recordado): el portal del negocio
        // debe reconocerlo solo, sin pedir ningún dato de nuevo.
        $this->client->request('GET', '/negocio/' . $business->getId() . '/cliente');
        $this->assertResponseIsSuccessful();
        $content = (string) $this->client->getResponse()->getContent();
        $this->assertStringNotContainsString('Necesitas iniciar sesión', $content);
        $this->assertStringContainsString($business->getBusinessName(), $content);

        // Y volver a escanear el mismo QR del programa tampoco debe mostrar el formulario:
        // debe abrir la tarjeta ya emitida directamente.
        $this->client->request('GET', '/p/' . $program->getQrToken());
        $this->assertResponseRedirects();
        $this->client->followRedirect();
        $this->assertStringContainsString('Cliente Automatizado', (string) $this->client->getResponse()->getContent());
    }

    public function testOneStampPerDayRuleBlocksSecondStampSameDay(): void
    {
        $business = $this->createBusiness('regla@example.com', 'password123');
        $program = $this->createProgram($business, requiredStamps: 5, oneStampPerDay: true);
        $card = $this->createCardWithCustomer($business, $program, 'regla-cliente@example.com');
        $this->client->loginUser($business);

        $this->stampCard($card);
        $card = $this->reloadCard($card->getId());
        $this->assertSame(1, $card->getCurrentStamps(), 'El primer sello del día debe aplicarse.');

        $this->stampCard($card, followRedirect: true);
        $card = $this->reloadCard($card->getId());
        $this->assertSame(
            1,
            $card->getCurrentStamps(),
            'La regla "1 sello por día" debe impedir un segundo sello el mismo día.',
        );
        $this->assertStringContainsString(
            '1 sello por día',
            (string) $this->client->getResponse()->getContent(),
            'El panel debe mostrar el mensaje de error explicando el límite diario.',
        );
    }

    public function testRedeemRequiresValidFiveMinuteWhatsappCodeAndBlocksSecondAttempt(): void
    {
        $business = $this->createBusiness('canje@example.com', 'password123');
        $program = $this->createProgram($business, requiredStamps: 1);
        $card = $this->createCardWithCustomer($business, $program, 'canje-cliente@example.com');
        $this->client->loginUser($business);

        // Un sello completa la meta (requiredStamps = 1) y genera el rewardToken.
        $this->stampCard($card);
        $card = $this->reloadCard($card->getId());
        $this->assertSame('reward_ready', $card->getStatus());
        $rewardToken = $card->getRewardToken();
        $this->assertNotNull($rewardToken);

        // Sin generar código de verificación por WhatsApp debe rechazarse.
        $this->redeemCard($card, $rewardToken, '');
        $card = $this->reloadCard($card->getId());
        $this->assertSame(0, $card->getRedeemedCount(), 'No debe permitir canje sin código generado.');

        // Genera código aleatorio (válido 5 minutos) y devuelve enlace wa.me con mensaje predeterminado.
        $json = $this->generateRedeemCode($card);
        $this->assertTrue($json['ok']);
        $this->assertSame(300, $json['ttlSeconds']);
        $this->assertTrue($json['hasValidPhone']);
        $this->assertStringStartsWith('https://wa.me/', $json['whatsappUrl']);

        $card = $this->reloadCard($card->getId());
        $validCode = $card->getRedeemCode();
        $this->assertNotNull($validCode);
        $this->assertMatchesRegularExpression('/^\d{6}$/', $validCode);
        $this->assertStringContainsString($validCode, (string) $json['whatsappMessage']);
        $this->assertTrue($card->hasActiveRedeemCode());

        // Código incorrecto debe rechazarse sin consumir el código válido.
        $this->redeemCard($card, $rewardToken, '000000' === $validCode ? '999999' : '000000');
        $card = $this->reloadCard($card->getId());
        $this->assertSame(0, $card->getRedeemedCount(), 'Un código incorrecto no debe completar el canje.');

        // Simular expiración (> 5 minutos): debe rechazarse e invalidarse.
        $freshEm = static::getContainer()->get(EntityManagerInterface::class);
        $cardToExpire = $freshEm->getRepository(LoyaltyCard::class)->find($card->getId());
        $cardToExpire->setRedeemCodeExpiresAt(new \DateTimeImmutable('-1 second'));
        $freshEm->flush();

        $this->redeemCard($card, $rewardToken, $validCode);
        $card = $this->reloadCard($card->getId());
        $this->assertSame(0, $card->getRedeemedCount(), 'Un código expirado (> 5 minutos) debe rechazarse.');
        $this->assertNull($card->getRedeemCode(), 'Al detectar expiración debe limpiarse el código vencido.');

        // Generar un código fresco y canjear con éxito.
        $this->generateRedeemCode($card);
        $card = $this->reloadCard($card->getId());
        $freshCode = $card->getRedeemCode();
        $this->assertNotNull($freshCode);

        $this->redeemCard($card, $rewardToken, $freshCode);
        $card = $this->reloadCard($card->getId());
        $this->assertSame(0, $card->getCurrentStamps());
        $this->assertSame(1, $card->getRedeemedCount());
        $this->assertNull($card->getRewardToken(), 'El rewardToken debe invalidarse inmediatamente tras canjear.');
        $this->assertNull($card->getRedeemCode(), 'El código de WhatsApp debe invalidarse inmediatamente tras canjear.');

        // Segundo intento reutilizando el mismo token/código: debe rechazarse.
        $this->redeemCard($card, $rewardToken, $freshCode);
        $card = $this->reloadCard($card->getId());
        $this->assertSame(
            1,
            $card->getRedeemedCount(),
            'Un rewardToken/código ya usado no debe permitir un segundo canje.',
        );
    }

    public function testRedeemCodeIsInvalidatedAfterFiveWrongAttempts(): void
    {
        $business = $this->createBusiness('canje-fuerza@example.com', 'password123');
        $program = $this->createProgram($business, requiredStamps: 1);
        $card = $this->createCardWithCustomer($business, $program, 'canje-fuerza-cliente@example.com');
        $this->client->loginUser($business);

        $this->stampCard($card);
        $card = $this->reloadCard($card->getId());
        $rewardToken = (string) $card->getRewardToken();
        $this->generateRedeemCode($card);
        $validCode = (string) $this->reloadCard($card->getId())->getRedeemCode();
        $wrongCode = $validCode === '000000' ? '999999' : '000000';

        for ($i = 1; $i <= 4; $i++) {
            $this->redeemCard($card, $rewardToken, $wrongCode);
            $this->assertSame($i, $this->reloadCard($card->getId())->getRedeemCodeAttempts());
        }
        $this->assertSame($validCode, $this->reloadCard($card->getId())->getRedeemCode(), 'Con 4 fallos el código sigue vigente.');

        // 5º fallo: el código se invalida y ni siquiera el correcto sirve ya.
        $this->redeemCard($card, $rewardToken, $wrongCode);
        $card = $this->reloadCard($card->getId());
        $this->assertNull($card->getRedeemCode());
        $this->assertSame(0, $card->getRedeemCodeAttempts());

        $this->redeemCard($card, $rewardToken, $validCode);
        $this->assertSame(0, $this->reloadCard($card->getId())->getRedeemedCount());

        // Un código nuevo arranca con el contador en cero y canjea normal.
        $this->generateRedeemCode($card);
        $card = $this->reloadCard($card->getId());
        $this->assertSame(0, $card->getRedeemCodeAttempts());
        $this->redeemCard($card, $rewardToken, (string) $card->getRedeemCode());
        $this->assertSame(1, $this->reloadCard($card->getId())->getRedeemedCount());
    }

    public function testRedeemCodeGenerationIsRateLimitedPerCard(): void
    {
        $business = $this->createBusiness('canje-limite@example.com', 'password123');
        $program = $this->createProgram($business, requiredStamps: 1);
        $card = $this->createCardWithCustomer($business, $program, 'canje-limite-cliente@example.com');
        $this->client->loginUser($business);
        $this->stampCard($card);

        for ($i = 0; $i < 5; $i++) {
            $this->assertTrue($this->generateRedeemCode($card)['ok']);
        }

        $this->client->request('GET', '/dashboard');
        $this->client->request(
            'POST',
            '/dashboard/card/' . $card->getId() . '/redeem-code',
            ['_token' => $this->csrfToken('card_action_' . $card->getId())],
            [],
            ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest', 'HTTP_ACCEPT' => 'application/json'],
        );
        $this->assertResponseStatusCodeSame(429);
        $json = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertFalse($json['ok']);
        $this->assertStringContainsString('demasiados códigos', $json['error']);
    }

    public function testBusinessCannotStampOrViewAnotherBusinessCard(): void
    {
        $businessA = $this->createBusiness('negocio-a@example.com', 'password123');
        $programA = $this->createProgram($businessA, requiredStamps: 5);
        $cardA = $this->createCardWithCustomer($businessA, $programA, 'cliente-a@example.com');

        $businessB = $this->createBusiness('negocio-b@example.com', 'password123');
        $this->client->loginUser($businessB);

        $this->client->request('GET', '/dashboard');
        $this->assertResponseIsSuccessful();
        $this->assertStringNotContainsString(
            'cliente-a@example.com',
            (string) $this->client->getResponse()->getContent(),
            'El panel del negocio B nunca debe listar tarjetas del negocio A.',
        );

        $token = $this->csrfToken('card_action_' . $cardA->getId());
        $this->client->request('POST', '/dashboard/card/' . $cardA->getId() . '/stamp', [
            '_token' => $token,
        ]);

        $this->assertResponseStatusCodeSame(
            Response::HTTP_FORBIDDEN,
            'Un negocio nunca debe poder sellar una tarjeta de otro negocio, incluso con un token CSRF válido.',
        );

        $cardA = $this->reloadCard($cardA->getId());
        $this->assertSame(0, $cardA->getCurrentStamps(), 'La tarjeta del negocio A no debe modificarse.');
    }

    public function testSamePhoneAcrossTwoBusinessesSharesIdentityButCardsStayIsolated(): void
    {
        $businessA = $this->createBusiness('negocio-x@example.com', 'password123');
        $programA = $this->createProgram($businessA, requiredStamps: 5);

        $businessB = $this->createBusiness('negocio-y@example.com', 'password123');
        $programB = $this->createProgram($businessB, requiredStamps: 5);

        // Desde F3 el teléfono es la identidad GLOBAL del cliente: la misma persona que se
        // registra en dos negocios distintos (cada vez desde un dispositivo "nuevo", sin la
        // cookie del anterior) debe reutilizar la misma cuenta, no crear una por negocio.
        $this->registerCustomerViaPortal($programA, 'Cliente Compartido', '5500001111', 'compartido@example.com');
        $this->client->getCookieJar()->clear();
        $this->registerCustomerViaPortal($programB, 'Cliente Compartido', '5500001111', 'compartido@example.com');

        $customers = $this->em->getRepository(Customer::class)->findBy(['phone' => '5500001111']);
        $this->assertCount(1, $customers, 'El teléfono es la identidad global: debe reutilizarse la misma cuenta de cliente.');

        $customer = $customers[0];
        $cardA = $this->em->getRepository(LoyaltyCard::class)->findOneBy(['business' => $businessA, 'customer' => $customer]);
        $cardB = $this->em->getRepository(LoyaltyCard::class)->findOneBy(['business' => $businessB, 'customer' => $customer]);
        $this->assertNotNull($cardA, 'Debe emitirse una tarjeta propia en el negocio A.');
        $this->assertNotNull($cardB, 'Debe emitirse una tarjeta propia en el negocio B.');
        $this->assertNotSame(
            $cardA->getId(),
            $cardB->getId(),
            'Aunque el cliente es el mismo, cada negocio debe tener su propia tarjeta (sellos independientes).',
        );
    }

    private function createBusiness(string $email, string $plainPassword): Business
    {
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);

        $business = new Business();
        $business->setUsername((string) strstr($email, '@', true));
        $business->setEmail($email);
        $business->setBusinessName('Negocio ' . substr(md5($email), 0, 6));
        $business->setWhatsapp('2291234567');
        $business->setPrimaryColor('#1e3a8a');
        $business->setPassword($hasher->hashPassword($business, $plainPassword));

        $this->em->persist($business);
        $this->em->flush();

        return $business;
    }

    private function createProgram(Business $business, int $requiredStamps, bool $oneStampPerDay = false): RewardProgram
    {
        $program = new RewardProgram();
        $program->setBusiness($business);
        $program->setTitle('Programa ' . substr(md5(uniqid('', true)), 0, 6));
        $program->setRewardDescription('Recompensa de prueba');
        $program->setRequiredStamps($requiredStamps);
        $program->setOneStampPerDay($oneStampPerDay);
        $program->setIsActive(true);

        $this->em->persist($program);
        $this->em->flush();

        return $program;
    }

    private function createCardWithCustomer(Business $business, RewardProgram $program, string $email): LoyaltyCard
    {
        $customer = new Customer();
        $customer->setName('Cliente de prueba');
        $customer->setPhone(str_pad((string) (crc32($email) % 10000000000), 10, '5', STR_PAD_LEFT));
        $customer->setEmail($email);
        $this->em->persist($customer);

        $card = new LoyaltyCard();
        $card->setBusiness($business);
        $card->setCustomer($customer);
        $card->setProgram($program);
        $this->em->persist($card);

        $this->em->flush();

        return $card;
    }

    /**
     * Recarga una tarjeta desde la base de datos usando el EntityManager actual del
     * contenedor. Necesario porque `KernelBrowser` reinicia el kernel (y por tanto el
     * contenedor y el EntityManager) antes de cada petición salvo la primera, dejando
     * cualquier referencia a una entidad obtenida antes de esa petición "desgestionada"
     * para el EntityManager vigente.
     */
    private function reloadCard(int $id): LoyaltyCard
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $card = $em->getRepository(LoyaltyCard::class)->find($id);
        $this->assertNotNull($card, 'La tarjeta debe seguir existiendo en la base de datos.');

        return $card;
    }

    /**
     * Genera un token CSRF real y válido para la sesión actual del cliente de pruebas.
     * El manejador de tokens CSRF de Symfony necesita una `Request` activa en el
     * `RequestStack` para acceder a la sesión; fuera de una petición HTTP en curso no
     * hay ninguna, así que se empuja temporalmente la última petición procesada por el
     * cliente (que sí tiene la sesión real asociada) antes de pedir el token.
     */
    private function csrfToken(string $id): string
    {
        $requestStack = static::getContainer()->get('request_stack');
        $pushed = false;

        if (null === $requestStack->getCurrentRequest()) {
            $requestStack->push($this->client->getRequest());
            $pushed = true;
        }

        try {
            return static::getContainer()->get('security.csrf.token_manager')->getToken($id)->getValue();
        } finally {
            if ($pushed) {
                $requestStack->pop();
            }
        }
    }

    /**
     * Postea directamente al endpoint de sellado con un token CSRF real de la sesión
     * actual, en vez de recortar el formulario de la página. El panel oculta el botón
     * de sellar cuando `stampedToday` es verdadero (ver `_cards_table.html.twig`), así
     * que un segundo intento el mismo día no tendría formulario que recortar aunque el
     * endpoint deba seguir rechazándolo igualmente si se invoca directamente.
     */
    private function stampCard(LoyaltyCard $card, bool $followRedirect = false): void
    {
        $this->client->request('GET', '/dashboard');
        $token = $this->csrfToken('card_action_' . $card->getId());
        $this->client->request('POST', '/dashboard/card/' . $card->getId() . '/stamp', [
            '_token' => $token,
        ]);
        $this->assertResponseRedirects('/dashboard');

        if ($followRedirect) {
            $this->client->followRedirect();
        }
    }

    /** @return array<string, mixed> */
    private function generateRedeemCode(LoyaltyCard $card): array
    {
        $this->client->request('GET', '/dashboard');
        $token = $this->csrfToken('card_action_' . $card->getId());
        $this->client->request(
            'POST',
            '/dashboard/card/' . $card->getId() . '/redeem-code',
            ['_token' => $token],
            [],
            ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest', 'HTTP_ACCEPT' => 'application/json'],
        );
        $this->assertResponseIsSuccessful();

        return json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }

    private function redeemCard(LoyaltyCard $card, string $rewardToken, string $redeemCode): void
    {
        $this->client->request('GET', '/dashboard');
        $token = $this->csrfToken('card_action_' . $card->getId());
        $this->client->request('POST', '/dashboard/card/' . $card->getId() . '/redeem', [
            '_token' => $token,
            'reward_token' => $rewardToken,
            'redeem_code' => $redeemCode,
        ]);
        $this->assertResponseRedirects('/dashboard');
    }

    private function registerCustomerViaPortal(
        RewardProgram $program,
        string $name,
        string $phone,
        string $email,
    ): void {
        $crawler = $this->client->request('GET', '/p/' . $program->getQrToken());
        $form = $crawler->selectButton('Obtener mi tarjeta')->form();
        $form['name'] = $name;
        $form['phone'] = $phone;
        $form['email'] = $email;
        $this->client->submit($form);
        $this->assertResponseRedirects();
    }
}
