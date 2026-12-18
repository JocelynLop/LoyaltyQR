<?php

namespace App\Tests\Unit;

use App\Entity\Business;
use App\Entity\Customer;
use App\Entity\LoyaltyCard;
use App\Entity\RewardProgram;
use App\Service\BrandThemeService;
use PHPUnit\Framework\TestCase;

/**
 * Pruebas unitarias para `BrandThemeService`.
 *
 * Verifica:
 * - Renderizado de iconos SVG y respaldo automático a `'check'` ante claves desconocidas.
 * - Normalización de teléfonos mexicanos/internacionales para enlaces `wa.me`.
 * - Interpolación de todas las variables de la plantilla de WhatsApp.
 * - Validación estricta de colores hexadecimales `#RRGGBB`.
 * - Color de texto legible (`--lq-on-brand`) según qué tan claro/oscuro sea el primario/secundario.
 */
class BrandThemeServiceTest extends TestCase
{
    private BrandThemeService $service;

    protected function setUp(): void
    {
        $this->service = new BrandThemeService();
    }

    public function testRenderIconSvgFallsBackToCheckForUnknownIcon(): void
    {
        $svg = $this->service->getIconSvg('coffee', 'custom-icon');
        $this->assertStringContainsString('class="custom-icon"', $svg);
        $this->assertStringContainsString('<svg', $svg);

        $fallback = $this->service->getIconSvg('nonexistent');
        $this->assertStringContainsString('M20 6L9 17l-5-5', $fallback);
    }

    public function testNormalizePhoneForWhatsappAddsDefaultCountryCodeForTenDigits(): void
    {
        $this->assertSame('525512345678', $this->service->normalizePhoneForWhatsapp('55-1234-5678', '52'));
        $this->assertSame('15551234567', $this->service->normalizePhoneForWhatsapp('+1 (555) 123-4567', '52'));
        $this->assertSame('525512345678', $this->service->normalizePhoneForWhatsapp('525512345678', '52'));
        $this->assertNull($this->service->normalizePhoneForWhatsapp('1234', '52'));
    }

    public function testBuildWhatsappPayloadInterpolatesVariables(): void
    {
        $business = (new Business())
            ->setBusinessName('Café Sol')
            ->setWhatsappCountryCode('52')
            ->setWhatsappTemplate('Hola {cliente}, tienes {sellos}/{meta} en {programa} ({negocio}). Premio: {premio}. Faltan {faltan}.');

        $program = (new RewardProgram())
            ->setTitle('Café Frecuente')
            ->setRewardDescription('1 Capuchino')
            ->setRequiredStamps(10);

        $customer = (new Customer())
            ->setName('Ana Pérez')
            ->setPhone('5511223344')
            ->setEmail('ana@example.com');

        $card = (new LoyaltyCard())
            ->setBusiness($business)
            ->setProgram($program)
            ->setCustomer($customer)
            ->setCurrentStamps(7);

        $payload = $this->service->buildWhatsappPayload($business, $card);

        $this->assertNotNull($payload);
        $this->assertSame('525511223344', $payload['phone']);
        $this->assertSame(
            'Hola Ana Pérez, tienes 7/10 en Café Frecuente (Café Sol). Premio: 1 Capuchino. Faltan 3.',
            $payload['message'],
        );
        $this->assertStringStartsWith('https://wa.me/525511223344?text=', $payload['url']);
    }

    public function testBuildRedeemCodeWhatsappPayloadIncludesCodeAndFiveMinuteNotice(): void
    {
        $business = (new Business())
            ->setBusinessName('Café Sol')
            ->setWhatsappCountryCode('52');

        $program = (new RewardProgram())
            ->setTitle('Café Frecuente')
            ->setRewardDescription('1 Capuchino gratis')
            ->setRequiredStamps(5);

        $customer = (new Customer())
            ->setName('Ana Pérez')
            ->setPhone('2291234567');

        $card = (new LoyaltyCard())
            ->setBusiness($business)
            ->setProgram($program)
            ->setCustomer($customer);

        $payload = $this->service->buildRedeemCodeWhatsappPayload($business, $card, '482915');

        $this->assertNotNull($payload);
        $this->assertSame('522291234567', $payload['phone']);
        $this->assertStringContainsString('482915', $payload['message']);
        $this->assertStringContainsString('5 minutos', $payload['message']);
        $this->assertStringContainsString('Ana Pérez', $payload['message']);
        $this->assertStringContainsString('Café Sol', $payload['message']);
        $this->assertStringStartsWith('https://wa.me/522291234567?text=', $payload['url']);
    }

    public function testIsValidHexColor(): void
    {
        $this->assertTrue($this->service->isValidHexColor('#1e3a8a'));
        $this->assertTrue($this->service->isValidHexColor('#AABBCC'));
        $this->assertFalse($this->service->isValidHexColor('#123'));
        $this->assertFalse($this->service->isValidHexColor('red'));
        $this->assertFalse($this->service->isValidHexColor(null));
    }

    public function testResolveOnBrandTextColorUsesWhiteForDarkBrandColors(): void
    {
        $this->assertSame('#ffffff', $this->service->resolveOnBrandTextColor('#1e3a8a', '#3b82f6'));
        $this->assertSame('#ffffff', $this->service->resolveOnBrandTextColor('#0f172a'));
    }

    public function testResolveOnBrandTextColorUsesDarkTextForLightBrandColors(): void
    {
        $this->assertSame('#0f172a', $this->service->resolveOnBrandTextColor('#ffffff', '#ffffff'));
        $this->assertSame('#0f172a', $this->service->resolveOnBrandTextColor('#f5f5f5'));
    }

    public function testResolveOnBrandTextColorAveragesPrimaryAndSecondary(): void
    {
        // Primario oscuro + secundario blanco: el promedio debe decidir según el punto medio,
        // no solo el primario, porque el degradado real mezcla ambos visualmente.
        $this->assertSame('#0f172a', $this->service->resolveOnBrandTextColor('#1e3a8a', '#ffffff'));
    }

    public function testResolveOnBrandTextColorFallsBackForInvalidPrimary(): void
    {
        $this->assertSame('#ffffff', $this->service->resolveOnBrandTextColor(null));
        $this->assertSame('#ffffff', $this->service->resolveOnBrandTextColor('not-a-color'));
    }
}
