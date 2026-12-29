<?php

namespace App\Tests\Unit;

use App\Util\PhoneNumber;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Teléfonos de México (`App\Util\PhoneNumber`): para GUARDAR, únicamente 10 dígitos sin código
 * de país ni signos (`isValid`); para BUSCAR se tolera lo escrito (`normalize`).
 */
class PhoneNumberTest extends TestCase
{
    // ---------------------------------------------------------------- isValid (guardar)

    public function testAcceptsExactlyTenDigits(): void
    {
        $this->assertTrue(PhoneNumber::isValid('2291234567'));
        // Un número de 10 dígitos que empieza con 52 es válido tal cual.
        $this->assertTrue(PhoneNumber::isValid('5212345678'));
    }

    #[DataProvider('notStorablePhones')]
    public function testRejectsSignsCountryCodeAndOtherLengths(?string $input): void
    {
        $this->assertFalse(PhoneNumber::isValid($input));
    }

    /** @return iterable<string, array{?string}> */
    public static function notStorablePhones(): iterable
    {
        yield 'vacío' => [''];
        yield 'null' => [null];
        yield '9 dígitos' => ['229123456'];
        yield '11 dígitos' => ['22912345678'];
        yield 'con espacios' => ['229 123 4567'];
        yield 'con guiones' => ['229-123-4567'];
        yield 'con paréntesis' => ['(229)1234567'];
        yield 'con +52' => ['+522291234567'];
        yield 'con 52 sin +' => ['522291234567'];
        yield 'con salto de línea' => ["2291234567\n"];
        yield 'texto' => ['sin numero'];
    }

    // ---------------------------------------------------------------- normalize (buscar)

    #[DataProvider('searchablePhones')]
    public function testNormalizeForSearchingToleratesFormatAndCountryCode(string $input, string $expected): void
    {
        $this->assertSame($expected, PhoneNumber::normalize($input));
    }

    /** @return iterable<string, array{string, string}> */
    public static function searchablePhones(): iterable
    {
        yield '10 dígitos' => ['2291234567', '2291234567'];
        yield 'con espacios y guiones' => ['229 123-45 67', '2291234567'];
        yield 'con paréntesis' => ['(229) 123 4567', '2291234567'];
        yield 'con +52' => ['+52 229 123 4567', '2291234567'];
        yield 'con 52 sin +' => ['522291234567', '2291234567'];
        yield 'celular antiguo +52 1' => ['+52 1 229 123 4567', '2291234567'];
        yield 'empieza con 52 pero son 10 dígitos' => ['5212345678', '5212345678'];
    }

    #[DataProvider('notPhones')]
    public function testNormalizeReturnsNullWhenItIsNotATenDigitPhone(?string $input): void
    {
        $this->assertNull(PhoneNumber::normalize($input));
    }

    /** @return iterable<string, array{?string}> */
    public static function notPhones(): iterable
    {
        yield 'vacío' => [''];
        yield 'null' => [null];
        yield '9 dígitos' => ['229123456'];
        yield '11 dígitos' => ['22912345678'];
        yield 'código de otro país' => ['+1 305 123 4567'];
        yield 'texto' => ['sin numero'];
    }
}
