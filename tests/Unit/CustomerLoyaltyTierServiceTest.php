<?php

namespace App\Tests\Unit;

use App\Entity\LoyaltyCard;
use App\Service\CustomerLoyaltyTierService;
use PHPUnit\Framework\TestCase;

/**
 * Niveles por meses desde el alta del cliente en el negocio hasta hoy (`$now` fijo para
 * que los tests no dependan de la fecha real).
 */
class CustomerLoyaltyTierServiceTest extends TestCase
{
    private CustomerLoyaltyTierService $service;
    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->service = new CustomerLoyaltyTierService();
        $this->now = new \DateTimeImmutable('2026-12-27 12:00:00');
    }

    public function testLessThanOneMonthSinceSignupIsNew(): void
    {
        $tier = $this->service->classify([$this->cardCreatedAt('2026-12-01 10:00:00')], null, $this->now);

        $this->assertSame(CustomerLoyaltyTierService::TIER_NEW, $tier['key']);
        $this->assertSame('Nuevo', $tier['label']);
        $this->assertSame(0, $tier['months']);
    }

    public function testOneToTwoMonthsSinceSignupIsFrequent(): void
    {
        $one = $this->service->classify([$this->cardCreatedAt('2026-11-20 10:00:00')], null, $this->now);
        $this->assertSame(CustomerLoyaltyTierService::TIER_FREQUENT, $one['key']);
        $this->assertSame('Frecuente', $one['label']);
        $this->assertSame(1, $one['months']);

        $two = $this->service->classify([$this->cardCreatedAt('2026-10-20 10:00:00')], null, $this->now);
        $this->assertSame(CustomerLoyaltyTierService::TIER_FREQUENT, $two['key']);
        $this->assertSame(2, $two['months']);
    }

    public function testThreeOrMoreMonthsSinceSignupIsLoyal(): void
    {
        $tier = $this->service->classify([$this->cardCreatedAt('2026-09-20 10:00:00')], null, $this->now);

        $this->assertSame(CustomerLoyaltyTierService::TIER_LOYAL, $tier['key']);
        $this->assertSame('Leal', $tier['label']);
        $this->assertSame(3, $tier['months']);
    }

    public function testOldSignupCountsEvenWithoutRecentActivity(): void
    {
        // Regla acordada: meses desde el alta, sin importar si volvió o no.
        $card = $this->cardCreatedAt('2026-06-01 10:00:00')
            ->setLastActivityAt(new \DateTimeImmutable('2026-06-01 10:00:00'));

        $tier = $this->service->classify([$card], null, $this->now);

        $this->assertSame(CustomerLoyaltyTierService::TIER_LOYAL, $tier['key']);
        $this->assertSame(6, $tier['months']);
    }

    public function testSignupIsTheOldestBetweenCardsAndFirstTransaction(): void
    {
        $cards = [$this->cardCreatedAt('2026-12-10 10:00:00'), $this->cardCreatedAt('2026-11-15 10:00:00')];

        $fromCards = $this->service->classify($cards, null, $this->now);
        $this->assertSame(1, $fromCards['months']);
        $this->assertEquals(new \DateTimeImmutable('2026-11-15 10:00:00'), $fromCards['firstAt']);

        $fromTx = $this->service->classify($cards, new \DateTimeImmutable('2026-08-01 10:00:00'), $this->now);
        $this->assertSame(CustomerLoyaltyTierService::TIER_LOYAL, $fromTx['key']);
        $this->assertSame(4, $fromTx['months']);
    }

    private function cardCreatedAt(string $date): LoyaltyCard
    {
        return (new LoyaltyCard())->setCreatedAt(new \DateTimeImmutable($date));
    }
}
