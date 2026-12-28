<?php

namespace App\Tests\Functional;

use App\Entity\AdminUser;
use App\Entity\Business;
use App\Entity\Customer;
use App\Entity\LoyaltyCard;
use App\Entity\RewardProgram;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Hallazgos de la tercera QA completa (2026-12-28):
 * 1. El límite de `/acceso` contaba también los accesos correctos y solo por IP: en un negocio
 *    con WiFi compartido el 6.º cliente en 15 min quedaba bloqueado. Ahora solo cuentan los
 *    fallos (`CustomerLoginThrottle`): 5 por IP + cuenta y 20 por IP.
 * 2. Teléfonos solo de México (`App\Util\PhoneNumber`): al guardar (registro del cliente y
 *    WhatsApp del negocio) únicamente 10 dígitos, sin signos ni código de país; al buscar
 *    (`/acceso`, escáner) se tolera que escriban `+52 229…`.
 *
 * Usa `loyalty_qr_test` (ver `CriticalFlowsTest` para la convención de aislamiento).
 */
class PhoneAndAccessLimitTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);

        $conn = $this->em->getConnection();
        $conn->executeStatement('SET FOREIGN_KEY_CHECKS=0');
        foreach (['customer_device', 'stamp_transaction', 'loyalty_card', 'reward_program', 'customer', 'business', 'admin_user'] as $table) {
            $conn->executeStatement("TRUNCATE TABLE {$table}");
        }
        $conn->executeStatement('SET FOREIGN_KEY_CHECKS=1');

        static::getContainer()->get('cache.rate_limiter')->clear();
    }

    // ---------------------------------------------------------------- 1. Límite de /acceso

    public function testSuccessfulLoginsFromTheSameIpAreNeverLimited(): void
    {
        // 8 clientes distintos entrando desde la misma IP (el WiFi del negocio): antes el 6.º
        // ya veía "Demasiados intentos".
        $customers = [];
        for ($i = 1; $i <= 8; $i++) {
            $customers[$i] = $this->createCustomer(sprintf('22955500%02d', $i), 'Cliente WiFi ' . $i);
        }

        foreach ($customers as $i => $customer) {
            $this->submitAccess('Cliente WiFi ' . $i, (string) $customer->getPhone());
            $this->assertResponseRedirects('/mi-tarjeta', null, sprintf('El acceso #%d debe entrar.', $i));
            $this->client->request('GET', '/logout');
        }
    }

    public function testFailedAttemptsAreLimitedPerAccountWithoutBlockingOtherCustomers(): void
    {
        $this->createCustomer('2295550001', 'Dueña Real');
        $this->createCustomer('2295550002', 'Otro Cliente');

        for ($i = 0; $i < 5; $i++) {
            $this->submitAccess('Nombre Falso ' . $i, '2295550001');
            $this->assertStringContainsString('No encontramos una cuenta', $this->content());
        }

        // 6.º intento a esa cuenta (aunque ahora el nombre sea el correcto y venga con código de país): bloqueado.
        $this->submitAccess('Dueña Real', '+52 229 555 0001');
        $this->assertStringContainsString('Demasiados intentos', $this->content());

        // Otro cliente desde la misma IP sigue entrando sin problema.
        $this->submitAccess('Otro Cliente', '2295550002');
        $this->assertResponseRedirects('/mi-tarjeta');
    }

    public function testManyFailuresFromOneIpBlockPhoneEnumeration(): void
    {
        $this->createCustomer('2295550099', 'Cliente Legítimo');

        // 20 teléfonos distintos que no existen (recorrer números para ver quién está registrado).
        for ($i = 0; $i < 20; $i++) {
            $this->submitAccess('Alguien', sprintf('22988800%02d', $i));
            $this->assertStringContainsString('No encontramos una cuenta', $this->content());
        }

        $this->submitAccess('Cliente Legítimo', '2295550099');
        $this->assertStringContainsString('Demasiados intentos', $this->content());
    }

    public function testEmptyFieldsDoNotSpendAttempts(): void
    {
        $this->createCustomer('2295550003', 'Cliente Vacío');

        for ($i = 0; $i < 6; $i++) {
            $this->submitAccess('', '2295550003');
            $this->assertStringContainsString('Ingresa tu nombre', $this->content());
        }

        $this->submitAccess('Cliente Vacío', '2295550003');
        $this->assertResponseRedirects('/mi-tarjeta');
    }

    // ---------------------------------------------------------------- 2. Teléfono a 10 dígitos

    /**
     * Registro: únicamente 10 números. Nada de signos ni código de país (no se "limpian", se
     * rechazan), y el campo lleva el texto de ayuda y los atributos que lo restringen.
     */
    public function testPortalOnlyAcceptsExactlyTenDigitsWithoutSignsOrCountryCode(): void
    {
        $program = $this->createProgram($this->createBusiness('tel-portal@example.com'));

        $crawler = $this->client->request('GET', '/p/' . $program->getQrToken());
        $field = $crawler->filter('#custPhone');
        $this->assertSame('10', $field->attr('maxlength'));
        $this->assertSame('[0-9]{10}', $field->attr('pattern'));
        $this->assertNotNull($field->attr('data-phone-input'));
        $this->assertStringContainsString('Únicamente 10 dígitos, sin código de país', $crawler->filter('#custPhoneHint')->text());

        foreach (['229555000', '22955500019', '229 555 0004', '229-555-0004', '+522295550004', '522295550004'] as $phone) {
            $this->submitPortal($program, 'Número Inválido', $phone);
            $this->assertResponseIsSuccessful();
            $this->assertStringContainsString('únicamente 10 dígitos, sin código de país', $this->content(), $phone);
        }
        $this->assertSame(0, $this->freshEm()->getRepository(Customer::class)->count([]), 'No se crea ningún cliente con teléfono inválido.');

        $this->submitPortal($program, 'Número Correcto', '2295550004');
        $this->assertResponseRedirects();
        $saved = $this->freshEm()->getRepository(Customer::class)->findOneBy(['name' => 'Número Correcto']);
        $this->assertSame('2295550004', $saved?->getPhone());
    }

    public function testAccessAndScannerFindThePhoneTypedWithCountryCode(): void
    {
        // Buscar sí es tolerante: si alguien escribe `+52` en `/acceso` o en el escáner,
        // igual se encuentra el número guardado de 10 dígitos.
        $business = $this->createBusiness('tel-escaner@example.com');
        $program = $this->createProgram($business);
        $customer = $this->createCustomer('2295550006', 'Cliente Escáner');
        $card = new LoyaltyCard();
        $card->setBusiness($business);
        $card->setProgram($program);
        $card->setCustomer($customer);
        $this->em->persist($card);
        $this->em->flush();

        $this->submitAccess('Cliente Escáner', '+52 229 555 0006');
        $this->assertResponseRedirects('/mi-tarjeta');
        $this->client->request('GET', '/logout');

        $this->client->loginUser($business);
        $crawler = $this->client->request('GET', '/dashboard/escanear?code=' . rawurlencode('+52 229 555 0006'));
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('Cliente Escáner', $crawler->filter('main')->text());
    }

    /** El WhatsApp del negocio (panel admin) sigue la misma regla estricta que el del cliente. */
    public function testAdminBusinessWhatsappOnlyAcceptsExactlyTenDigits(): void
    {
        $admin = $this->createAdmin('admin-telefono@example.com');
        $this->client->loginUser($admin, 'admin');

        $crawler = $this->client->request('GET', '/admin/negocios/nuevo');
        $field = $crawler->filter('#admin_business_whatsapp');
        $this->assertSame('10', $field->attr('maxlength'));
        $this->assertNotNull($field->attr('data-phone-input'));
        $this->assertStringContainsString('Únicamente 10 dígitos, sin código de país', $crawler->filter('main')->text());

        foreach (['229 111', '+52 229 111 0001', '522291110001', '229-111-0001'] as $i => $whatsapp) {
            $crawler = $this->client->request('GET', '/admin/negocios/nuevo');
            $this->client->submit($crawler->selectButton('Crear negocio')->form([
                'admin_business[businessName]' => 'Negocio Teléfono Inválido ' . $i,
                'admin_business[username]' => 'negocio_tel_invalido_' . $i,
                'admin_business[whatsapp]' => $whatsapp,
            ]));
            $this->assertStringContainsString('El WhatsApp debe tener únicamente 10 dígitos, sin código de país', $this->content(), $whatsapp);
        }
        $this->assertSame(0, $this->freshEm()->getRepository(Business::class)->count([]));

        $crawler = $this->client->request('GET', '/admin/negocios/nuevo');
        $this->client->submit($crawler->selectButton('Crear negocio')->form([
            'admin_business[businessName]' => 'Negocio Teléfono',
            'admin_business[username]' => 'negocio_telefono',
            'admin_business[whatsapp]' => '2291110001',
        ]));
        $this->assertStringContainsString('¡Negocio creado!', $this->content());

        $business = $this->freshEm()->getRepository(Business::class)->findOneBy(['username' => 'negocio_telefono']);
        $this->assertSame('2291110001', $business?->getWhatsapp());
    }

    // ---------------------------------------------------------------- helpers

    private function submitAccess(string $name, string $identifier): void
    {
        $crawler = $this->client->request('GET', '/acceso');
        $this->client->submit($crawler->selectButton('Entrar a mis tarjetas')->form([
            'name' => $name,
            'identifier' => $identifier,
        ]));
    }

    private function submitPortal(RewardProgram $program, string $name, string $phone): void
    {
        $crawler = $this->client->request('GET', '/p/' . $program->getQrToken());
        $this->client->submit($crawler->selectButton('Obtener mi tarjeta')->form([
            'name' => $name,
            'phone' => $phone,
        ]));
    }

    private function content(): string
    {
        return (string) $this->client->getResponse()->getContent();
    }

    /** EntityManager del kernel actual (el cliente reinicia el kernel entre peticiones). */
    private function freshEm(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    private function createAdmin(string $email): AdminUser
    {
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);

        $admin = new AdminUser();
        $admin->setEmail($email);
        $admin->setPassword($hasher->hashPassword($admin, 'adminpass123'));
        $this->em->persist($admin);
        $this->em->flush();

        return $admin;
    }

    private function createBusiness(string $email): Business
    {
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);

        $business = new Business();
        $business->setUsername((string) strstr($email, '@', true));
        $business->setEmail($email);
        $business->setBusinessName('Negocio ' . substr(md5($email), 0, 6));
        $business->setWhatsapp('2291234567');
        $business->setPassword($hasher->hashPassword($business, 'password123'));
        $this->em->persist($business);
        $this->em->flush();

        return $business;
    }

    private function createProgram(Business $business): RewardProgram
    {
        $program = new RewardProgram();
        $program->setBusiness($business);
        $program->setTitle('Programa ' . substr(md5(uniqid('', true)), 0, 6));
        $program->setRewardDescription('Recompensa de prueba');
        $program->setRequiredStamps(10);
        $program->setIsActive(true);
        $this->em->persist($program);
        $this->em->flush();

        return $program;
    }

    private function createCustomer(string $phone, string $name): Customer
    {
        $customer = new Customer();
        $customer->setName($name);
        $customer->setPhone($phone);
        $this->em->persist($customer);
        $this->em->flush();

        return $customer;
    }
}
