<?php

namespace App\Form;

use App\Entity\DificultadPsicotecnico;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

class DificultadPsicotecnicoType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('nombre', TextType::class, [
                'label' => 'Nombre',
                'attr' => ['class' => 'form-control'],
                'help' => 'El alumno lo ve al empezar el test. Por ejemplo: Estándar o Alta.',
            ])
            ->add('orden', IntegerType::class, [
                'label' => 'Orden',
                'attr' => ['class' => 'form-control', 'min' => 0],
                'help' => 'Un número menor aparece antes en el selector del test.',
            ])
            ->add('activo', CheckboxType::class, [
                'label' => 'Visible en los tests',
                'required' => false,
                'help' => 'Si lo desmarcas, deja de poder elegirse. Los ejercicios de este nivel se conservan.',
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => DificultadPsicotecnico::class,
        ]);
    }
}
