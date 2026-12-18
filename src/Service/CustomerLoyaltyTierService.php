<?php

namespace App\Service;

use App\Entity\LoyaltyCard;

/**
 * Clasifica a cada cliente dentro de un negocio según el tiempo real que lleva asistiendo
 * a ESE negocio (nunca usando la fecha global de registro en otros establecimientos):
 *
 * - Nuevo (`new`): menos de 1 mes asistiendo.
 * - Frecuente (`frequent`): entre 1 y 2 meses asistiendo (`1 <= meses < 3`).
 * - Leal (`loyal`): 3 o más meses asistiendo (`meses >= 3`).
 *
 * El tiempo asistiendo se mide desde la primera fecha registrada del cliente en el negocio
 * (la más antigua entre la creación de sus tarjetas y su primera transacción) hasta su
 * última actividad registrada en el negocio (la más reciente entre `lastActivityAt` y su
 * última transacción). Así un cliente que se registró hace meses pero nunca volvió no se
 * clasifica falsamente como Leal.
 */
class CustomerLoyaltyTierService
{
    public const TIER_NEW = 'new';
    public const TIER_FREQUENT = 'frequent';
    public const TIER_LOYAL = 'loyal';

    /**
     * @param list<LoyaltyCard> $cards Tarjetas del cliente en el negocio evaluado.
     *
     * @return array{
     *     key: string,
     *     label: string,
     *     description: string,
     *     months: int,
     *     firstAt: ?\DateTimeImmutable,
     *     lastAt: ?\DateTimeImmutable,
     * }
     */
    public function classify(
        array $cards,
        ?\DateTimeImmutable $firstTxAt = null,
        ?\DateTimeImmutable $lastTxAt = null,
    ): array {
        $firstAt = $firstTxAt;
        $lastAt = $lastTxAt;

        foreach ($cards as $card) {
            $createdAt = $card->getCreatedAt();
            if ($firstAt === null || $createdAt < $firstAt) {
                $firstAt = $createdAt;
            }

            $activityAt = $card->getLastActivityAt();
            if ($lastAt === null || $activityAt > $lastAt) {
                $lastAt = $activityAt;
            }
        }

        $months = 0;
        if ($firstAt !== null && $lastAt !== null && $lastAt > $firstAt) {
            $diff = $firstAt->diff($lastAt);
            $months = ($diff->y * 12) + $diff->m;
        }

        if ($months >= 3) {
            return [
                'key' => self::TIER_LOYAL,
                'label' => 'Leal',
                'description' => '3 o más meses asistiendo',
                'months' => $months,
                'firstAt' => $firstAt,
                'lastAt' => $lastAt,
            ];
        }

        if ($months >= 1) {
            return [
                'key' => self::TIER_FREQUENT,
                'label' => 'Frecuente',
                'description' => '1 a 2 meses asistiendo',
                'months' => $months,
                'firstAt' => $firstAt,
                'lastAt' => $lastAt,
            ];
        }

        return [
            'key' => self::TIER_NEW,
            'label' => 'Nuevo',
            'description' => 'Menos de 1 mes asistiendo',
            'months' => $months,
            'firstAt' => $firstAt,
            'lastAt' => $lastAt,
        ];
    }
}
