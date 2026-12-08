<?php

namespace App\Tests\Functional;

use App\Entity\Business;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Pruebas del login de NEGOCIOS (`/login`, campo `identifier` = usuario + contraseña,
 * `BusinessAuthenticator`). Desde F3 ya no existe un formulario "unificado" con fallback a
 * `Customer`: el cliente no tiene contraseña y su acceso vive aparte (ver
 * `CustomerAccessTest` para los tres mecanismos passwordless).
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
        foreach (['stamp_transaction', 'loyalty_card', 'reward_program', 'customer', 'business', 'admin_user'] as $table) {
            $conn->executeStatement("TRUNCATE TABLE {$table}");
        }
        $conn->executeStatement('SET FOREIGN_KEY_CHECKS=1');

        // El limitador de intentos de login usa caché en disco por IP y, al ser todas las
        // peticiones de prueba de la misma IP, su estado persistiría entre pruebas (y entre
        // ejecuciones) si no se limpia aquí.
        static::getContainer()->get('cache.rate_limiter')->clear();
    }

    public function testBusinessCanLogInWithUsernameAndPassword(): void
    {
        $business = $this->createBusiness('negocio-unificado@example.com', 'password123');

        $crawler = $this->client->request('GET', '/login');
        $form = $crawler->selectButton('Entrar')->form([
            'identifier' => $business->getUsername(),
            'password' => 'password123',
        ]);
        $this->client->submit($form);

        $this->assertResponseRedirects('/dashboard');
        $this->client->followRedirect();
        $this->assertResponseIsSuccessful();
    }

    public function testHomeRedirectsAnonymousVisitorsToLogin(): void
    {
        $this->client->request('GET', '/');
        $this->assertResponseRedirects('/login');
    }

    public function testHomeRedirectsLoggedInBusinessToDashboard(): void
    {
        $business = $this->createBusiness('negocio-home@example.com', 'password123');
        $this->client->loginUser($business);

        $this->client->request('GET', '/');
        $this->assertResponseRedirects('/dashboard');
    }

    public function testUnknownUsernameIsRejectedWithGenericError(): void
    {
        $crawler = $this->client->request('GET', '/login');
        $form = $crawler->selectButton('Entrar')->form([
            'identifier' => 'nadie-existe',
            'password' => 'loquesea123',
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

    public function testWrongPasswordIsRejectedWithGenericError(): void
    {
        $business = $this->createBusiness('negocio-badpass@example.com', 'password123');

        $crawler = $this->client->request('GET', '/login');
        $form = $crawler->selectButton('Entrar')->form([
            'identifier' => $business->getUsername(),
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

    public function testBusinessWithoutPasswordSetIsRedirectedToSetup(): void
    {
        // Negocio recién creado por el admin: sin contraseña ni clave de recuperación.
        $business = new Business();
        $business->setUsername('negocio_sin_configurar');
        $business->setBusinessName('Negocio Sin Configurar');
        $business->setWhatsapp('2291234567');
        $this->em->persist($business);
        $this->em->flush();

        $crawler = $this->client->request('GET', '/login');
        $form = $crawler->selectButton('Entrar')->form([
            'identifier' => 'negocio_sin_configurar',
            'password' => 'lo-que-sea',
        ]);
        $this->client->submit($form);

        $this->assertResponseRedirects('/negocio/configurar');
        $this->client->followRedirect();
        $this->assertStringContainsString('negocio_sin_configurar', (string) $this->client->getResponse()->getContent());
    }

    public function testRecoveryWithCorrectKeySetsNewPassword(): void
    {
        $business = $this->createBusinessWithRecoveryKey('negocio-recupera@example.com', 'passwordOriginal', 'A7K2');

        $crawler = $this->client->request('GET', '/negocio/recuperar');
        $form = $crawler->selectButton('Guardar nueva contraseña')->form([
            'username' => $business->getUsername(),
            'recovery_key' => 'A7K2',
            'password' => 'passwordNuevo123',
            'password_confirm' => 'passwordNuevo123',
        ]);
        $this->client->submit($form);

        $this->assertResponseIsSuccessful();

        $this->client->request('GET', '/login');
        $loginForm = $this->client->getCrawler()->selectButton('Entrar')->form([
            'identifier' => $business->getUsername(),
            'password' => 'passwordNuevo123',
        ]);
        $this->client->submit($loginForm);
        $this->assertResponseRedirects('/dashboard');
    }

    public function testRecoveryLocksAccountAfterFiveFailedAttempts(): void
    {
        $business = $this->createBusinessWithRecoveryKey('negocio-bloqueo@example.com', 'passwordOriginal', 'B3K9');

        for ($i = 0; $i < 5; $i++) {
            $crawler = $this->client->request('GET', '/negocio/recuperar');
            $form = $crawler->selectButton('Guardar nueva contraseña')->form([
                'username' => $business->getUsername(),
                'recovery_key' => 'ZZZZ',
                'password' => 'nuevaPass123',
                'password_confirm' => 'nuevaPass123',
            ]);
            $this->client->submit($form);
        }

        $freshEm = static::getContainer()->get(EntityManagerInterface::class);
        $reloaded = $freshEm->getRepository(Business::class)->find($business->getId());
        $this->assertTrue($reloaded->isAccountLocked(), 'Tras 5 intentos fallidos la cuenta debe quedar bloqueada.');

        // Ni siquiera con la clave correcta debe desbloquearse sin que el admin reinicie el acceso.
        $crawler = $this->client->request('GET', '/negocio/recuperar');
        $form = $crawler->selectButton('Guardar nueva contraseña')->form([
            'username' => $business->getUsername(),
            'recovery_key' => 'B3K9',
            'password' => 'otraNueva123',
            'password_confirm' => 'otraNueva123',
        ]);
        $this->client->submit($form);
        $this->assertStringContainsString('bloqueada', (string) $this->client->getResponse()->getContent());
    }

    public function testAdminResetAccessReturnsBusinessToFirstLoginState(): void
    {
        $business = $this->createBusinessWithRecoveryKey('negocio-reinicio@example.com', 'passwordOriginal', 'C4K8');

        $admin = $this->createAdmin('admin-reinicio@example.com', 'adminpass123');
        $this->client->loginUser($admin, 'admin');

        $this->client->request('GET', '/admin/negocios/' . $business->getId() . '/editar');
        $token = $this->csrfToken('admin_business_reset_access_' . $business->getId());
        $this->client->request('POST', '/admin/negocios/' . $business->getId() . '/reiniciar-acceso', ['_token' => $token]);
        $this->assertResponseRedirects('/admin/negocios/' . $business->getId() . '/editar');

        $freshEm = static::getContainer()->get(EntityManagerInterface::class);
        $reloaded = $freshEm->getRepository(Business::class)->find($business->getId());
        $this->assertFalse($reloaded->isPasswordSet(), '"Reiniciar acceso" debe borrar la contraseña.');
        $this->assertNull($reloaded->getRecoveryKeyHash(), '"Reiniciar acceso" debe borrar la clave de recuperación.');
        $this->assertFalse($reloaded->isAccountLocked());

        // El negocio vuelve al estado de "primera vez": entrar con su usuario lo manda a configurar.
        $this->client->getCookieJar()->clear();
        $crawler = $this->client->request('GET', '/login');
        $loginForm = $crawler->selectButton('Entrar')->form([
            'identifier' => $business->getUsername(),
            'password' => 'passwordOriginal',
        ]);
        $this->client->submit($loginForm);
        $this->assertResponseRedirects('/negocio/configurar');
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

    private function createBusinessWithRecoveryKey(string $email, string $plainPassword, string $recoveryKey): Business
    {
        $business = $this->createBusiness($email, $plainPassword);
        $business->setRecoveryKeyHash(password_hash($recoveryKey, PASSWORD_DEFAULT));
        $this->em->flush();

        return $business;
    }

    private function createAdmin(string $email, string $plainPassword): \App\Entity\AdminUser
    {
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);

        $admin = new \App\Entity\AdminUser();
        $admin->setEmail($email);
        $admin->setPassword($hasher->hashPassword($admin, $plainPassword));

        $this->em->persist($admin);
        $this->em->flush();

        return $admin;
    }

    /** Ver `CriticalFlowsTest::csrfToken()` para la explicación de por qué hace falta empujar la última petición. */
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
}
