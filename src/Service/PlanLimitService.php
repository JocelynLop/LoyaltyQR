<?php

namespace App\Service;

use App\Entity\Business;
use App\Entity\Customer;
use App\Repository\LoyaltyCardRepository;

/**
 * Decide si un negocio puede aceptar a un cliente NUEVO: debe estar activo (no suspendido
 * ni con la suscripción vencida, `Business::isAccessBlocked()`) y no haber llegado al límite
 * de clientes de su plan (`Business::getCustomerLimit()`).
 *
 * "Cliente" = cliente distinto con al menos una tarjeta en el negocio (mismo criterio que
 * `LoyaltyCardRepository::countDistinctCustomersForBusiness()`, que es lo que ve el admin en
 * `/admin/suscripciones`). Por eso un cliente que YA tiene tarjeta en el negocio nunca se
 * bloquea: abrir su tarjeta o emitirle otra de un segundo programa no aumenta el conteo.
 *
 * El límite de programas activos se valida aparte en `RewardProgramController` (crear y
 * reactivar), con `RewardProgramRepository::countActiveByBusiness()`.
 */
class PlanLimitService
{
    public function __construct(private readonly LoyaltyCardRepository $cardRepository)
    {
    }

    /**
     * ¿Puede este negocio emitir una tarjeta a `$customer`? `null` = cliente que aún no
     * existe en el sistema (alta nueva desde el portal), que siempre cuenta como nuevo.
     */
    public function canAcceptCustomer(Business $business, ?Customer $customer): bool
    {
        // Quien ya es cliente del negocio nunca se bloquea (ni por límite ni por suspensión).
        if ($customer !== null && $customer->getId() !== null
            && $this->cardRepository->findOneBy(['business' => $business, 'customer' => $customer]) !== null) {
            return true;
        }

        // Negocio suspendido o con suscripción vencida: no entran clientes nuevos.
        if ($business->isAccessBlocked()) {
            return false;
        }

        $limit = $business->getCustomerLimit();

        return $limit === null || $this->cardRepository->countDistinctCustomersForBusiness($business) < $limit;
    }

    /** Clientes distintos con tarjeta en el negocio (lo que se compara contra el límite del plan). */
    public function countCustomers(Business $business): int
    {
        return $this->cardRepository->countDistinctCustomersForBusiness($business);
    }
}
