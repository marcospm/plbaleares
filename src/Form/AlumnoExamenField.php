<?php

namespace App\Form;

use App\Entity\User;
use App\Repository\UserRepository;

final class AlumnoExamenField
{
    /**
     * @return array<string, mixed>
     */
    public static function opciones(bool $mapped = true): array
    {
        return [
            'class' => User::class,
            'choice_label' => static function (User $user): string {
                return $user->getNombreDisplay().' ('.$user->getUsername().')';
            },
            'query_builder' => static function (UserRepository $repositorio) {
                return AlumnosPorCategoria::ordenar($repositorio->alumnosActivosQueryBuilder());
            },
            'group_by' => AlumnosPorCategoria::etiqueta(...),
            'choice_translation_domain' => false,
            'required' => false,
            'placeholder' => 'Ningún alumno en concreto',
            'label' => 'Alumno (opcional)',
            'help' => 'Si eliges un alumno, solo esa persona podrá ver y realizar este examen.',
            'attr' => ['class' => 'form-control'],
            'mapped' => $mapped,
        ];
    }
}
