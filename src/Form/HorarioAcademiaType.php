<?php

namespace App\Form;

use App\Entity\HorarioAcademia;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\File;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Range;

class HorarioAcademiaType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $anioActual = (int) date('Y');

        $builder
            ->add('mes', ChoiceType::class, [
                'label' => 'Mes',
                'choices' => array_flip(HorarioAcademia::MESES),
                'placeholder' => false,
                'attr' => ['class' => 'form-control'],
            ])
            ->add('anio', IntegerType::class, [
                'label' => 'Año',
                'attr' => [
                    'class' => 'form-control',
                    'min' => $anioActual - 1,
                    'max' => $anioActual + 1,
                ],
                'constraints' => [
                    new Range(min: 2000, max: 2100),
                ],
            ])
            ->add('archivo', FileType::class, [
                'label' => 'PDF del horario',
                'mapped' => false,
                'required' => true,
                'attr' => [
                    'class' => 'form-control',
                    'accept' => 'application/pdf,.pdf',
                ],
                'constraints' => [
                    new NotBlank(message: 'Sube el PDF del horario de la academia.'),
                    new File(
                        maxSize: '20M',
                        maxSizeMessage: 'El PDF es demasiado grande. Tamaño máximo: 20 MB.',
                    ),
                ],
                'help' => 'Solo PDF. Si ya hay un horario de ese mes, se sustituye. Tamaño máximo: 20 MB.',
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => HorarioAcademia::class,
        ]);
    }
}
