<?php

namespace App\Tests\Functional;

use App\Controller\Admin\SubscriptionController;
use App\Entity\AdminUser;
use App\Entity\Business;
use App\Entity\Customer;
use App\Entity\LoyaltyCard;
use App\Entity\Plan;
use App\Entity\RewardProgram;
use App\Service\CustomerDeviceService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Regresiones de los 5 problemas encontrados en la QA completa en navegador (2026-12-28):
 * 1. Resumen: "+1 Sello"/canje regresan a `/dashboard?q=&page=` sin perder búsqueda ni página.
 * 2. Sexo: el registro guarda `F`/`M`/`O`; Analíticas y el detalle del cliente lo interpretan.
 * 3. Planes retirados: no se ofrecen al dar de alta un negocio (sí el plan actual al editar).
 * 4. Sesiones: la cookie del cliente no reemplaza la sesión del negocio, cerrar sesión en un
 *    panel no cierra el otro y un cliente que abre `/dashboard` va al login (no 403).
 * 5. Escáner: buscar por teléfono a un cliente con varias tarjetas lista todas para elegir.
 * Y los 2 hallazgos de la segunda QA completa: "Pagado" sumaba meses desbordando (31/03 + 1
 * = 01/05) y el buscador del admin no encontraba por número de cuenta (`LQ-00001`).
 *
 * Usa `loyalty_qr_test` (ver `CriticalFlowsTest` para la convención de aislamiento).
 */
class RevisionQaFixesTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private int $phoneSeq = 0;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);

        $conn = $this->em->getConnection();
        $conn->executeStatement('SET FOREIGN_KEY_CHECKS=0');
        foreach (['customer_device', 'stamp_transaction', 'loyalty_card', 'reward_program', 'customer', 'business', 'plan', 'admin_user'] as $table) {
            $conn->executeStatement("TRUNCATE TABLE {$table}");
        }
        $conn->executeStatement('SET FOREIGN_KEY_CHECKS=1');
    }

    // ---------------------------------------------------------------- 1. Resumen

    public function testSummaryKeepsSearchAndPageAfterStamping(): void
    {
        $business = $this->createBusiness('resumen-regreso@example.com');
        $program = $this->createProgram($business);
        for ($i = 1; $i <= 12; $i++) {
            $this->createCard($business, $program, sprintf('Cliente Regreso %02d', $i));
        }
        $this->client->loginUser($business);

        // La carga inicial respeta ?q= y ?page= (antes siempre era página 1 sin búsqueda).
        $crawler = $this->client->request('GET', '/dashboard?q=Regreso&page=2');
        $this->assertResponseIsSuccessful();
        $this->assertSame('Regreso', $crawler->filter('#dashCardsSearch')->attr('value'));
        $this->assertSame('2', $crawler->filter('#dashCardsLiveSection')->attr('data-page'));
        $this->assertCount(2, $crawler->filter('#dashCardsLiveContainer tr[data-card-id]'));

        // El formulario de "+1 Sello" regresa a la misma búsqueda y página.
        $form = $crawler->filter('#dashCardsLiveContainer form.dash-inline-form')->first()->form();
        $this->assertSame('/dashboard?q=Regreso&page=2', $form->get('redirect_to')->getValue());

        $this->client->submit($form);
        $this->assertResponseRedirects('/dashboard?q=Regreso&page=2');

        // Sin búsqueda y en la página 1 el regreso es `/dashboard` limpio.
        $crawler = $this->client->request('GET', '/dashboard');
        $form = $crawler->filter('#dashCardsLiveContainer form.dash-inline-form')->first()->form();
        $this->assertSame('/dashboard', $form->get('redirect_to')->getValue());

        // El HTML del polling (`live-data`) también trae el regreso con búsqueda y página.
        $this->client->request('GET', '/dashboard/live-data?q=Regreso&page=2');
        $json = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertStringContainsString('value="/dashboard?q=Regreso&amp;page=2"', $json['cardsHtml']);
    }

    // ---------------------------------------------------------------- 2. Sexo

    public function testSexCodesAreLabelledInAnalyticsAndCustomerDetail(): void
    {
        $business = $this->createBusiness('sexo-analiticas@example.com');
        $business->setAskSex('optional');
        $program = $this->createProgram($business);
        foreach (['F', 'F', 'M', 'O', null, 'female'] as $i => $sex) {
            $card = $this->createCard($business, $program, 'Cliente Sexo ' . $i);
            $card->getCustomer()->setSex($sex);
        }
        $this->em->flush();
        $this->client->loginUser($business);

        $crawler = $this->client->request('GET', '/dashboard/analiticas');
        $this->assertResponseIsSuccessful();
        $data = json_decode($crawler->filter('#an-chart-data')->text(), true, 512, JSON_THROW_ON_ERROR);
        $counts = array_combine($data['sexLabels'], $data['sexCounts']);
        // `F` + el valor antiguo `female` cuentan como Mujer (antes todo caía en "Otro").
        $this->assertSame(['Mujer' => 3, 'Hombre' => 1, 'Otro' => 1, 'No especificado' => 1], $counts);

        $customer = $this->em->getRepository(Customer::class)->findOneBy(['name' => 'Cliente Sexo 0']);
        $crawler = $this->client->request('GET', '/dashboard/clientes/' . $customer->getId());
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('Femenino', $crawler->filter('main')->text());
    }

    public function testPortalOnlyStoresKnownSexCodes(): void
    {
        $business = $this->createBusiness('sexo-portal@example.com');
        $business->setAskSex('optional');
        $program = $this->createProgram($business);

        $crawler = $this->client->request('GET', '/p/' . $program->getQrToken());
        $form = $crawler->selectButton('Obtener mi tarjeta')->form();
        // Valor fuera de la lista (petición manipulada): el cliente se registra, el sexo no se guarda.
        $this->client->request('POST', '/p/' . $program->getQrToken(), [
            '_token' => $form['_token']->getValue(),
            'name' => 'Cliente Sexo Raro',
            'phone' => '5590000001',
            'sex' => 'cualquier-cosa',
        ]);
        $this->assertResponseRedirects();

        $this->em->clear();
        $customer = $this->em->getRepository(Customer::class)->findOneBy(['phone' => '5590000001']);
        $this->assertNotNull($customer);
        $this->assertNull($customer->getSex());
    }

    // ---------------------------------------------------------------- 3. Planes retirados

    public function testRetiredPlansAreNotOfferedExceptTheCurrentOne(): void
    {
        $admin = $this->createAdmin('admin-planes@example.com');
        $active = $this->createPlan('Plan Vigente', true);
        $retired = $this->createPlan('Plan Retirado', false);

        $this->client->loginUser($admin, 'admin');

        // Alta: solo el plan vigente.
        $crawler = $this->client->request('GET', '/admin/negocios/nuevo');
        $this->assertResponseIsSuccessful();
        $options = $crawler->filter('select[name="admin_business[plan]"] option')->each(static fn ($o) => $o->text());
        $this->assertTrue($this->containsText($options, 'Plan Vigente'));
        $this->assertFalse($this->containsText($options, 'Plan Retirado'));

        // Edición de un negocio que ya tiene el plan retirado: se conserva (marcado "retirado").
        $business = $this->createBusiness('negocio-plan-retirado@example.com');
        $business->setPlan($retired);
        $this->em->flush();

        $crawler = $this->client->request('GET', '/admin/negocios/' . $business->getId() . '/editar');
        $this->assertResponseIsSuccessful();
        $select = $crawler->filter('select[name="admin_business[plan]"]');
        $options = $select->filter('option')->each(static fn ($o) => $o->text());
        $this->assertTrue($this->containsText($options, 'Plan Retirado'), implode(' | ', $options));
        $this->assertTrue($this->containsText($options, '· retirado'), implode(' | ', $options));
        $this->assertSame((string) $retired->getId(), $select->filter('option[selected]')->attr('value'));

        // Guardar sin cambiar el plan no se lo quita.
        $form = $crawler->selectButton('Guardar cambios')->form();
        $this->client->submit($form);
        $this->assertResponseRedirects('/admin');
        $this->em->clear();
        $reloaded = $this->em->getRepository(Business::class)->find($business->getId());
        $this->assertSame($retired->getId(), $reloaded->getPlan()?->getId());
        $this->assertNotNull($active->getId());
    }

    // ---------------------------------------------------------------- 4. Sesiones

    public function testCustomerDeviceCookieDoesNotReplaceBusinessSession(): void
    {
        $business = $this->createBusiness('negocio-cookie@example.com');
        $program = $this->createProgram($business);
        $card = $this->createCard($business, $program, 'Cliente Cookie');

        $this->client->loginUser($business);
        $this->setDeviceCookieFor($card->getCustomer());

        // Antes: la cookie re-autenticaba como cliente en cada petición y esto daba 403.
        $this->client->request('GET', '/dashboard');
        $this->assertResponseIsSuccessful();
        $this->client->request('GET', '/dashboard/clientes');
        $this->assertResponseIsSuccessful();
    }

    public function testBusinessRegisteringACustomerKeepsItsSession(): void
    {
        $business = $this->createBusiness('negocio-registra@example.com');
        $program = $this->createProgram($business);
        $this->client->loginUser($business);

        $crawler = $this->client->request('GET', '/p/' . $program->getQrToken());
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('sesión de negocio abierta', (string) $this->client->getResponse()->getContent());

        $form = $crawler->selectButton('Obtener mi tarjeta')->form([
            'name' => 'Cliente Mostrador',
            'phone' => '5590000002',
        ]);
        $this->client->submit($form);
        $this->assertResponseRedirects();
        $this->assertNull(
            $this->client->getCookieJar()->get(CustomerDeviceService::COOKIE_NAME),
            'No debe dejarse la cookie del cliente en el navegador del negocio.'
        );
        $this->client->followRedirect();
        $this->assertStringContainsString('Cliente registrado', (string) $this->client->getResponse()->getContent());

        $this->assertSame(1, $this->em->getRepository(LoyaltyCard::class)->count(['business' => $business]));

        $this->client->request('GET', '/dashboard');
        $this->assertResponseIsSuccessful();
    }

    public function testCustomerAccessIsRefusedWhileABusinessIsLoggedIn(): void
    {
        $business = $this->createBusiness('negocio-acceso@example.com');
        $program = $this->createProgram($business);
        $this->createCard($business, $program, 'Cliente Acceso');
        $this->client->loginUser($business);

        $this->client->request('GET', '/acceso');
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('sesión de negocio abierta', (string) $this->client->getResponse()->getContent());

        $this->client->request('GET', '/dashboard');
        $this->assertResponseIsSuccessful();
    }

    public function testCustomerOpeningTheBusinessPanelIsSentToLogin(): void
    {
        $business = $this->createBusiness('negocio-panel@example.com');
        $program = $this->createProgram($business);
        $card = $this->createCard($business, $program, 'Cliente Curioso');

        $this->client->loginUser($card->getCustomer());
        $this->client->request('GET', '/dashboard');
        $this->assertResponseRedirects('/login');
        $this->client->followRedirect();
        $this->assertStringContainsString('panel de negocio', (string) $this->client->getResponse()->getContent());

        // Un negocio autenticado que abre algo ajeno sigue recibiendo 403.
        $other = $this->createBusiness('negocio-ajeno@example.com');
        $this->client->loginUser($other);
        $this->client->request('GET', '/program/' . $program->getId() . '/edit');
        $this->assertResponseStatusCodeSame(403);
    }

    public function testLoggingOutOfOnePanelKeepsTheOtherOne(): void
    {
        $this->createAdmin('admin-sesion@example.com');
        $business = $this->createBusiness('negocio-sesion@example.com');

        // Negocio y admin en el mismo navegador (misma sesión PHP), por los formularios reales.
        $this->loginBusinessByForm('negocio-sesion');
        $this->loginAdminByForm('admin-sesion@example.com');
        $this->client->request('GET', '/dashboard');
        $this->assertResponseIsSuccessful('Entrar como admin no debe cerrar la sesión del negocio.');

        // Salir como negocio no cierra el admin.
        $this->client->request('GET', '/logout');
        $this->client->request('GET', '/admin');
        $this->assertResponseIsSuccessful();
        $this->client->request('GET', '/dashboard');
        $this->assertResponseRedirects();

        // Salir como admin no cierra el negocio.
        $this->loginBusinessByForm('negocio-sesion');
        $this->client->request('GET', '/admin/logout');
        $this->client->request('GET', '/dashboard');
        $this->assertResponseIsSuccessful();

        // La suspensión corta al negocio, pero no al admin.
        $this->loginAdminByForm('admin-sesion@example.com');
        $this->em->getConnection()->executeStatement('UPDATE business SET suspended = 1 WHERE id = ?', [$business->getId()]);
        $this->client->request('GET', '/dashboard');
        $this->assertResponseRedirects('/negocio/suspendido');
        $this->client->request('GET', '/admin');
        $this->assertResponseIsSuccessful();
    }

    // ---------------------------------------------------------------- Hallazgos de la 2.ª QA

    /** Sumar meses no desborda al mes siguiente (antes 31/03 + 1 mes = 01/05). */
    public function testAddMonthsClampsToTheLastDayOfTheTargetMonth(): void
    {
        $cases = [
            ['2027-03-31 10:30', 1, '2027-04-30 10:30'],
            ['2027-01-31 10:30', 1, '2027-02-28 10:30'],
            ['2028-01-31 10:30', 1, '2028-02-29 10:30'], // bisiesto
            ['2027-01-31 10:30', 2, '2027-03-31 10:30'],
            ['2027-12-15 10:30', 1, '2028-01-15 10:30'], // cambio de año
            ['2027-08-31 10:30', 6, '2028-02-29 10:30'],
            ['2027-05-10 10:30', 12, '2028-05-10 10:30'],
        ];
        foreach ($cases as [$from, $months, $expected]) {
            $this->assertSame(
                $expected,
                SubscriptionController::addMonths(new \DateTimeImmutable($from), $months)->format('Y-m-d H:i'),
                sprintf('%s + %d mes(es)', $from, $months)
            );
        }
    }

    public function testMarkPaidExtendsFromTheEndOfMonthWithoutSkippingAMonth(): void
    {
        $admin = $this->createAdmin('admin-pagado@example.com');
        $business = $this->createBusiness('negocio-pagado@example.com');
        $year = (int) date('Y') + 2;
        $business->setSubscriptionExpiresAt(new \DateTimeImmutable("{$year}-03-31 12:00"));
        $this->em->flush();

        $this->client->loginUser($admin, 'admin');
        $crawler = $this->client->request('GET', '/admin/suscripciones');
        $form = $crawler->filter(sprintf('form[action="/admin/suscripciones/%d/pagado"]', $business->getId()))->form();
        $form['months'] = '1';
        $this->client->submit($form);
        $this->assertResponseRedirects('/admin/suscripciones');

        $this->em->clear();
        $reloaded = $this->em->getRepository(Business::class)->find($business->getId());
        $this->assertSame("{$year}-04-30", $reloaded->getSubscriptionExpiresAt()?->format('Y-m-d'));
    }

    public function testAdminCanSearchBusinessesByAccountNumber(): void
    {
        $admin = $this->createAdmin('admin-cuenta@example.com');
        $first = $this->createBusiness('negocio-cuenta-uno@example.com');
        $first->setCustomerNumber(sprintf('LQ-%05d', $first->getId()));
        $second = $this->createBusiness('negocio-cuenta-dos@example.com');
        $second->setCustomerNumber(sprintf('LQ-%05d', $second->getId()));
        $this->em->flush();

        $this->client->loginUser($admin, 'admin');
        $crawler = $this->client->request('GET', '/admin?q=' . $second->getCustomerNumber());
        $this->assertResponseIsSuccessful();
        $rows = $crawler->filter('tbody tr');
        $this->assertCount(1, $rows);
        $this->assertStringContainsString($second->getBusinessName(), $rows->text());
        // El número de cuenta se muestra bajo el nombre.
        $this->assertStringContainsString((string) $second->getCustomerNumber(), $rows->text());
    }

    // ---------------------------------------------------------------- 5. Escáner

    public function testScannerListsEveryCardOfACustomerFoundByPhone(): void
    {
        $business = $this->createBusiness('escaner-varias@example.com');
        $programA = $this->createProgram($business, 'Programa Café');
        $programB = $this->createProgram($business, 'Programa Pan');
        $cardA = $this->createCard($business, $programA, 'Cliente Dos Tarjetas');
        $cardB = new LoyaltyCard();
        $cardB->setBusiness($business);
        $cardB->setCustomer($cardA->getCustomer());
        $cardB->setProgram($programB);
        $this->em->persist($cardB);
        $this->em->flush();
        // Se crea antes de la primera petición: tras ella el kernel se reinicia y este EM ya no
        // conoce al negocio ni al programa.
        $single = $this->createCard($business, $programA, 'Cliente Una Tarjeta');
        $this->client->loginUser($business);

        $crawler = $this->client->request('GET', '/dashboard/escanear?code=' . $cardA->getCustomer()->getPhone());
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('varias tarjetas', $crawler->filter('main')->text());
        $links = $crawler->filter('.scan-choice-list a')->each(static fn ($a) => (string) $a->attr('href'));
        $this->assertCount(2, $links);
        $this->assertStringContainsString($cardA->getCardToken(), implode(' ', $links));
        $this->assertStringContainsString($cardB->getCardToken(), implode(' ', $links));

        // Elegir una abre esa tarjeta concreta con su botón de sello.
        $crawler = $this->client->request('GET', '/dashboard/escanear?code=' . $cardA->getCardToken());
        $this->assertStringContainsString('Programa Café', $crawler->filter('main')->text());
        $this->assertCount(0, $crawler->filter('.scan-choice-list'));

        // Un cliente con una sola tarjeta se sigue abriendo directo.
        $crawler = $this->client->request('GET', '/dashboard/escanear?code=' . $single->getCustomer()->getPhone());
        $this->assertCount(0, $crawler->filter('.scan-choice-list'));
        $this->assertStringContainsString('Cliente Una Tarjeta', $crawler->filter('main')->text());
    }

    // ---------------------------------------------------------------- Alta de programa (QA #3)

    /**
     * El `required` del HTML se salta con un POST directo: el servidor debe rechazar nombre o
     * recompensa vacíos (o solo espacios), no crear el programa y devolver el formulario con lo
     * que el negocio ya había escrito.
     */
    public function testProgramCannotBeCreatedWithEmptyTitleOrReward(): void
    {
        $business = $this->createBusiness('negocio-programa-vacio@example.com');
        $this->client->loginUser($business);

        foreach ([['   ', '1 café gratis'], ['Café Frecuente', ''], ['', '']] as [$title, $reward]) {
            $crawler = $this->client->request('GET', '/program/new');
            $form = $crawler->selectButton('Guardar programa')->form([
                'title' => $title,
                'rewardDescription' => $reward,
                'requiredStamps' => '7',
                'stampRule' => 'one_per_day',
            ]);
            $crawler = $this->client->submit($form);

            $this->assertResponseStatusCodeSame(422);
            $this->assertStringContainsString('Completa el nombre del programa y la recompensa.', $crawler->filter('.prog-flash--error')->text());
            // Se conserva lo capturado.
            $this->assertSame(trim($title), $crawler->filter('#progTitle')->attr('value'));
            $this->assertSame($reward, $crawler->filter('#progReward')->attr('value'));
            $this->assertSame('7', $crawler->filter('#progStamps')->attr('value'));
            $this->assertCount(1, $crawler->filter('input[name="stampRule"][value="one_per_day"][checked]'));
        }

        $this->assertSame(0, $this->em->getRepository(RewardProgram::class)->count([]));
    }

    /** Rechazado por el límite del plan: el formulario tampoco se vacía. */
    public function testProgramLimitRejectionKeepsTheTypedValues(): void
    {
        $business = $this->createBusiness('negocio-programa-limite@example.com');
        $business->setProgramLimit(1);
        $this->em->flush();
        $this->createProgram($business, 'Programa Existente');
        $this->client->loginUser($business);

        $crawler = $this->client->request('GET', '/program/new');
        $form = $crawler->selectButton('Guardar programa')->form([
            'title' => 'Segundo Programa',
            'rewardDescription' => 'Corte gratis',
        ]);
        $crawler = $this->client->submit($form);

        $this->assertResponseStatusCodeSame(422);
        $this->assertStringContainsString('Alcanzaste el límite de 1 programa(s)', $crawler->filter('.prog-flash--error')->text());
        $this->assertSame('Segundo Programa', $crawler->filter('#progTitle')->attr('value'));
        $this->assertSame('Corte gratis', $crawler->filter('#progReward')->attr('value'));
        $this->assertSame(1, $this->em->getRepository(RewardProgram::class)->count([]));
    }

    /** El alta válida sigue funcionando y guarda los valores recortados. */
    public function testValidProgramIsCreatedWithTrimmedValues(): void
    {
        $business = $this->createBusiness('negocio-programa-ok@example.com');
        $this->client->loginUser($business);

        $crawler = $this->client->request('GET', '/program/new');
        // GET: valores por defecto del formulario.
        $this->assertSame('', $crawler->filter('#progTitle')->attr('value'));
        $this->assertSame('10', $crawler->filter('#progStamps')->attr('value'));
        $this->assertCount(1, $crawler->filter('input[name="stampRule"][value="unlimited"][checked]'));

        $form = $crawler->selectButton('Guardar programa')->form([
            'title' => '  Café Frecuente  ',
            'rewardDescription' => ' 1 café gratis ',
            'requiredStamps' => '6',
        ]);
        $this->client->submit($form);
        $this->assertResponseRedirects('/dashboard');

        $program = $this->em->getRepository(RewardProgram::class)->findOneBy([]);
        $this->assertSame('Café Frecuente', $program->getTitle());
        $this->assertSame('1 café gratis', $program->getRewardDescription());
        $this->assertSame(6, $program->getRequiredStamps());
        $this->assertFalse($program->isOneStampPerDay());
    }

    // ---------------------------------------------------------------- helpers

    private function loginBusinessByForm(string $username): void
    {
        $crawler = $this->client->request('GET', '/login');
        $this->client->submit($crawler->selectButton('Entrar')->form([
            'identifier' => $username,
            'password' => 'password123',
        ]));
        $this->assertResponseRedirects();
    }

    private function loginAdminByForm(string $email): void
    {
        $crawler = $this->client->request('GET', '/admin/login');
        $this->client->submit($crawler->selectButton('Entrar')->form([
            'email' => $email,
            'password' => 'adminpass123',
        ]));
        $this->assertResponseRedirects();
    }

    private function setDeviceCookieFor(Customer $customer): void
    {
        $cookie = static::getContainer()->get(CustomerDeviceService::class)->issueCookie($customer, Request::create('/'));
        $this->client->getCookieJar()->set(new Cookie($cookie->getName(), (string) $cookie->getValue()));
    }

    /** @param list<string> $haystack */
    private function containsText(array $haystack, string $needle): bool
    {
        foreach ($haystack as $text) {
            if (str_contains($text, $needle)) {
                return true;
            }
        }

        return false;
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

    private function createPlan(string $name, bool $active): Plan
    {
        $plan = new Plan();
        $plan->setName($name);
        $plan->setMonthlyCost('99.00');
        $plan->setActive($active);
        $this->em->persist($plan);
        $this->em->flush();

        return $plan;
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

    private function createProgram(Business $business, ?string $title = null): RewardProgram
    {
        $program = new RewardProgram();
        $program->setBusiness($business);
        $program->setTitle($title ?? 'Programa ' . substr(md5(uniqid('', true)), 0, 6));
        $program->setRewardDescription('Recompensa de prueba');
        $program->setRequiredStamps(10);
        $program->setIsActive(true);
        $this->em->persist($program);
        $this->em->flush();

        return $program;
    }

    private function createCard(Business $business, RewardProgram $program, string $name): LoyaltyCard
    {
        $customer = new Customer();
        $customer->setName($name);
        $customer->setPhone(sprintf('55%08d', ++$this->phoneSeq));
        $this->em->persist($customer);

        $card = new LoyaltyCard();
        $card->setBusiness($business);
        $card->setCustomer($customer);
        $card->setProgram($program);
        $this->em->persist($card);
        $this->em->flush();

        return $card;
    }
}
