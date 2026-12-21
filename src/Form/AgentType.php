<?php

namespace App\Form;

use App\Entity\Agent;
use App\Entity\Service;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Fiche agent (gestion des présences). Formulaire sans data_class :
 * le contrôleur applique les valeurs, l'entité Agent exige nom et matricule dès sa construction.
 */
class AgentType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('nom', TextType::class, [
                'label' => 'Nom complet',
                'constraints' => [new Assert\NotBlank(), new Assert\Length(max: 150)],
            ])
            ->add('matricule', TextType::class, [
                'label' => 'Matricule',
                'constraints' => [new Assert\NotBlank(), new Assert\Length(max: 30)],
            ])
            ->add('fonction', TextType::class, [
                'label' => 'Fonction',
                'required' => false,
                'constraints' => [new Assert\Length(max: 100)],
            ])
            ->add('service', EntityType::class, [
                'label' => 'Département / service',
                'class' => Service::class,
                'choice_label' => 'nom',
                'required' => false,
                'placeholder' => '— Aucun —',
            ])
            ->add('modePointage', ChoiceType::class, [
                'label' => 'Mode de pointage',
                'choices' => [
                    'Smartphone (scanne le QR de la borne)' => Agent::MODE_SMARTPHONE,
                    'Guérite (sans smartphone)' => Agent::MODE_GUERITE,
                    'Manuel par le comptable (site distant)' => Agent::MODE_MANUEL,
                ],
            ])
            ->add('salaireMensuel', NumberType::class, [
                'label' => 'Salaire mensuel (USD)',
                'required' => false,
                'scale' => 2,
                'html5' => true,
                'attr' => ['step' => '0.01', 'min' => '0'],
                'constraints' => [new Assert\PositiveOrZero(), new Assert\LessThan(100000000)],
            ])
            ->add('actif', CheckboxType::class, [
                'label' => 'Agent actif',
                'required' => false,
            ]);
    }
}
