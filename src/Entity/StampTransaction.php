<?php

namespace App\Entity;

use App\Repository\StampTransactionRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Entidad de auditoría que registra cada movimiento de sellos sobre una `LoyaltyCard`.
 *
 * Permite:
 * - Mostrar el historial de movimientos por día/mes en el panel del negocio.
 * - Mostrar los últimos 10 movimientos dentro de la tarjeta digital del cliente.
 * - Aplicar la regla de "máximo 1 sello por día" (`oneStampPerDay`).
 * - Calcular la última fecha real de uso para el módulo de clientes inactivos.
 */
#[ORM\Entity(repositoryClass: StampTransactionRepository::class)]
class StampTransaction
{
    /** Identificador único autoincremental de la transacción. */
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /** Tarjeta de lealtad afectada por este movimiento. */
    #[ORM\ManyToOne(inversedBy: 'transactions')]
    #[ORM\JoinColumn(nullable: false)]
    private ?LoyaltyCard $loyaltyCard = null;

    /** Variación de sellos: positivo al otorgar (`+1`), negativo al canjear (`-requiredStamps`). */
    #[ORM\Column]
    private ?int $stampsDelta = null;

    /** Tipo de movimiento: `'earn'` (sello otorgado) o `'redeem'` (recompensa canjeada). */
    #[ORM\Column(length: 20)]
    private ?string $type = null;

    /** Nota descriptiva opcional (ej. "Sello agregado desde el panel", "Recompensa canjeada"). */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $note = null;

    /**
     * Fecha y hora real del movimiento. Los registros anteriores al 2026-12-27 quedaron
     * truncados a medianoche (`00:00:00`): las vistas los muestran sin hora.
     */
    #[ORM\Column]
    private ?\DateTimeImmutable $createdAt = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getLoyaltyCard(): ?LoyaltyCard
    {
        return $this->loyaltyCard;
    }

    public function setLoyaltyCard(?LoyaltyCard $loyaltyCard): static
    {
        $this->loyaltyCard = $loyaltyCard;

        return $this;
    }

    public function getStampsDelta(): ?int
    {
        return $this->stampsDelta;
    }

    public function setStampsDelta(int $stampsDelta): static
    {
        $this->stampsDelta = $stampsDelta;

        return $this;
    }

    public function getType(): ?string
    {
        return $this->type;
    }

    public function setType(string $type): static
    {
        $this->type = $type;

        return $this;
    }

    public function getNote(): ?string
    {
        return $this->note;
    }

    public function setNote(?string $note): static
    {
        $this->note = $note;

        return $this;
    }

    public function getCreatedAt(): ?\DateTimeImmutable
    {
        return $this->createdAt;
    }

    /**
     * Establece la fecha y hora del movimiento. Las consultas por día/mes y la regla de
     * "1 sello por día" usan rangos `[inicio, fin)`, así que funcionan con la hora completa.
     */
    public function setCreatedAt(\DateTimeImmutable $createdAt): static
    {
        $this->createdAt = $createdAt;

        return $this;
    }
}
