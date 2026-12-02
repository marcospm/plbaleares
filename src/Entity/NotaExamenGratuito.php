<?php

namespace App\Entity;

use App\Repository\NotaExamenGratuitoRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: NotaExamenGratuitoRepository::class)]
#[ORM\Table(name: 'nota_examen_gratuito')]
#[ORM\UniqueConstraint(name: 'uniq_nota_participante_examen', fields: ['participante', 'examen'])]
#[ORM\Index(name: 'idx_nota_examen_gratuito_examen', fields: ['examen'])]
class NotaExamenGratuito
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?ParticipanteRanking $participante = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?ExamenGratuito $examen = null;

    #[ORM\Column]
    private int $aciertos = 0;

    #[ORM\Column]
    private int $errores = 0;

    #[ORM\Column]
    private int $totalPreguntas = 0;

    #[ORM\Column(type: Types::DECIMAL, precision: 4, scale: 2)]
    private string $nota = '0.00';

    #[ORM\Column(type: Types::DATETIME_MUTABLE)]
    private ?\DateTimeInterface $publicadaEn = null;

    #[ORM\Column(type: Types::DATETIME_MUTABLE)]
    private ?\DateTimeInterface $actualizadaEn = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getParticipante(): ?ParticipanteRanking
    {
        return $this->participante;
    }

    public function setParticipante(ParticipanteRanking $participante): static
    {
        $this->participante = $participante;

        return $this;
    }

    public function getExamen(): ?ExamenGratuito
    {
        return $this->examen;
    }

    public function setExamen(ExamenGratuito $examen): static
    {
        $this->examen = $examen;

        return $this;
    }

    public function getAciertos(): int
    {
        return $this->aciertos;
    }

    public function setAciertos(int $aciertos): static
    {
        $this->aciertos = $aciertos;

        return $this;
    }

    public function getErrores(): int
    {
        return $this->errores;
    }

    public function setErrores(int $errores): static
    {
        $this->errores = $errores;

        return $this;
    }

    public function getTotalPreguntas(): int
    {
        return $this->totalPreguntas;
    }

    public function setTotalPreguntas(int $totalPreguntas): static
    {
        $this->totalPreguntas = $totalPreguntas;

        return $this;
    }

    public function getNota(): float
    {
        return (float) $this->nota;
    }

    public function setNota(float $nota): static
    {
        $this->nota = number_format($nota, 2, '.', '');

        return $this;
    }

    public function getPublicadaEn(): ?\DateTimeInterface
    {
        return $this->publicadaEn;
    }

    public function setPublicadaEn(\DateTimeInterface $publicadaEn): static
    {
        $this->publicadaEn = $publicadaEn;

        return $this;
    }

    public function getActualizadaEn(): ?\DateTimeInterface
    {
        return $this->actualizadaEn;
    }

    public function setActualizadaEn(\DateTimeInterface $actualizadaEn): static
    {
        $this->actualizadaEn = $actualizadaEn;

        return $this;
    }
}
