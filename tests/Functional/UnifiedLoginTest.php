<?php

namespace App\Tests\Functional;

use App\Entity\Business;
use App\Entity\Customer;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Pruebas del formulario unificado de login (`/` y `/login`, un único campo
 * `identifier` + `password` que `BusinessAuthenticator` resuelve automáticamente
 * como cuenta `Business` o, en su defecto, como `Customer`).
 *
 * Usa `loyalty_qr_test` (ver `CriticalFlowsTest` para la convención de aislamiento).
 */
class UnifiedLoginTest extends WebTestCase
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

    public function testBusinessCanLogInWithUnifiedForm(): void
    {
        $this->createBusiness('negocio-unificado@example.com', 'password123');

        $crawler = $this->client->request('GET', '/login');
        $form = $crawler->selectButton('Entrar')->form([
            'identifier' => 'negocio-unificado@example.com',
            'password' => 'password123',
        ]);
        $this->client->submit($form);

        $this->assertResponseRedirects('/dashboard');
        $this->client->followRedirect();
        $this->assertResponseIsSuccessful();
    }

    public function testCustomerFallsThroughToCustomerLoginFromUnifiedForm(): void
    {
        $business = $this->createBusiness('negocio-con-clientes@example.com', 'password123');
        $this->createCustomer($business, 'cliente-unificado@example.com', '5500001234', 'clientepass');

        $crawler = $this->client->request('GET', '/');
        $form = $crawler->selectButton('Entrar')->form([
            'identifier' => 'cliente-unificado@example.com',
            'password' => 'clientepass',
        ]);
        $this->client->submit($form);

        $this->assertResponseRedirects('/mi-tarjeta');
        $this->client->followRedirect();
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString(
            'Cliente Unificado',
            (string) $this->client->getResponse()->getContent(),
            'Tras el login unificado como cliente, el portal /mi-tarjeta debe mostrar sus datos.',
        );
    }

    public function testCustomerCanAlsoLogInByPhoneFromUnifiedForm(): void
    {
        $business = $this->createBusiness('negocio-tel@example.com', 'password123');
        $this->createCustomer($business, 'tel-cliente@example.com', '5599998888', 'clientepass');

        $crawler = $this->client->request('GET', '/login');
        $form = $crawler->selectButton('Entrar')->form([
            'identifier' => '5599998888',
            'password' => 'clientepass',
        ]);
        $this->client->submit($form);

        $this->assertResponseRedirects('/mi-tarjeta');
    }

    public function testUnifiedFormRejectsUnknownIdentifierWithGenericError(): void
    {
        $crawler = $this->client->request('GET', '/login');
        $form = $crawler->selectButton('Entrar')->form([
            'identifier' => 'nadie@example.com',
            'password' => 'loquesea123',
        ]);
        $this->client->submit($form);

        $this->assertResponseRedirects('/login');
        $this->client->followRedirect();
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString(
            'No encontramos una cuenta',
            (string) $this->client->getResponse()->getContent(),
        );
    }

    public function testUnifiedFormRejectsWrongPasswordForBusiness(): void
    {
        $this->createBusiness('negocio-badpass@example.com', 'password123');

        $crawler = $this->client->request('GET', '/login');
        $form = $crawler->selectButton('Entrar')->form([
            'identifier' => 'negocio-badpass@example.com',
            'password' => 'contraseña-incorrecta',
        ]);
        $this->client->submit($form);

        $this->assertResponseRedirects('/login');
        $this->client->followRedirect();
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString(
            'Credenciales no válidas',
            (string) $this->client->getResponse()->getContent(),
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

    private function createCustomer(Business $business, string $email, string $phone, string $plainPassword): Customer
    {
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);

        $customer = new Customer();
        $customer->setBusiness($business);
        $customer->setName('Cliente Unificado');
        $customer->setPhone($phone);
        $customer->setEmail($email);
        $customer->setPassword($hasher->hashPassword($customer, $plainPassword));
        $this->em->persist($customer);
        $this->em->flush();

        return $customer;
    }
}
