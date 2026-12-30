<?php

namespace App\Form;

use App\Entity\Bat;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/** Partie de la fiche remplie par le commercial. */
class BatType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('client', TextType::class, ['label' => 'Client / société'])
            ->add('contactClient', TextType::class, ['label' => 'Contact du client', 'attr' => ['placeholder' => 'Nom et téléphone']])
            ->add('numeroFacture', TextType::class, ['label' => 'N° facture', 'attr' => ['placeholder' => 'Ex : 602/PF/026']])
            ->add('bonCommande', TextType::class, ['label' => 'Bon de commande', 'required' => false])
            ->add('campagne', TextType::class, ['label' => 'Campagne', 'required' => false])
            ->add('taille', TextType::class, ['label' => 'Taille', 'attr' => ['placeholder' => 'Ex : 5 x 12 m']])
            ->add('quantite', IntegerType::class, ['label' => 'Quantité', 'attr' => ['min' => 1]])
            ->add('dateLivraison', DateType::class, ['label' => 'Délai de livraison', 'widget' => 'single_text', 'input' => 'datetime_immutable'])
            ->add('media', ChoiceType::class, ['label' => 'Média', 'choices' => array_flip(Bat::MEDIAS), 'placeholder' => 'Choisir…'])
            ->add('mediaAutre', TextType::class, ['label' => 'Si autre média, lequel', 'required' => false])
            ->add('soudure', ChoiceType::class, [
                'label' => 'Bâche à souder',
                'choices' => ['Oui, à souder' => true, 'Non' => false],
                'placeholder' => 'Choisir…',
            ])
            ->add('finissage', ChoiceType::class, ['label' => 'Finissage', 'choices' => array_flip(Bat::FINISSAGES), 'placeholder' => 'Choisir…'])
            ->add('instructions', TextareaType::class, ['label' => 'Instructions', 'required' => false, 'attr' => ['rows' => 3]]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => Bat::class]);
    }
}
