<?php

namespace App\Tests\Unit;

use App\Entity\StampTransaction;
use PHPUnit\Framework\TestCase;

/** Los movimientos guardan la hora real (antes se truncaban a medianoche y el historial mostraba "00:00"). */
class StampTransactionTest extends TestCase
{
    public function testCreatedAtKeepsTheRealTime(): void
    {
        $tx = (new StampTransaction())->setCreatedAt(new \DateTimeImmutable('2026-12-27 16:45:30'));

        $this->assertSame('2026-12-27 16:45:30', $tx->getCreatedAt()->format('Y-m-d H:i:s'));
    }
}
