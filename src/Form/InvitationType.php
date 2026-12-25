<?php

declare(strict_types=1);

namespace App\Form;

use App\Entity\Invitation;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TelType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

final class InvitationType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('nomInvite', TextType::class, [
                'label' => 'Nom complet de l\'invité',
                'attr' => [
                    'placeholder' => 'Ex. Mamadou Fall',
                    'maxlength' => 150,
                    'autocomplete' => 'name',
                ],
            ])
            ->add('telephone', TelType::class, [
                'label' => 'Numéro de téléphone (WhatsApp)',
                'required' => false,
                'attr' => [
                    'placeholder' => 'Ex. +221 77 123 45 67',
                    'maxlength' => 30,
                    'autocomplete' => 'tel',
                ],
                'help' => 'Optionnel. Utilisé pour la recherche et le partage direct sur WhatsApp.',
            ])
            ->add('tableLabel', TextType::class, [
                'label' => 'Table / Zone',
                'required' => false,
                'attr' => [
                    'placeholder' => 'Ex. Table 01 — Famille',
                    'maxlength' => 60,
                ],
                'help' => 'Affiché sur la carte d\'invitation et lors du contrôle.',
            ])
            ->add('dossier', TextType::class, [
                'label' => 'Dossier (groupe d\'invités)',
                'required' => false,
                'attr' => [
                    'placeholder' => 'Ex. FATOUMA WANE',
                    'maxlength' => 100,
                ],
                'help' => 'Permet de regrouper les cartes et de les exporter ensemble (ZIP / Excel).',
            ])
            ->add('note', TextareaType::class, [
                'label' => 'Note interne (optionnelle)',
                'required' => false,
                'attr' => [
                    'placeholder' => 'Ex. Invité VIP, côté mariée...',
                    'maxlength' => 500,
                    'rows' => 3,
                ],
                'help' => 'Visible uniquement par l\'administrateur.',
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => Invitation::class,
        ]);
    }
}
