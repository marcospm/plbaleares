<?php

namespace App\Entity;

use App\Repository\RealizacionExamenPDFRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: RealizacionExamenPDFRepository::class)]
#[ORM\Table(name: 'realizacion_examen_pdf')]
#[ORM\UniqueConstraint(name: 'uniq_realizacion_examen_pdf_usuario', fields: ['usuario', 'examen'])]
class RealizacionExamenPDF
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'examen_pdf_id', nullable: false, onDelete: 'CASCADE')]
    private ?ExamenPDF $examen = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?User $usuario = null;

    #[ORM\Column(type: Types::DATETIME_MUTABLE)]
    private ?\DateTimeInterface $fecha = null;

    public function __construct()
    {
        $this->fecha = new \DateTime();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getExamen(): ?ExamenPDF
    {
        return $this->examen;
    }

    public function setExamen(ExamenPDF $examen): static
    {
        $this->examen = $examen;

        return $this;
    }

    public function getUsuario(): ?User
    {
        return $this->usuario;
    }

    public function setUsuario(User $usuario): static
    {
        $this->usuario = $usuario;

        return $this;
    }

    public function getFecha(): ?\DateTimeInterface
    {
        return $this->fecha;
    }

    public function setFecha(\DateTimeInterface $fecha): static
    {
        $this->fecha = $fecha;

        return $this;
    }
}
