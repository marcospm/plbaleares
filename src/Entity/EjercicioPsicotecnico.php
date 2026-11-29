<?php

namespace App\Entity;

use App\Repository\EjercicioPsicotecnicoRepository;
use App\Service\TiposEjercicioPsicotecnico;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity(repositoryClass: EjercicioPsicotecnicoRepository::class)]
#[ORM\Table(name: 'ejercicio_psicotecnico')]
#[ORM\Index(name: 'idx_ejercicio_psico_busqueda', columns: ['tipo', 'dificultad_id', 'activo'])]
#[ORM\Index(name: 'idx_ejercicio_psico_dificultad', columns: ['dificultad_id'])]
class EjercicioPsicotecnico
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 32)]
    #[Assert\Choice(callback: [TiposEjercicioPsicotecnico::class, 'claves'])]
    private ?string $tipo = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    #[Assert\NotNull]
    private ?DificultadPsicotecnico $dificultad = null;

    #[ORM\Column(type: Types::TEXT)]
    #[Assert\NotBlank]
    private ?string $enunciado = null;

    #[ORM\Column(type: Types::TEXT, length: 16777215, nullable: true)]
    private ?string $figura = null;

    #[ORM\Column(type: Types::TEXT)]
    #[Assert\NotBlank]
    private ?string $opcionA = null;

    #[ORM\Column(type: Types::TEXT)]
    #[Assert\NotBlank]
    private ?string $opcionB = null;

    #[ORM\Column(type: Types::TEXT)]
    #[Assert\NotBlank]
    private ?string $opcionC = null;

    #[ORM\Column(type: Types::TEXT)]
    #[Assert\NotBlank]
    private ?string $opcionD = null;

    #[ORM\Column(length: 1)]
    #[Assert\Choice(choices: ['A', 'B', 'C', 'D'])]
    private ?string $respuestaCorrecta = null;

    #[ORM\Column(type: Types::TEXT)]
    #[Assert\NotBlank]
    private ?string $solucion = null;

    #[ORM\Column(options: ['default' => true])]
    private bool $activo = true;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTipo(): ?string
    {
        return $this->tipo;
    }

    public function setTipo(string $tipo): static
    {
        $this->tipo = $tipo;

        return $this;
    }

    public function getDificultad(): ?DificultadPsicotecnico
    {
        return $this->dificultad;
    }

    public function setDificultad(?DificultadPsicotecnico $dificultad): static
    {
        $this->dificultad = $dificultad;

        return $this;
    }

    public function getEnunciado(): ?string
    {
        return $this->enunciado;
    }

    public function setEnunciado(string $enunciado): static
    {
        $this->enunciado = trim($enunciado);

        return $this;
    }

    public function getFigura(): ?string
    {
        return $this->figura;
    }

    public function setFigura(?string $figura): static
    {
        $figura = $figura !== null ? trim($figura) : null;
        $this->figura = $figura === '' ? null : $figura;

        return $this;
    }

    public function getOpcionA(): ?string
    {
        return $this->opcionA;
    }

    public function setOpcionA(string $opcionA): static
    {
        $this->opcionA = trim($opcionA);

        return $this;
    }

    public function getOpcionB(): ?string
    {
        return $this->opcionB;
    }

    public function setOpcionB(string $opcionB): static
    {
        $this->opcionB = trim($opcionB);

        return $this;
    }

    public function getOpcionC(): ?string
    {
        return $this->opcionC;
    }

    public function setOpcionC(string $opcionC): static
    {
        $this->opcionC = trim($opcionC);

        return $this;
    }

    public function getOpcionD(): ?string
    {
        return $this->opcionD;
    }

    public function setOpcionD(string $opcionD): static
    {
        $this->opcionD = trim($opcionD);

        return $this;
    }

    public function getRespuestaCorrecta(): ?string
    {
        return $this->respuestaCorrecta;
    }

    public function setRespuestaCorrecta(string $respuestaCorrecta): static
    {
        $this->respuestaCorrecta = strtoupper(trim($respuestaCorrecta));

        return $this;
    }

    public function getSolucion(): ?string
    {
        return $this->solucion;
    }

    public function setSolucion(string $solucion): static
    {
        $this->solucion = trim($solucion);

        return $this;
    }

    public function isActivo(): bool
    {
        return $this->activo;
    }

    public function getActivo(): bool
    {
        return $this->activo;
    }

    public function setActivo(bool $activo): static
    {
        $this->activo = $activo;

        return $this;
    }

    public function opcion(string $letra): ?string
    {
        return match (strtoupper($letra)) {
            'A' => $this->opcionA,
            'B' => $this->opcionB,
            'C' => $this->opcionC,
            'D' => $this->opcionD,
            default => null,
        };
    }
}
