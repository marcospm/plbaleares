<?php

namespace App\Entity;

use App\Repository\ConfiguracionNotaRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity(repositoryClass: ConfiguracionNotaRepository::class)]
class ConfiguracionNota
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /** Cada cuántos fallos se resta un acierto en los exámenes de temas. */
    #[ORM\Column]
    #[Assert\Range(min: 1, max: 20)]
    private int $fallosExamen = 4;

    /** Cada cuántos fallos se resta un acierto en los tests psicotécnicos. */
    #[ORM\Column]
    #[Assert\Range(min: 1, max: 20)]
    private int $fallosPsicotecnico = 3;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getFallosExamen(): int
    {
        return $this->fallosExamen;
    }

    public function setFallosExamen(int $fallosExamen): static
    {
        $this->fallosExamen = $fallosExamen;

        return $this;
    }

    public function getFallosPsicotecnico(): int
    {
        return $this->fallosPsicotecnico;
    }

    public function setFallosPsicotecnico(int $fallosPsicotecnico): static
    {
        $this->fallosPsicotecnico = $fallosPsicotecnico;

        return $this;
    }
}
