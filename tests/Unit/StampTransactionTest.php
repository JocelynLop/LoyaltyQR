<?php

namespace App\Tests\Unit;

use App\Entity\Business;
use App\Entity\LoyaltyCard;
use App\Entity\StampTransaction;
use PHPUnit\Framework\TestCase;

class StampTransactionTest extends TestCase
{
    /** Los movimientos guardan la hora real (antes se truncaban a medianoche y el historial mostraba "00:00"). */
    public function testCreatedAtKeepsTheRealTime(): void
    {
        $tx = (new StampTransaction())->setCreatedAt(new \DateTimeImmutable('2026-12-27 16:45:30'));

        $this->assertSame('2026-12-27 16:45:30', $tx->getCreatedAt()->format('Y-m-d H:i:s'));
    }

    /**
     * `business_id` (desnormalizado para los índices por negocio + fecha) se copia solo de la
     * tarjeta: ningún punto del código tiene que acordarse de asignarlo.
     */
    public function testBusinessIsCopiedFromTheCard(): void
    {
        $business = new Business();
        $card = (new LoyaltyCard())->setBusiness($business);

        $tx = (new StampTransaction())->setLoyaltyCard($card);

        $this->assertSame($business, $tx->getBusiness());
    }
}
