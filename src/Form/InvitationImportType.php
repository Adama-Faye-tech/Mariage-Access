<?php

declare(strict_types=1);

namespace App\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\File;
use Symfony\Component\Validator\Constraints\NotNull;

final class InvitationImportType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('file', FileType::class, [
                'label' => 'Fichier Excel (.xlsx, .xls) ou CSV',
                'mapped' => false,
                'constraints' => [
                    new NotNull(message: 'Veuillez sélectionner un fichier à importer.'),
                    new File(
                        maxSize: '5M',
                        extensions: ['xlsx', 'xls', 'csv'],
                        extensionsMessage: 'Format non supporté. Utilisez un fichier .xlsx, .xls ou .csv.',
                    ),
                ],
                'help' => 'Compatible directement avec votre fichier « Contacts A-Z » / « Sans numéro » (max. 5 Mo).',
            ])
            ->add('includeSansNumero', CheckboxType::class, [
                'label' => 'Importer aussi la feuille « Sans numéro » si présente',
                'required' => false,
                'data' => true,
            ])
            ->add('preferAlias', CheckboxType::class, [
                'label' => 'Utiliser la colonne « Autres noms relevés » comme nom affiché (ex. Abou Sidy, BFall 🤍, Bilali Ba Ndiack, Dali, Didi)',
                'required' => false,
                'data' => false,
                'help' => 'Dans les deux cas, l\'autre variante est conservée dans la note interne de l\'invitation.',
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([]);
    }
}
