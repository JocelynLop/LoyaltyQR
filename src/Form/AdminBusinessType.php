<?php

namespace App\Form;

use App\Entity\Business;
use App\Entity\Plan;
use App\Repository\PlanRepository;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\NotBlank;

/**
 * Formulario del admin para dar de alta o editar un negocio (`AdminBusinessController`).
 *
 * Sin `plainPassword` ni clave de recuperación: el negocio las fija él mismo en su
 * primera entrada (`BusinessSecurityController::setup()`), el admin nunca las conoce.
 * Sin campo de color de marca a propósito: es configuración visual del negocio y la
 * define él mismo desde Personalización, no el admin. El límite de programas/clientes
 * ya no se escribe aquí: viene del `Plan` seleccionado.
 */
class AdminBusinessType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('businessName', TextType::class, [
                'label' => 'Nombre del negocio',
                'constraints' => [
                    new NotBlank(message: 'Ingresa el nombre del negocio'),
                ],
            ])
            ->add('username', TextType::class, [
                'label' => 'Usuario de acceso',
                'help' => 'Con esto inicia sesión el negocio (no es un correo). El negocio fija su propia contraseña la primera vez que entra.',
                'constraints' => [
                    new NotBlank(message: 'Asigna un usuario de acceso'),
                ],
            ])
            ->add('ownerName', TextType::class, [
                'label' => 'Nombre del propietario/encargado',
                'required' => false,
                'empty_data' => null,
            ])
            ->add('email', EmailType::class, [
                'label' => 'Correo de contacto (opcional)',
                'required' => false,
                'empty_data' => null,
            ])
            ->add('whatsapp', TextType::class, [
                'label' => 'WhatsApp de contacto',
                'help' => 'Para soporte y cobranza del sistema con este negocio.',
                'constraints' => [
                    new NotBlank(message: 'El WhatsApp de contacto es obligatorio'),
                ],
            ])
            ->add('plan', EntityType::class, [
                'class' => Plan::class,
                'label' => 'Plan de suscripción',
                'required' => false,
                'placeholder' => 'Sin plan asignado',
                'choice_label' => static fn (Plan $plan) => sprintf(
                    '%s — $%s/mes (%s programas, %s clientes)',
                    $plan->getName(),
                    $plan->getMonthlyCost(),
                    $plan->getProgramLimit() ?? 'sin límite',
                    $plan->getCustomerLimit() ?? 'sin límite',
                ),
                'query_builder' => static fn (PlanRepository $repo) => $repo->createQueryBuilder('p')->orderBy('p.monthlyCost', 'ASC'),
                'help' => 'Define el límite de programas y de clientes de este negocio.',
            ])
            ->add('subscriptionExpiresAt', DateType::class, [
                'label' => 'Vencimiento de la suscripción',
                'required' => false,
                'widget' => 'single_text',
                'input' => 'datetime_immutable',
                'help' => 'Déjalo vacío si no manejas vencimiento para este negocio.',
            ])
            ->add('adminNotes', TextareaType::class, [
                'label' => 'Notas internas',
                'required' => false,
                'empty_data' => null,
                'help' => 'Solo visibles para el administrador (acuerdos de pago, observaciones, etc.).',
            ])
        ;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => Business::class,
        ]);
    }
}
