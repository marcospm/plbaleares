<?php

namespace App\Entity;

use App\Repository\HorarioAcademiaRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity(repositoryClass: HorarioAcademiaRepository::class)]
#[ORM\Table(name: 'horario_academia')]
#[ORM\UniqueConstraint(name: 'uniq_horario_academia_mes_anio', columns: ['mes', 'anio'])]
class HorarioAcademia
{
    public const MESES = [
        1 => 'Enero',
        2 => 'Febrero',
        3 => 'Marzo',
        4 => 'Abril',
        5 => 'Mayo',
        6 => 'Junio',
        7 => 'Julio',
        8 => 'Agosto',
        9 => 'Septiembre',
        10 => 'Octubre',
        11 => 'Noviembre',
        12 => 'Diciembre',
    ];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column]
    #[Assert\Range(min: 1, max: 12)]
    private ?int $mes = null;

    #[ORM\Column]
    #[Assert\Range(min: 2000, max: 2100)]
    private ?int $anio = null;

    #[ORM\Column(length: 255)]
    private ?string $rutaArchivo = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $nombreArchivoOriginal = null;

    #[ORM\Column(type: Types::DATETIME_MUTABLE)]
    private ?\DateTimeInterface $fechaSubida = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $subidoPor = null;

    public function __construct()
    {
        $this->fechaSubida = new \DateTime();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getMes(): ?int
    {
        return $this->mes;
    }

    public function setMes(int $mes): static
    {
        $this->mes = $mes;

        return $this;
    }

    public function getAnio(): ?int
    {
        return $this->anio;
    }

    public function setAnio(int $anio): static
    {
        $this->anio = $anio;

        return $this;
    }

    public function getRutaArchivo(): ?string
    {
        return $this->rutaArchivo;
    }

    public function setRutaArchivo(?string $rutaArchivo): static
    {
        $this->rutaArchivo = $rutaArchivo;

        return $this;
    }

    public function getNombreArchivoOriginal(): ?string
    {
        return $this->nombreArchivoOriginal;
    }

    public function setNombreArchivoOriginal(?string $nombreArchivoOriginal): static
    {
        $this->nombreArchivoOriginal = $nombreArchivoOriginal;

        return $this;
    }

    public function getFechaSubida(): ?\DateTimeInterface
    {
        return $this->fechaSubida;
    }

    public function setFechaSubida(\DateTimeInterface $fechaSubida): static
    {
        $this->fechaSubida = $fechaSubida;

        return $this;
    }

    public function getSubidoPor(): ?User
    {
        return $this->subidoPor;
    }

    public function setSubidoPor(?User $subidoPor): static
    {
        $this->subidoPor = $subidoPor;

        return $this;
    }

    public function getNombreMes(): string
    {
        return self::MESES[$this->mes] ?? 'Mes';
    }

    public function getEtiqueta(): string
    {
        return $this->getNombreMes() . ' ' . $this->anio;
    }
}
