<?php

namespace App\Tests\Unit;

use App\Entity\LoyaltyCard;
use App\Service\CustomerLoyaltyTierService;
use PHPUnit\Framework\TestCase;

class CustomerLoyaltyTierServiceTest extends TestCase
{
    private CustomerLoyaltyTierService $service;

    protected function setUp(): void
    {
        $this->service = new CustomerLoyaltyTierService();
    }

    public function testLessThanOneMonthIsClassifiedAsNew(): void
    {
        $card = (new LoyaltyCard())
            ->setCreatedAt(new \DateTimeImmutable('2026-11-20 10:00:00'))
            ->setLastActivityAt(new \DateTimeImmutable('2026-12-17 10:00:00'));

        $tier = $this->service->classify([$card]);

        $this->assertSame(CustomerLoyaltyTierService::TIER_NEW, $tier['key']);
        $this->assertSame('Nuevo', $tier['label']);
        $this->assertSame(0, $tier['months']);
    }

    public function testOldCardWithoutReturnActivityStaysNew(): void
    {
        $created = new \DateTimeImmutable('2026-06-01 10:00:00');
        $card = (new LoyaltyCard())
            ->setCreatedAt($created)
            ->setLastActivityAt($created);

        $tier = $this->service->classify([$card]);

        $this->assertSame(CustomerLoyaltyTierService::TIER_NEW, $tier['key']);
        $this->assertSame('Nuevo', $tier['label']);
    }

    public function testOneToTwoMonthsAttendingIsClassifiedAsFrequent(): void
    {
        $oneMonthCard = (new LoyaltyCard())
            ->setCreatedAt(new \DateTimeImmutable('2026-11-10 10:00:00'))
            ->setLastActivityAt(new \DateTimeImmutable('2026-12-15 10:00:00'));

        $oneMonthTier = $this->service->classify([$oneMonthCard]);
        $this->assertSame(CustomerLoyaltyTierService::TIER_FREQUENT, $oneMonthTier['key']);
        $this->assertSame('Frecuente', $oneMonthTier['label']);
        $this->assertSame(1, $oneMonthTier['months']);

        $twoMonthsCard = (new LoyaltyCard())
            ->setCreatedAt(new \DateTimeImmutable('2026-09-20 10:00:00'))
            ->setLastActivityAt(new \DateTimeImmutable('2026-12-15 10:00:00'));

        $twoMonthsTier = $this->service->classify([$twoMonthsCard]);
        $this->assertSame(CustomerLoyaltyTierService::TIER_FREQUENT, $twoMonthsTier['key']);
        $this->assertSame(2, $twoMonthsTier['months']);
    }

    public function testThreeOrMoreMonthsAttendingIsClassifiedAsLoyal(): void
    {
        $card = (new LoyaltyCard())
            ->setCreatedAt(new \DateTimeImmutable('2026-09-10 10:00:00'))
            ->setLastActivityAt(new \DateTimeImmutable('2026-12-15 10:00:00'));

        $tier = $this->service->classify([$card]);

        $this->assertSame(CustomerLoyaltyTierService::TIER_LOYAL, $tier['key']);
        $this->assertSame('Leal', $tier['label']);
        $this->assertSame(3, $tier['months']);
    }

    public function testTransactionBoundsAreCombinedAcrossCards(): void
    {
        $card = (new LoyaltyCard())
            ->setCreatedAt(new \DateTimeImmutable('2026-11-01 10:00:00'))
            ->setLastActivityAt(new \DateTimeImmutable('2026-11-01 10:00:00'));

        $tier = $this->service->classify(
            [$card],
            new \DateTimeImmutable('2026-08-01 10:00:00'),
            new \DateTimeImmutable('2026-12-01 10:00:00'),
        );

        $this->assertSame(CustomerLoyaltyTierService::TIER_LOYAL, $tier['key']);
        $this->assertSame(4, $tier['months']);
    }
}
