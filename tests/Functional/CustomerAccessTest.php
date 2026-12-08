<?php

namespace App\Tests\Functional;

use App\Entity\Business;
use App\Entity\Customer;
use App\Entity\CustomerDevice;
use App\Entity\RewardProgram;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\MailerAssertionsTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Pruebas de los tres mecanismos de acceso passwordless del cliente (ver nota de diseño
 * en `Customer`): dispositivo recordado, enlace mágico por correo y vinculación en
 * mostrador. Ninguno usa contraseña; el login de negocios se cubre en `UnifiedLoginTest`.
 *
 * Usa `loyalty_qr_test` (ver `CriticalFlowsTest` para la convención de aislamiento).
 */
class CustomerAccessTest extends WebTestCase
{
    use MailerAssertionsTrait;

    private \Symfony\Bundle\FrameworkBundle\KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);

        $conn = $this->em->getConnection();
        $conn->executeStatement('SET FOREIGN_KEY_CHECKS=0');
        foreach (
            ['customer_device', 'customer_magic_link', 'customer_link_request', 'stamp_transaction', 'loyalty_card', 'reward_program', 'customer', 'business'] as $table
        ) {
            $conn->executeStatement("TRUNCATE TABLE {$table}");
        }
        $conn->executeStatement('SET FOREIGN_KEY_CHECKS=1');

        static::getContainer()->get('cache.rate_limiter')->clear();
    }

    public function testMagicLinkRequestAndConfirmLogsInCustomerWithDeviceCookie(): void
    {
        $customer = $this->createCustomer('5511110000', 'enlace@example.com', 'Cliente Enlace');

        $crawler = $this->client->request('GET', '/acceso');
        $form = $crawler->selectButton('Enviar enlace de acceso')->form([
            'identifier' => 'enlace@example.com',
        ]);
        $this->client->submit($form);
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('te enviamos un enlace', (string) $this->client->getResponse()->getContent());

        $email = self::getMailerMessage(0);
        $this->assertNotNull($email, 'Debe enviarse un correo con el enlace mágico.');
        self::assertEmailHtmlBodyContains($email, '/acceso/confirmar/');

        preg_match('~/acceso/confirmar/([a-f0-9]{64})~', $email->getHtmlBody(), $matches);
        $this->assertNotEmpty($matches, 'El cuerpo del correo debe contener la URL de confirmación con el token.');
        $token = $matches[1];

        $this->client->request('GET', '/acceso/confirmar/' . $token);
        $this->assertResponseRedirects('/mi-tarjeta');

        $deviceCookie = $this->client->getCookieJar()->get('lq_customer_device');
        $this->assertNotNull($deviceCookie, 'Confirmar el enlace debe dejar la cookie de dispositivo recordado.');

        $this->client->followRedirect();
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('Salir', (string) $this->client->getResponse()->getContent(), 'Debe quedar autenticado como cliente.');

        $deviceCount = $this->em->getRepository(CustomerDevice::class)->count(['customer' => $customer]);
        $this->assertSame(1, $deviceCount);
    }

    public function testMagicLinkTokenCannotBeUsedTwice(): void
    {
        $this->createCustomer('5511110001', 'enlace2@example.com', 'Cliente Enlace Dos');

        $crawler = $this->client->request('GET', '/acceso');
        $form = $crawler->selectButton('Enviar enlace de acceso')->form([
            'identifier' => 'enlace2@example.com',
        ]);
        $this->client->submit($form);
        $email = self::getMailerMessage(0);
        preg_match('~/acceso/confirmar/([a-f0-9]{64})~', $email->getHtmlBody(), $matches);
        $token = $matches[1];

        $this->client->request('GET', '/acceso/confirmar/' . $token);
        $this->assertResponseRedirects('/mi-tarjeta');

        // Reutilizar el mismo enlace (p. ej. abierto dos veces desde el correo) debe rechazarse.
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', '/acceso/confirmar/' . $token);
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('Enlace no válido', (string) $this->client->getResponse()->getContent());
    }

    public function testAccessRequestWithPhoneOnlyAccountCannotReceiveEmailLink(): void
    {
        $this->createCustomer('5511110002', null, 'Cliente Solo WhatsApp');

        $crawler = $this->client->request('GET', '/acceso');
        $form = $crawler->selectButton('Enviar enlace de acceso')->form([
            'identifier' => '5511110002',
        ]);
        $this->client->submit($form);
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString(
            'Acércate a cualquiera de tus negocios',
            (string) $this->client->getResponse()->getContent(),
        );
        self::assertEmailCount(0);
    }

    public function testCounterLinkCodeGeneratedByBusinessLetsCustomerLinkNewDevice(): void
    {
        $business = $this->createBusiness('negocio-vinculo@example.com', 'password123');
        $customer = $this->createCustomer('5511110003', null, 'Cliente Mostrador');

        $this->client->loginUser($business);
        $crawler = $this->client->request('GET', '/dashboard/vincular-cliente');
        $this->assertResponseIsSuccessful();

        $form = $crawler->selectButton('Generar código')->form([
            'phone' => '5511110003',
        ]);
        $this->client->submit($form);
        $this->assertResponseIsSuccessful();
        $content = (string) $this->client->getResponse()->getContent();
        $this->assertMatchesRegularExpression('~\b(\d{6})\b~', $content);
        preg_match('~\b(\d{6})\b~', $content, $matches);
        $code = $matches[1];

        // El cliente, ya en su celular nuevo (sesión sin cookie de negocio), captura el código.
        $this->client->getCookieJar()->clear();
        $confirmCrawler = $this->client->request('GET', '/acceso/vincular');
        $confirmForm = $confirmCrawler->selectButton('Vincular')->form([
            'code' => $code,
        ]);
        $this->client->submit($confirmForm);
        $this->assertResponseRedirects('/mi-tarjeta');

        $deviceCookie = $this->client->getCookieJar()->get('lq_customer_device');
        $this->assertNotNull($deviceCookie, 'Confirmar el código debe dejar la cookie de dispositivo recordado.');

        $deviceCount = $this->em->getRepository(CustomerDevice::class)->count(['customer' => $customer]);
        $this->assertSame(1, $deviceCount);
    }

    public function testCounterLinkCodeIsRejectedWhenWrong(): void
    {
        $this->createBusiness('negocio-vinculo2@example.com', 'password123');
        $this->createCustomer('5511110004', null, 'Cliente Mostrador Dos');

        $crawler = $this->client->request('GET', '/acceso/vincular');
        $form = $crawler->selectButton('Vincular')->form([
            'code' => '000000',
        ]);
        $this->client->submit($form);

        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('Código incorrecto o vencido', (string) $this->client->getResponse()->getContent());
        $this->assertNull($this->client->getCookieJar()->get('lq_customer_device'));
    }

    public function testCounterLinkCodeCannotBeReusedAfterConfirmation(): void
    {
        $business = $this->createBusiness('negocio-vinculo3@example.com', 'password123');
        $this->createCustomer('5511110005', null, 'Cliente Mostrador Tres');

        $this->client->loginUser($business);
        $crawler = $this->client->request('GET', '/dashboard/vincular-cliente');
        $form = $crawler->selectButton('Generar código')->form(['phone' => '5511110005']);
        $this->client->submit($form);
        preg_match('~\b(\d{6})\b~', (string) $this->client->getResponse()->getContent(), $matches);
        $code = $matches[1];

        $this->client->getCookieJar()->clear();
        $confirmCrawler = $this->client->request('GET', '/acceso/vincular');
        $this->client->submit($confirmCrawler->selectButton('Vincular')->form(['code' => $code]));
        $this->assertResponseRedirects('/mi-tarjeta');

        // Un segundo dispositivo intentando el mismo código (de un solo uso) debe rechazarse.
        $this->client->getCookieJar()->clear();
        $retryCrawler = $this->client->request('GET', '/acceso/vincular');
        $this->client->submit($retryCrawler->selectButton('Vincular')->form(['code' => $code]));
        $this->assertStringContainsString('Código incorrecto o vencido', (string) $this->client->getResponse()->getContent());
    }

    public function testLogoutRevokesDeviceSoOldCookieNoLongerAuthenticates(): void
    {
        $business = $this->createBusiness('negocio-logout@example.com', 'password123');
        $program = $this->createProgram($business, requiredStamps: 5);

        $crawler = $this->client->request('GET', '/p/' . $program->getQrToken());
        $form = $crawler->selectButton('Obtener mi tarjeta')->form();
        $form['name'] = 'Cliente Logout';
        $form['phone'] = '5511110006';
        $this->client->submit($form);
        $this->assertResponseRedirects();

        $deviceCookieBefore = $this->client->getCookieJar()->get('lq_customer_device');
        $this->assertNotNull($deviceCookieBefore);

        $this->client->request('GET', '/logout');

        // Restaura la cookie vieja a mano (simula no haberla borrado del navegador) y confirma
        // que ya no autentica: el registro en BD fue revocado, no solo la cookie de la respuesta.
        $this->client->getCookieJar()->set($deviceCookieBefore);
        $this->client->request('GET', '/mi-tarjeta');
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('Necesitas iniciar sesión', (string) $this->client->getResponse()->getContent());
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

    private function createProgram(Business $business, int $requiredStamps): RewardProgram
    {
        $program = new RewardProgram();
        $program->setBusiness($business);
        $program->setTitle('Programa ' . substr(md5(uniqid('', true)), 0, 6));
        $program->setRewardDescription('Recompensa de prueba');
        $program->setRequiredStamps($requiredStamps);
        $program->setOneStampPerDay(false);
        $program->setIsActive(true);

        $this->em->persist($program);
        $this->em->flush();

        return $program;
    }

    private function createCustomer(string $phone, ?string $email, string $name): Customer
    {
        $customer = new Customer();
        $customer->setName($name);
        $customer->setPhone($phone);
        if ($email !== null) {
            $customer->setEmail($email);
        }

        $this->em->persist($customer);
        $this->em->flush();

        return $customer;
    }
}
