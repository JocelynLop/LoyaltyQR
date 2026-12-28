<?php

namespace App\Service;

use App\Entity\LoyaltyCard;

/**
 * Clasifica a cada cliente dentro de un negocio según los meses que lleva como cliente de
 * ESE negocio (nunca usando su fecha de registro en otros establecimientos):
 *
 * - Nuevo (`new`): menos de 1 mes desde su alta.
 * - Frecuente (`frequent`): entre 1 y 2 meses desde su alta (`1 <= meses < 3`).
 * - Leal (`loyal`): 3 o más meses desde su alta (`meses >= 3`).
 *
 * La fecha de alta es la más antigua entre la creación de sus tarjetas en el negocio y su
 * primera transacción ahí (cubre tarjetas reemitidas después de su primera visita). Los
 * meses se cuentan desde esa fecha hasta hoy (`$now`, inyectable para tests).
 */
class CustomerLoyaltyTierService
{
    public const TIER_NEW = 'new';
    public const TIER_FREQUENT = 'frequent';
    public const TIER_LOYAL = 'loyal';

    /**
     * @param list<LoyaltyCard>      $cards     Tarjetas del cliente en el negocio evaluado.
     * @param ?\DateTimeImmutable     $firstTxAt Primera transacción del cliente en el negocio
     *                                           (`StampTransactionRepository::findActivityBoundsForBusinessAndCustomer()`).
     * @param ?\DateTimeImmutable     $now       "Hoy" para contar los meses; `null` = ahora (inyectable en tests).
     *
     * @return array{
     *     key: string,
     *     label: string,
     *     description: string,
     *     months: int,
     *     firstAt: ?\DateTimeImmutable,
     * }
     */
    public function classify(
        array $cards,
        ?\DateTimeImmutable $firstTxAt = null,
        ?\DateTimeImmutable $now = null,
    ): array {
        $firstCardAt = null;
        foreach ($cards as $card) {
            $createdAt = $card->getCreatedAt();
            if ($firstCardAt === null || $createdAt < $firstCardAt) {
                $firstCardAt = $createdAt;
            }
        }

        return $this->classifyFromDates($firstCardAt, $firstTxAt, $now);
    }

    /**
     * Misma regla que `classify()` pero con las fechas ya calculadas (la lista de Clientes las
     * obtiene agregadas en SQL con `LoyaltyCardRepository::findCustomerSummariesForBusiness()`,
     * sin cargar las tarjetas como entidades).
     *
     * @param ?\DateTimeImmutable $firstCardAt Alta de la tarjeta más antigua del cliente en el negocio.
     * @param ?\DateTimeImmutable $firstTxAt   Su primer movimiento en el negocio.
     *
     * @return array{key: string, label: string, description: string, months: int, firstAt: ?\DateTimeImmutable}
     */
    public function classifyFromDates(
        ?\DateTimeImmutable $firstCardAt,
        ?\DateTimeImmutable $firstTxAt,
        ?\DateTimeImmutable $now = null,
    ): array {
        $now ??= new \DateTimeImmutable();
        $firstAt = $firstTxAt;
        if ($firstCardAt !== null && ($firstAt === null || $firstCardAt < $firstAt)) {
            $firstAt = $firstCardAt;
        }

        $months = 0;
        if ($firstAt !== null && $now > $firstAt) {
            $diff = $firstAt->diff($now);
            $months = ($diff->y * 12) + $diff->m;
        }

        if ($months >= 3) {
            return [
                'key' => self::TIER_LOYAL,
                'label' => 'Leal',
                'description' => '3 o más meses como cliente',
                'months' => $months,
                'firstAt' => $firstAt,
            ];
        }

        if ($months >= 1) {
            return [
                'key' => self::TIER_FREQUENT,
                'label' => 'Frecuente',
                'description' => '1 a 2 meses como cliente',
                'months' => $months,
                'firstAt' => $firstAt,
            ];
        }

        return [
            'key' => self::TIER_NEW,
            'label' => 'Nuevo',
            'description' => 'Menos de 1 mes como cliente',
            'months' => $months,
            'firstAt' => $firstAt,
        ];
    }
}
