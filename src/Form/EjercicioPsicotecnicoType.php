<?php

namespace App\Form;

use App\Entity\DificultadPsicotecnico;
use App\Entity\EjercicioPsicotecnico;
use App\Repository\DificultadPsicotecnicoRepository;
use App\Service\TiposEjercicioPsicotecnico;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

class EjercicioPsicotecnicoType extends AbstractType
{
    public function __construct(private TiposEjercicioPsicotecnico $tipos)
    {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('tipo', ChoiceType::class, [
                'label' => 'Tipo',
                'choices' => array_flip($this->tipos->todos()),
                'placeholder' => 'Elige un tipo',
                'attr' => ['class' => 'form-select'],
            ])
            ->add('dificultad', EntityType::class, [
                'label' => 'Dificultad',
                'class' => DificultadPsicotecnico::class,
                'choice_label' => function (DificultadPsicotecnico $dificultad): string {
                    $nombre = (string) $dificultad->getNombre();

                    return $dificultad->isActivo() ? $nombre : $nombre.' (no visible)';
                },
                'query_builder' => fn (DificultadPsicotecnicoRepository $repositorio) => $repositorio->createQueryBuilder('d')
                    ->orderBy('d.orden', 'ASC')
                    ->addOrderBy('d.nombre', 'ASC'),
                'placeholder' => 'Elige un nivel',
                'attr' => ['class' => 'form-select'],
            ])
            ->add('enunciado', TextareaType::class, [
                'label' => 'Enunciado',
                'attr' => ['class' => 'form-control', 'rows' => 4],
            ])
            ->add('figura', TextareaType::class, [
                'label' => 'Figura (opcional)',
                'required' => false,
                'attr' => ['class' => 'form-control', 'rows' => 6],
                'help' => 'SVG, HTML o la dirección de la imagen. Si el ejercicio es solo texto, déjalo vacío.',
            ])
            ->add('opcionA', TextareaType::class, [
                'label' => 'Opción A',
                'attr' => ['class' => 'form-control', 'rows' => 2],
            ])
            ->add('opcionB', TextareaType::class, [
                'label' => 'Opción B',
                'attr' => ['class' => 'form-control', 'rows' => 2],
            ])
            ->add('opcionC', TextareaType::class, [
                'label' => 'Opción C',
                'attr' => ['class' => 'form-control', 'rows' => 2],
            ])
            ->add('opcionD', TextareaType::class, [
                'label' => 'Opción D',
                'attr' => ['class' => 'form-control', 'rows' => 2],
            ])
            ->add('respuestaCorrecta', ChoiceType::class, [
                'label' => 'Respuesta correcta',
                'choices' => ['A' => 'A', 'B' => 'B', 'C' => 'C', 'D' => 'D'],
                'placeholder' => 'Elige la letra',
                'attr' => ['class' => 'form-select'],
            ])
            ->add('solucion', TextareaType::class, [
                'label' => 'Solución',
                'attr' => ['class' => 'form-control', 'rows' => 4],
                'help' => 'Explicación breve de cómo se resuelve. Es lo que ve el alumno al terminar, sin desarrollo ampliado.',
            ])
            ->add('activo', CheckboxType::class, [
                'label' => 'Entra en los tests',
                'required' => false,
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => EjercicioPsicotecnico::class,
        ]);
    }
}
