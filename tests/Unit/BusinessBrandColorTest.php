<?php

namespace App\Tests\Unit;

use App\Entity\Business;
use PHPUnit\Framework\TestCase;

/** Color de marca efectivo: única fuente del color por defecto (`Business::DEFAULT_PRIMARY_COLOR`). */
class BusinessBrandColorTest extends TestCase
{
    public function testWithoutColorUsesTheDefaultForBoth(): void
    {
        $business = new Business();

        $this->assertSame(Business::DEFAULT_PRIMARY_COLOR, $business->getBrandColor());
        $this->assertSame(Business::DEFAULT_PRIMARY_COLOR, $business->getBrandSecondaryColor());
    }

    public function testChosenColorsAreRespected(): void
    {
        $business = (new Business())->setPrimaryColor('#ff0000')->setSecondaryColor('#00ff00');

        $this->assertSame('#ff0000', $business->getBrandColor());
        $this->assertSame('#00ff00', $business->getBrandSecondaryColor());
    }

    public function testSecondaryFallsBackToPrimaryAndInvalidValuesAreIgnored(): void
    {
        $business = (new Business())->setPrimaryColor('#123456')->setSecondaryColor('rojo');
        $this->assertSame('#123456', $business->getBrandSecondaryColor());

        $business->setPrimaryColor('javascript:alert(1)');
        $this->assertSame(Business::DEFAULT_PRIMARY_COLOR, $business->getBrandColor());
    }
}
