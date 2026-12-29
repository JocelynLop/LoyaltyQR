<?php

namespace App\Tests\Functional;

use App\Entity\AdminUser;
use App\Entity\Business;
use App\Entity\RewardProgram;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Pruebas del panel admin (`/admin/*`): login de administrador en su firewall propio,
 * alta de negocios con enlace de activación de un solo uso (reutiliza el flujo de
 * `PasswordResetController`), límite de programas por plan (creación y reactivación,
 * ver `RewardProgramController`) y bloqueo de negocios suspendidos tanto en login
 * normal como por la cookie `remember_me` (ver `BusinessUserChecker`).
 *
 * Usa `loyalty_qr_test` (ver `CriticalFlowsTest` para la convención de aislamiento).
 */
class AdminPanelTest extends WebTestCase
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

        // Ver UnifiedLoginTest: el limitador de intentos de login usa caché en disco por
        // IP y persistiría entre pruebas si no se limpia aquí (el panel admin también
        // tiene su propio login_throttling).
        static::getContainer()->get('cache.rate_limiter')->clear();
    }

    public function testAdminCanLogIn(): void
    {
        $this->createAdmin('admin@example.com', 'adminpass123');

        $crawler = $this->client->request('GET', '/admin/login');
        $form = $crawler->selectButton('Entrar')->form([
            'email' => 'admin@example.com',
            'password' => 'adminpass123',
        ]);
        $this->client->submit($form);

        $this->assertResponseRedirects('/admin');
        $this->client->followRedirect();
        $this->assertResponseIsSuccessful();
    }

    public function testBusinessAccountCannotLogIntoAdminPanel(): void
    {
        // `app_admin_provider` solo busca en `AdminUser`, nunca en `Business`: son
        // providers y firewalls completamente separados (ver security.yaml).
        $this->createBusiness('negocio-no-admin@example.com', 'password123');

        $crawler = $this->client->request('GET', '/admin/login');
        $form = $crawler->selectButton('Entrar')->form([
            'email' => 'negocio-no-admin@example.com',
            'password' => 'password123',
        ]);
        $this->client->submit($form);

        $this->assertResponseRedirects('/admin/login');
        $this->client->followRedirect();
        $this->assertStringContainsString('Credenciales no válidas', (string) $this->client->getResponse()->getContent());
    }

    public function testAdminCreatedBusinessMustSetUpPasswordBeforeLoggingIn(): void
    {
        $admin = $this->createAdmin('admin2@example.com', 'adminpass123');
        $this->client->loginUser($admin, 'admin');

        $crawler = $this->client->request('GET', '/admin/negocios/nuevo');
        $this->assertResponseIsSuccessful();

        $form = $crawler->selectButton('Crear negocio')->form([
            'admin_business[businessName]' => 'Negocio Activación',
            'admin_business[username]' => 'negocio_activacion',
            'admin_business[whatsapp]' => '2291234567',
        ]);
        $this->client->submit($form);

        $this->assertResponseIsSuccessful();
        $content = (string) $this->client->getResponse()->getContent();
        $this->assertStringContainsString('¡Negocio creado!', $content);

        $business = $this->em->getRepository(Business::class)->findOneBy(['username' => 'negocio_activacion']);
        $this->assertNotNull($business, 'El admin debe poder crear el negocio.');
        $this->assertFalse($business->isPasswordSet(), 'El negocio no debe tener contraseña hasta configurarla él mismo.');

        // Primer intento de login (solo con el usuario, sin contraseña real todavía): debe
        // desviarlo a configurar su cuenta, nunca rechazarlo como credenciales inválidas.
        $this->client->getCookieJar()->clear();
        $loginCrawler = $this->client->request('GET', '/login');
        $loginForm = $loginCrawler->selectButton('Entrar')->form([
            'identifier' => 'negocio_activacion',
            'password' => 'cualquier-cosa',
        ]);
        $this->client->submit($loginForm);
        $this->assertResponseRedirects('/negocio/configurar');
        $this->client->followRedirect();
        $this->assertStringContainsString('Configura tu cuenta', (string) $this->client->getResponse()->getContent());

        $setupForm = $this->client->getCrawler()->selectButton('Guardar y entrar a mi panel')->form([
            'password' => 'nuevacontrasena123',
            'password_confirm' => 'nuevacontrasena123',
            'recovery_key' => 'A7K2',
            'recovery_key_confirm' => 'A7K2',
        ]);
        $this->client->submit($setupForm);
        $this->assertResponseRedirects('/dashboard');

        $freshEm = static::getContainer()->get(EntityManagerInterface::class);
        $reloaded = $freshEm->getRepository(Business::class)->find($business->getId());
        $this->assertTrue($reloaded->isSetupComplete(), 'Tras el formulario, el negocio debe tener contraseña y clave de recuperación.');

        // Ahora sí debe poder volver a loguearse normalmente con la contraseña recién elegida.
        $this->client->getCookieJar()->clear();
        $loginCrawler = $this->client->request('GET', '/login');
        $loginForm = $loginCrawler->selectButton('Entrar')->form([
            'identifier' => 'negocio_activacion',
            'password' => 'nuevacontrasena123',
        ]);
        $this->client->submit($loginForm);
        $this->assertResponseRedirects('/dashboard');
    }

    public function testProgramLimitBlocksNewProgramCreation(): void
    {
        $business = $this->createBusiness('limite@example.com', 'password123');
        $business->setProgramLimit(1);
        $this->em->flush();
        $this->createProgram($business, requiredStamps: 5);

        $this->client->loginUser($business);

        $crawler = $this->client->request('GET', '/program/new');
        $form = $crawler->selectButton('Guardar programa')->form([
            'title' => 'Programa de más',
            'rewardDescription' => 'No debería crearse',
            'requiredStamps' => '5',
        ]);
        $this->client->submit($form);

        // Se vuelve a pintar el formulario (422) con el aviso, sin vaciar lo capturado.
        $this->assertResponseStatusCodeSame(422);
        $this->assertStringContainsString('Alcanzaste el límite', (string) $this->client->getResponse()->getContent());

        $count = $this->em->getRepository(RewardProgram::class)->count(['business' => $business]);
        $this->assertSame(1, $count, 'No debe crearse un segundo programa al estar en el límite.');
    }

    public function testProgramLimitBlocksReactivationEvenIfArchivedBeforeLimit(): void
    {
        $business = $this->createBusiness('limite-reactivar@example.com', 'password123');
        $this->createProgram($business, requiredStamps: 5); // Programa activo.
        $archived = $this->createProgram($business, requiredStamps: 5, active: false); // Se archivó antes de tener límite.

        $business->setProgramLimit(1);
        $this->em->flush();

        $this->client->loginUser($business);

        // El cliente de pruebas necesita una petición real previa para que `getRequest()`
        // (usado por `csrfToken()`) tenga algo que devolver (ver `CriticalFlowsTest::stampCard()`).
        // Tiene que ser `/dashboard/programas` (no `/dashboard`): ese token solo se genera y
        // persiste en sesión cuando Twig realmente lo renderiza vía `csrf_token(...)`, y la
        // cuadrícula de programas vive ahí desde que se separó del resumen.
        $this->client->request('GET', '/dashboard/programas');
        $token = $this->csrfToken('program_archive_' . $archived->getId());
        $this->client->request('POST', '/program/' . $archived->getId() . '/archive', ['_token' => $token]);

        $this->assertResponseRedirects('/dashboard');
        $this->client->followRedirect();
        $this->assertStringContainsString('No puedes reactivar', (string) $this->client->getResponse()->getContent());

        $reloaded = $this->em->getRepository(RewardProgram::class)->find($archived->getId());
        $this->assertFalse($reloaded->isActive(), 'El programa debe seguir archivado: la reactivación debe bloquearse por el límite.');
    }

    public function testSuspendedBusinessCannotLogInFresh(): void
    {
        $business = $this->createBusiness('suspendido@example.com', 'password123');
        $business->setSuspended(true);
        $this->em->flush();

        $crawler = $this->client->request('GET', '/login');
        $form = $crawler->selectButton('Entrar')->form([
            'identifier' => $business->getUsername(),
            'password' => 'password123',
        ]);
        $this->client->submit($form);

        $this->assertResponseRedirects('/login');
        $this->client->followRedirect();
        $this->assertStringContainsString(
            'Tu cuenta está suspendida',
            (string) $this->client->getResponse()->getContent(),
        );
    }

    public function testSuspendedBusinessCannotReauthenticateViaRememberMe(): void
    {
        $business = $this->createBusiness('suspendido-rm@example.com', 'password123');

        $crawler = $this->client->request('GET', '/login');
        $form = $crawler->selectButton('Entrar')->form([
            'identifier' => $business->getUsername(),
            'password' => 'password123',
        ]);
        $form['_remember_me']->tick();
        $this->client->submit($form);
        $this->assertResponseRedirects('/dashboard');

        $rememberMeCookie = $this->client->getCookieJar()->get('REMEMBERME');
        $this->assertNotNull($rememberMeCookie, 'El login con "Recordar sesión" debe dejar una cookie REMEMBERME.');

        // Simula una sesión nueva (p. ej. el navegador se cerró) conservando solo la
        // cookie de remember-me, para forzar el re-login vía `RememberMeAuthenticator`
        // en vez de la restauración normal de sesión por `ContextListener`: es
        // justamente la ruta que un chequeo manual dentro de `authenticate()` NO cubre
        // (ver `BusinessUserChecker`).
        $this->client->getCookieJar()->clear();
        $this->client->getCookieJar()->set($rememberMeCookie);

        // Suspende la cuenta como lo haría el admin, con el negocio ya "desconectado".
        $toSuspend = $this->em->getRepository(Business::class)->find($business->getId());
        $toSuspend->setSuspended(true);
        $this->em->flush();

        $this->client->request('GET', '/dashboard');
        $this->assertResponseRedirects('/login');
    }

    /**
     * El motivo de suspensión ya no es un `<input>` suelto junto al botón: vive en un
     * modal (`[data-modal]`/`data-modal-open`, ver `app-base.js`) que se abre al hacer
     * clic en "Suspender negocio". Confirma que el formulario sigue llegando al backend
     * con el motivo, y que tras suspender se ofrece "Reactivar" en vez del modal.
     */
    public function testAdminSuspendsBusinessViaModalWithReason(): void
    {
        $this->createAdmin('admin-suspende@example.com', 'adminpass123');
        $business = $this->createBusiness('a-suspender@example.com', 'password123');

        $this->client->loginUser($this->em->getRepository(AdminUser::class)->findOneBy(['email' => 'admin-suspende@example.com']), 'admin');

        $crawler = $this->client->request('GET', '/admin/negocios/' . $business->getId() . '/editar');
        $this->assertResponseIsSuccessful();
        $content = (string) $this->client->getResponse()->getContent();
        $this->assertStringContainsString('data-modal-open="suspendModal"', $content);
        $this->assertStringContainsString('id="suspendModal"', $content);
        $this->assertStringContainsString('Confirmar suspensión', $content);

        $form = $crawler->filter('#suspendModal form')->form([
            'reason' => 'Falta de pago',
        ]);
        $this->client->submit($form);
        $this->assertResponseRedirects('/admin');

        $reloaded = $this->em->getRepository(Business::class)->find($business->getId());
        $this->assertTrue($reloaded->isSuspended());
        $this->assertSame('Falta de pago', $reloaded->getDeactivationReason());

        $this->client->request('GET', '/admin/negocios/' . $business->getId() . '/editar');
        $afterContent = (string) $this->client->getResponse()->getContent();
        $this->assertStringContainsString('Reactivar negocio', $afterContent);
        $this->assertStringNotContainsString('data-modal-open="suspendModal"', $afterContent);
    }

    public function testAdminWithBlankPasswordIsRedirectedToSetPasswordOnLogin(): void
    {
        $this->createAdminWithBlankPassword('bootstrap@example.com');

        $crawler = $this->client->request('GET', '/admin/login');
        $form = $crawler->selectButton('Entrar')->form([
            'email' => 'bootstrap@example.com',
            'password' => 'lo-que-sea',
        ]);
        $this->client->submit($form);

        $this->assertResponseRedirects('/admin/configurar-password');
        $this->client->followRedirect();
        $this->assertStringContainsString('Crea tu contraseña', (string) $this->client->getResponse()->getContent());
        $this->assertStringContainsString('bootstrap@example.com', (string) $this->client->getResponse()->getContent());
    }

    public function testSettingPasswordLogsInAndPersistsHash(): void
    {
        $admin = $this->createAdminWithBlankPassword('bootstrap2@example.com');

        // Entra con contraseña vacía para que `AdminAuthenticator` deje el correo en sesión,
        // igual que haría un usuario real llegando por primera vez.
        $crawler = $this->client->request('GET', '/admin/login');
        $form = $crawler->selectButton('Entrar')->form([
            'email' => 'bootstrap2@example.com',
            'password' => '',
        ]);
        $this->client->submit($form);
        $this->assertResponseRedirects('/admin/configurar-password');

        $setCrawler = $this->client->request('GET', '/admin/configurar-password');
        $setForm = $setCrawler->selectButton('Guardar y entrar al panel')->form([
            'password' => 'contrasenaNueva123',
            'password_confirm' => 'contrasenaNueva123',
        ]);
        $this->client->submit($setForm);

        $this->assertResponseRedirects('/admin');
        $this->client->followRedirect();
        $this->assertResponseIsSuccessful();

        $reloaded = $this->em->getRepository(AdminUser::class)->find($admin->getId());
        $this->assertTrue($reloaded->isPasswordSet(), 'La contraseña debe quedar configurada tras el formulario.');

        // Y debe poder volver a loguearse normalmente con la contraseña recién elegida.
        $this->client->getCookieJar()->clear();
        $loginCrawler = $this->client->request('GET', '/admin/login');
        $loginForm = $loginCrawler->selectButton('Entrar')->form([
            'email' => 'bootstrap2@example.com',
            'password' => 'contrasenaNueva123',
        ]);
        $this->client->submit($loginForm);
        $this->assertResponseRedirects('/admin');
    }

    public function testSetPasswordPageRedirectsToLoginWithoutPriorAttempt(): void
    {
        // Visitar `/admin/configurar-password` directamente, sin haber intentado antes
        // loguearse con una cuenta sin contraseña, no debe dejar crear una a ciegas.
        $this->createAdminWithBlankPassword('directo@example.com');

        $this->client->request('GET', '/admin/configurar-password');
        $this->assertResponseRedirects('/admin/login');
    }

    public function testAdminAccountUpdateChangesEmailAndPassword(): void
    {
        $admin = $this->createAdmin('cuenta@example.com', 'passwordOriginal');
        $this->client->loginUser($admin, 'admin');

        $crawler = $this->client->request('GET', '/admin/cuenta');
        $form = $crawler->selectButton('Guardar cambios')->form([
            'email' => 'cuenta-nueva@example.com',
            'current_password' => 'passwordOriginal',
            'password' => 'passwordNuevo123',
            'password_confirm' => 'passwordNuevo123',
        ]);
        $this->client->submit($form);

        $this->assertResponseRedirects('/admin/cuenta');
        $this->client->followRedirect();
        $this->assertStringContainsString('se actualizó correctamente', (string) $this->client->getResponse()->getContent());

        $reloaded = $this->em->getRepository(AdminUser::class)->find($admin->getId());
        $this->assertSame('cuenta-nueva@example.com', $reloaded->getEmail());

        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);
        $this->assertTrue($hasher->isPasswordValid($reloaded, 'passwordNuevo123'));
    }

    public function testAdminAccountUpdateKeepsPasswordWhenBlank(): void
    {
        $admin = $this->createAdmin('cuenta2@example.com', 'passwordOriginal');
        $this->client->loginUser($admin, 'admin');

        $crawler = $this->client->request('GET', '/admin/cuenta');
        $form = $crawler->selectButton('Guardar cambios')->form([
            'email' => 'cuenta2@example.com',
            'current_password' => 'passwordOriginal',
            'password' => '',
            'password_confirm' => '',
        ]);
        $this->client->submit($form);

        $this->assertResponseRedirects('/admin/cuenta');

        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);
        $reloaded = $this->em->getRepository(AdminUser::class)->find($admin->getId());
        $this->assertTrue($hasher->isPasswordValid($reloaded, 'passwordOriginal'), 'La contraseña original debe conservarse al dejar el campo vacío.');
    }

    public function testAdminAccountUpdateRejectsDuplicateEmail(): void
    {
        $this->createAdmin('existente@example.com', 'password123');
        $admin = $this->createAdmin('cuenta3@example.com', 'password123');
        $this->client->loginUser($admin, 'admin');

        $crawler = $this->client->request('GET', '/admin/cuenta');
        $form = $crawler->selectButton('Guardar cambios')->form([
            'email' => 'existente@example.com',
            'current_password' => 'password123',
        ]);
        $this->client->submit($form);

        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('Ya existe otro administrador', (string) $this->client->getResponse()->getContent());

        $reloaded = $this->em->getRepository(AdminUser::class)->find($admin->getId());
        $this->assertSame('cuenta3@example.com', $reloaded->getEmail(), 'El correo no debe cambiar si ya existe otro admin con el nuevo valor.');
    }

    public function testAdminAccountUpdateRejectsMismatchedPasswordConfirmation(): void
    {
        $admin = $this->createAdmin('cuenta4@example.com', 'passwordOriginal');
        $this->client->loginUser($admin, 'admin');

        $crawler = $this->client->request('GET', '/admin/cuenta');
        $form = $crawler->selectButton('Guardar cambios')->form([
            'email' => 'cuenta4@example.com',
            'current_password' => 'passwordOriginal',
            'password' => 'algoNuevo123',
            'password_confirm' => 'otraCosa456',
        ]);
        $this->client->submit($form);

        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('no coinciden', (string) $this->client->getResponse()->getContent());

        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);
        $reloaded = $this->em->getRepository(AdminUser::class)->find($admin->getId());
        $this->assertTrue($hasher->isPasswordValid($reloaded, 'passwordOriginal'), 'La contraseña no debe cambiar si la confirmación no coincide.');
    }

    public function testAdminAccountUpdateRejectsWrongCurrentPassword(): void
    {
        // Evita que alguien con la sesión abierta (pero sin saber la contraseña) cambie
        // el correo o la contraseña de acceso del admin.
        $admin = $this->createAdmin('cuenta5@example.com', 'passwordOriginal');
        $this->client->loginUser($admin, 'admin');

        $crawler = $this->client->request('GET', '/admin/cuenta');
        $form = $crawler->selectButton('Guardar cambios')->form([
            'email' => 'secuestrada@example.com',
            'current_password' => 'noEsLaCorrecta',
        ]);
        $this->client->submit($form);

        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('contraseña actual no es correcta', (string) $this->client->getResponse()->getContent());

        $reloaded = $this->em->getRepository(AdminUser::class)->find($admin->getId());
        $this->assertSame('cuenta5@example.com', $reloaded->getEmail(), 'El correo no debe cambiar si la contraseña actual es incorrecta.');
    }

    private function createAdmin(string $email, string $plainPassword): AdminUser
    {
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);

        $admin = new AdminUser();
        $admin->setEmail($email);
        $admin->setPassword($hasher->hashPassword($admin, $plainPassword));

        $this->em->persist($admin);
        $this->em->flush();

        return $admin;
    }

    /**
     * Admin recién dado de alta sin contraseña utilizable (ver `CreateAdminCommand` con
     * contraseña vacía): `AdminAuthenticator` debe detectarlo y mandarlo a
     * `/admin/configurar-password` en el primer intento de login.
     */
    private function createAdminWithBlankPassword(string $email): AdminUser
    {
        $admin = new AdminUser();
        $admin->setEmail($email);
        $admin->setPassword('');

        $this->em->persist($admin);
        $this->em->flush();

        return $admin;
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

    private function createProgram(Business $business, int $requiredStamps, bool $active = true): RewardProgram
    {
        $program = new RewardProgram();
        $program->setBusiness($business);
        $program->setTitle('Programa ' . substr(md5(uniqid('', true)), 0, 6));
        $program->setRewardDescription('Recompensa de prueba');
        $program->setRequiredStamps($requiredStamps);
        $program->setOneStampPerDay(false);
        $program->setIsActive($active);

        $this->em->persist($program);
        $this->em->flush();

        return $program;
    }

    /**
     * Ver `CriticalFlowsTest::csrfToken()` para la explicación de por qué hace falta
     * empujar manualmente la última petición al `RequestStack`.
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
}
