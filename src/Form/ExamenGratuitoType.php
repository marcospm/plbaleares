<?php

namespace App\Form;

use App\Entity\ExamenGratuito;
use App\Entity\TipoExamenGratuito;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

class ExamenGratuitoType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('nombre', TextType::class, [
                'label' => 'Nombre del examen',
                'attr' => ['class' => 'form-control'],
                'help' => 'Es el texto que verá quien entre en la página pública.',
            ])
            ->add('tipo', EnumType::class, [
                'label' => 'Tipo',
                'class' => TipoExamenGratuito::class,
                'choice_label' => static fn (TipoExamenGratuito $tipo): string => $tipo->etiqueta(),
                'required' => true,
                'attr' => ['class' => 'form-control'],
                'help' => 'Sirve para distinguir en la página pública el temario general, las ordenanzas y el psicotécnico.',
            ])
            ->add('archivoPDF', FileType::class, [
                'label' => 'Archivo PDF',
                'mapped' => false,
                'required' => $options['require_file'],
                'attr' => [
                    'class' => 'form-control',
                    'accept' => '.pdf,application/pdf',
                ],
                'help' => $options['require_file']
                    ? 'Solo PDF. Tamaño máximo: 20 MB.'
                    : 'Déjalo vacío para conservar el PDF actual. Solo PDF, máximo 20 MB.',
            ])
            ->add('activo', CheckboxType::class, [
                'label' => 'Publicado en la página pública',
                'required' => false,
                'help' => 'Si lo desmarcas, deja de salir en la página pública, pero el examen se conserva. Para quitarlo del todo, usa Eliminar.',
            ])
        ;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => ExamenGratuito::class,
            'require_file' => true,
        ]);
        $resolver->setAllowedTypes('require_file', 'bool');
    }
}
