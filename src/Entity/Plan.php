<?php

namespace App\Entity;

use App\Repository\PlanRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Plan de suscripción mensual que el administrador asigna a cada negocio.
 *
 * Desde esta fase, el límite de programas y de clientes de un negocio ya no se
 * escribe libremente en su ficha: viene del Plan asignado (ver `Business::getProgramLimit()`
 * / `getCustomerLimit()`, que caen al plan antes que a cualquier valor manual heredado).
 * Solo el administrador crea/edita/retira planes.
 */
#[ORM\Entity(repositoryClass: PlanRepository::class)]
class Plan
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /** Nombre comercial del plan (ej. "Básico", "Pro"). */
    #[ORM\Column(length: 100)]
    private ?string $name = null;

    /** Descripción breve mostrada al negocio y al admin. */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $description = null;

    /** Costo mensual en pesos (MXN), con dos decimales. */
    #[ORM\Column(type: Types::DECIMAL, precision: 10, scale: 2)]
    private string $monthlyCost = '0.00';

    /** Máximo de programas de recompensa activos (null = sin límite). */
    #[ORM\Column(nullable: true)]
    private ?int $programLimit = null;

    /** Máximo de clientes activos (null = sin límite). */
    #[ORM\Column(nullable: true)]
    private ?int $customerLimit = null;

    /**
     * Un plan retirado deja de ofrecerse para negocios nuevos pero los que ya
     * lo tienen asignado lo conservan (nunca se borra un plan en uso).
     */
    #[ORM\Column(options: ['default' => true])]
    private bool $active = true;

    #[ORM\Column]
    private ?\DateTimeImmutable $createdAt = null;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    public function setName(string $name): static
    {
        $this->name = $name;

        return $this;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function setDescription(?string $description): static
    {
        $this->description = $description;

        return $this;
    }

    public function getMonthlyCost(): string
    {
        return $this->monthlyCost;
    }

    public function setMonthlyCost(string $monthlyCost): static
    {
        $this->monthlyCost = $monthlyCost;

        return $this;
    }

    public function getProgramLimit(): ?int
    {
        return $this->programLimit;
    }

    public function setProgramLimit(?int $programLimit): static
    {
        $this->programLimit = $programLimit;

        return $this;
    }

    public function getCustomerLimit(): ?int
    {
        return $this->customerLimit;
    }

    public function setCustomerLimit(?int $customerLimit): static
    {
        $this->customerLimit = $customerLimit;

        return $this;
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    public function setActive(bool $active): static
    {
        $this->active = $active;

        return $this;
    }

    public function getCreatedAt(): ?\DateTimeImmutable
    {
        return $this->createdAt;
    }
}
