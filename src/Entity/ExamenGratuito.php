<?php

namespace App\Entity;

use App\Repository\ExamenGratuitoRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity(repositoryClass: ExamenGratuitoRepository::class)]
#[ORM\Table(name: 'examen_gratuito')]
#[ORM\Index(name: 'idx_examen_gratuito_activo', columns: ['activo'])]
class ExamenGratuito
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 255)]
    #[Assert\NotBlank(message: 'Escribe el nombre del examen.')]
    #[Assert\Length(max: 255)]
    private ?string $nombre = null;

    #[ORM\Column(length: 255)]
    private ?string $nombreArchivo = null;

    #[ORM\Column(length: 20, enumType: TipoExamenGratuito::class, options: ['default' => 'temario'])]
    private TipoExamenGratuito $tipo = TipoExamenGratuito::TEMARIO;

    #[ORM\Column(options: ['default' => 0])]
    private int $descargas = 0;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, nullable: true)]
    private ?\DateTimeInterface $ultimaDescarga = null;

    #[ORM\Column(options: ['default' => true])]
    private bool $activo = true;

    #[ORM\Column(type: Types::DATETIME_MUTABLE)]
    private ?\DateTimeInterface $fechaSubida = null;

    public function __construct()
    {
        $this->fechaSubida = new \DateTime();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getNombre(): ?string
    {
        return $this->nombre;
    }

    public function setNombre(string $nombre): static
    {
        $this->nombre = $nombre;

        return $this;
    }

    public function getNombreArchivo(): ?string
    {
        return $this->nombreArchivo;
    }

    public function setNombreArchivo(string $nombreArchivo): static
    {
        $this->nombreArchivo = $nombreArchivo;

        return $this;
    }

    public function getTipo(): TipoExamenGratuito
    {
        return $this->tipo;
    }

    public function setTipo(TipoExamenGratuito $tipo): static
    {
        $this->tipo = $tipo;

        return $this;
    }

    public function getResumen(): string
    {
        $preguntas = $this->tipo->preguntas();

        return match ($this->tipo) {
            TipoExamenGratuito::TEMARIO => $preguntas . ' preguntas del temario general',
            TipoExamenGratuito::PSICOTECNICO => $preguntas . ' preguntas de psicotécnicos',
            TipoExamenGratuito::ORDENANZAS => $this->resumenOrdenanzas($preguntas),
        };
    }

    private function resumenOrdenanzas(int $preguntas): string
    {
        $lugar = trim((string) preg_replace('/\s+/u', ' ', (string) $this->nombre));
        $lugar = trim((string) preg_replace('/^(?:test|oomm)\b\s*/iu', '', $lugar));
        $lugar = trim((string) preg_replace('/^(?:test|oomm)\b\s*/iu', '', $lugar));
        if ($lugar === '') {
            return $preguntas . ' preguntas de ordenanzas municipales';
        }

        return $preguntas . ' preguntas de las ordenanzas de ' . $lugar;
    }

    public function getDescargas(): int
    {
        return $this->descargas;
    }

    public function setDescargas(int $descargas): static
    {
        $this->descargas = $descargas;

        return $this;
    }

    public function getUltimaDescarga(): ?\DateTimeInterface
    {
        return $this->ultimaDescarga;
    }

    public function setUltimaDescarga(?\DateTimeInterface $ultimaDescarga): static
    {
        $this->ultimaDescarga = $ultimaDescarga;

        return $this;
    }

    public function isActivo(): bool
    {
        return $this->activo;
    }

    public function setActivo(bool $activo): static
    {
        $this->activo = $activo;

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
}
