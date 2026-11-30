<?php

namespace App\Form;

use App\Entity\ArchivoPsicotecnico;
use App\Entity\CategoriaPsicotecnico;
use App\Entity\DificultadPsicotecnico;
use App\Repository\CategoriaPsicotecnicoRepository;
use App\Repository\DificultadPsicotecnicoRepository;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\All;
use Symfony\Component\Validator\Constraints\File;

class ArchivoPsicotecnicoType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $archivo = $options['data'] ?? null;
        $seleccionadas = [];
        $dificultadId = null;
        if ($archivo instanceof ArchivoPsicotecnico) {
            $seleccionadas = $archivo->getCategorias()->map(static fn (CategoriaPsicotecnico $categoria) => $categoria->getId())->toArray();
            $dificultadId = $archivo->getDificultad()?->getId();
        }

        $builder
            ->add('nombre', TextType::class, [
                'label' => 'Nombre',
                'attr' => ['class' => 'form-control'],
            ])
            ->add('descripcion', TextareaType::class, [
                'label' => 'Descripción (opcional)',
                'required' => false,
                'attr' => ['class' => 'form-control', 'rows' => 3],
            ])
            ->add('dificultad', EntityType::class, [
                'class' => DificultadPsicotecnico::class,
                'label' => 'Dificultad',
                'placeholder' => 'Elige un nivel',
                'choice_label' => function (DificultadPsicotecnico $dificultad): string {
                    $nombre = (string) $dificultad->getNombre();

                    return $dificultad->isActivo() ? $nombre : $nombre.' (no visible)';
                },
                'help' => 'Los mismos niveles que al crear un ejercicio psicotécnico.',
                'attr' => ['class' => 'form-select'],
                'query_builder' => function (DificultadPsicotecnicoRepository $repositorio) use ($dificultadId) {
                    $qb = $repositorio->createQueryBuilder('d')
                        ->orderBy('d.orden', 'ASC')
                        ->addOrderBy('d.nombre', 'ASC');

                    if ($dificultadId !== null) {
                        $qb->where('d.activo = true OR d.id = :seleccionada')
                            ->setParameter('seleccionada', $dificultadId);
                    } else {
                        $qb->where('d.activo = true');
                    }

                    return $qb;
                },
            ])
            ->add('categorias', EntityType::class, [
                'class' => CategoriaPsicotecnico::class,
                'choice_label' => 'nombre',
                'multiple' => true,
                'expanded' => true,
                'label' => 'Categorías',
                'help' => 'Puedes marcar varias. Pulsa la tarjeta para seleccionarla.',
                'attr' => ['class' => 'categoria-opciones'],
                'query_builder' => function (CategoriaPsicotecnicoRepository $repositorio) use ($seleccionadas) {
                    $qb = $repositorio->createQueryBuilder('c')
                        ->orderBy('c.orden', 'ASC')
                        ->addOrderBy('c.nombre', 'ASC');

                    if ($seleccionadas !== []) {
                        $qb->where('c.activo = true OR c.id IN (:seleccionadas)')
                            ->setParameter('seleccionadas', $seleccionadas);
                    } else {
                        $qb->where('c.activo = true');
                    }

                    return $qb;
                },
            ])
            ->add('archivo', FileType::class, [
                'label' => $options['es_grupo'] ? 'Añadir archivos' : 'Archivos',
                'mapped' => false,
                'required' => false,
                'multiple' => true,
                'constraints' => [
                    new All(
                        constraints: [
                            new File(
                                maxSize: '100M',
                                maxSizeMessage: 'Hay un archivo demasiado grande. Tamaño máximo: 100 MB por archivo.',
                            ),
                        ]
                    ),
                ],
                'help' => $this->textoAyuda((bool) $options['es_grupo'], (bool) $options['edicion']),
                'attr' => ['class' => 'form-control'],
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => ArchivoPsicotecnico::class,
            'es_grupo' => false,
            'edicion' => false,
        ]);
        $resolver->setAllowedTypes('es_grupo', 'bool');
        $resolver->setAllowedTypes('edicion', 'bool');
    }

    private function textoAyuda(bool $esGrupo, bool $edicion): string
    {
        if ($esGrupo) {
            return 'Los archivos que elijas se añaden a los que ya hay. Máximo 100 MB por archivo.';
        }

        if ($edicion) {
            return 'Elige un archivo para sustituir el actual, o varios para dejarlos juntos. Máximo 100 MB por archivo.';
        }

        return 'Puedes elegir varios. Se verán juntos y podrás añadir o quitar al editar. Máximo 100 MB por archivo.';
    }
}
