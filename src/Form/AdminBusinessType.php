<?php

namespace App\Form;

use App\Entity\Business;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ColorType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Positive;

/**
 * Formulario del admin para dar de alta o editar un negocio (`AdminBusinessController`).
 *
 * Variante de `RegistrationFormType` sin `agreeTerms` ni `plainPassword`: el admin
 * nunca fija la contraseña directamente, el negocio la elige al activar su cuenta
 * por el enlace de un solo uso generado en `AdminBusinessController::new()`.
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
            ->add('email', EmailType::class, [
                'label' => 'Correo electrónico',
            ])
            ->add('primaryColor', ColorType::class, [
                'label' => 'Color principal de marca',
                'data' => '#1e3a8a',
            ])
            ->add('programLimit', IntegerType::class, [
                'label' => 'Límite de programas activos',
                'required' => false,
                'help' => 'Déjalo vacío para no limitar cuántos programas de recompensa puede tener activos.',
                'constraints' => [
                    new Positive(message: 'El límite debe ser un número positivo.'),
                ],
            ])
            ->add('subscriptionExpiresAt', DateType::class, [
                'label' => 'Vencimiento de la suscripción',
                'required' => false,
                'widget' => 'single_text',
                'input' => 'datetime_immutable',
                'help' => 'Déjalo vacío si no manejas vencimiento para este negocio.',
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
