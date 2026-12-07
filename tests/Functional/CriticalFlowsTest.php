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

        $this->assertResponseRedirects('/');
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

    public function testCustomerCanRegisterAndThenLogInWithSamePassword(): void
    {
        $business = $this->createBusiness('negocio@example.com', 'password123');
        $program = $this->createProgram($business, requiredStamps: 3);

        $crawler = $this->client->request('GET', '/p/' . $program->getQrToken());
        $this->assertResponseIsSuccessful();

        $form = $crawler->selectButton('Obtener mi tarjeta')->form();
        $form['name'] = 'Cliente Automatizado';
        $form['phone'] = '5511112222';
        $form['email'] = 'cliente@example.com';
        $form['password'] = 'clientepass';
        $form['password_confirm'] = 'clientepass';
        $this->client->submit($form);

        $this->assertResponseRedirects();
        $this->client->followRedirect();
        $this->assertResponseIsSuccessful();

        $customer = $this->em->getRepository(Customer::class)->findOneBy(['email' => 'cliente@example.com']);
        $this->assertNotNull($customer, 'El cliente debe quedar persistido tras registrarse desde el QR.');

        $card = $this->em->getRepository(LoyaltyCard::class)->findOneBy(['customer' => $customer, 'program' => $program]);
        $this->assertNotNull($card, 'Debe emitirse una tarjeta para el programa escaneado.');

        // Cierra sesión de cliente (vuelve a estado anónimo) y confirma que el login funciona con la misma contraseña.
        $this->client->getCookieJar()->clear();
        $crawler = $this->client->request('GET', '/negocio/' . $business->getId() . '/cliente');
        $form = $crawler->selectButton('Ver mis tarjetas')->form([
            'identifier' => 'cliente@example.com',
            'password' => 'clientepass',
        ]);
        $this->client->submit($form);
        $this->client->followRedirect();

        $this->assertResponseIsSuccessful();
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

    public function testRedeemIsBlockedOnSecondAttemptWithStaleRewardToken(): void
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

        // Primer canje: debe tener éxito y limpiar el token.
        $this->redeemCard($card, $rewardToken);
        $card = $this->reloadCard($card->getId());
        $this->assertSame(0, $card->getCurrentStamps());
        $this->assertSame(1, $card->getRedeemedCount());
        $this->assertNull($card->getRewardToken(), 'El rewardToken debe invalidarse inmediatamente tras canjear.');

        // Segundo intento reutilizando el mismo token (p. ej. una captura de pantalla vieja): debe rechazarse.
        $this->redeemCard($card, $rewardToken);
        $card = $this->reloadCard($card->getId());
        $this->assertSame(
            1,
            $card->getRedeemedCount(),
            'Un rewardToken ya usado no debe permitir un segundo canje.',
        );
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

    public function testSameEmailInTwoBusinessesStaysIsolated(): void
    {
        $businessA = $this->createBusiness('negocio-x@example.com', 'password123');
        $programA = $this->createProgram($businessA, requiredStamps: 5);

        $businessB = $this->createBusiness('negocio-y@example.com', 'password123');
        $programB = $this->createProgram($businessB, requiredStamps: 5);

        // La misma persona se registra en ambos negocios con contraseñas distintas.
        $this->registerCustomerViaPortal($programA, 'Cliente Compartido', '5500001111', 'compartido@example.com', 'passwordA');
        $this->client->getCookieJar()->clear();
        $this->registerCustomerViaPortal($programB, 'Cliente Compartido', '5500001111', 'compartido@example.com', 'passwordB');

        $customers = $this->em->getRepository(Customer::class)->findBy(['email' => 'compartido@example.com']);
        $this->assertCount(2, $customers, 'Deben existir dos cuentas de cliente independientes, una por negocio.');

        $customerA = null;
        $customerB = null;
        foreach ($customers as $customer) {
            if ($customer->getBusiness()->getId() === $businessA->getId()) {
                $customerA = $customer;
            } elseif ($customer->getBusiness()->getId() === $businessB->getId()) {
                $customerB = $customer;
            }
        }
        $this->assertNotNull($customerA);
        $this->assertNotNull($customerB);
        $this->assertNotSame($customerA->getId(), $customerB->getId());

        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);
        $this->assertTrue($hasher->isPasswordValid($customerA, 'passwordA'));
        $this->assertFalse(
            $hasher->isPasswordValid($customerA, 'passwordB'),
            'La contraseña de la cuenta del negocio B nunca debe validar contra la cuenta del negocio A.',
        );
    }

    private function createBusiness(string $email, string $plainPassword): Business
    {
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);

        $business = new Business();
        $business->setEmail($email);
        $business->setBusinessName('Negocio ' . substr(md5($email), 0, 6));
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
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);

        $customer = new Customer();
        $customer->setBusiness($business);
        $customer->setName('Cliente de prueba');
        $customer->setPhone('5500000000');
        $customer->setEmail($email);
        $customer->setPassword($hasher->hashPassword($customer, 'clientepass'));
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

    private function redeemCard(LoyaltyCard $card, string $rewardToken): void
    {
        $this->client->request('GET', '/dashboard');
        $token = $this->csrfToken('card_action_' . $card->getId());
        $this->client->request('POST', '/dashboard/card/' . $card->getId() . '/redeem', [
            '_token' => $token,
            'reward_token' => $rewardToken,
        ]);
        $this->assertResponseRedirects('/dashboard');
    }

    private function registerCustomerViaPortal(
        RewardProgram $program,
        string $name,
        string $phone,
        string $email,
        string $password,
    ): void {
        $crawler = $this->client->request('GET', '/p/' . $program->getQrToken());
        $form = $crawler->selectButton('Obtener mi tarjeta')->form();
        $form['name'] = $name;
        $form['phone'] = $phone;
        $form['email'] = $email;
        $form['password'] = $password;
        $form['password_confirm'] = $password;
        $this->client->submit($form);
        $this->assertResponseRedirects();
    }
}
