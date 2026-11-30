<?php

namespace App\Entity;

use App\Repository\ExamenPsicotecnicoRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: ExamenPsicotecnicoRepository::class)]
#[ORM\Table(name: 'examen_psicotecnico')]
#[ORM\Index(name: 'idx_examen_psico_usuario_fecha', columns: ['usuario_id', 'fecha'])]
#[ORM\Index(name: 'idx_examen_psico_dificultad', columns: ['dificultad_id'])]
class ExamenPsicotecnico
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?User $usuario = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?DificultadPsicotecnico $dificultad = null;

    #[ORM\Column(length: 80)]
    private ?string $dificultadNombre = null;

    #[ORM\Column(type: Types::JSON)]
    private array $tipos = [];

    #[ORM\Column]
    private ?int $numeroPreguntas = null;

    #[ORM\Column(type: Types::DATETIME_MUTABLE)]
    private ?\DateTimeInterface $fecha = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 4, scale: 2)]
    private ?string $nota = null;

    #[ORM\Column]
    private ?int $aciertos = null;

    #[ORM\Column]
    private ?int $errores = null;

    #[ORM\Column(options: ['default' => 0])]
    private int $enBlanco = 0;

    #[ORM\Column(type: Types::JSON)]
    private array $respuestas = [];

    #[ORM\Column(type: Types::JSON)]
    private array $preguntasIds = [];

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?ExamenSemanal $examenSemanal = null;

    public function __construct()
    {
        $this->fecha = new \DateTime();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUsuario(): ?User
    {
        return $this->usuario;
    }

    public function setUsuario(?User $usuario): static
    {
        $this->usuario = $usuario;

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

    public function getDificultadNombre(): ?string
    {
        return $this->dificultadNombre;
    }

    public function setDificultadNombre(string $dificultadNombre): static
    {
        $this->dificultadNombre = $dificultadNombre;

        return $this;
    }

    /**
     * @return list<string>
     */
    public function getTipos(): array
    {
        return array_values($this->tipos);
    }

    /**
     * @param list<string> $tipos
     */
    public function setTipos(array $tipos): static
    {
        $this->tipos = array_values($tipos);

        return $this;
    }

    public function getNumeroPreguntas(): ?int
    {
        return $this->numeroPreguntas;
    }

    public function setNumeroPreguntas(int $numeroPreguntas): static
    {
        $this->numeroPreguntas = $numeroPreguntas;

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

    public function getNota(): ?string
    {
        return $this->nota;
    }

    public function setNota(string $nota): static
    {
        $this->nota = $nota;

        return $this;
    }

    public function getAciertos(): ?int
    {
        return $this->aciertos;
    }

    public function setAciertos(int $aciertos): static
    {
        $this->aciertos = $aciertos;

        return $this;
    }

    public function getErrores(): ?int
    {
        return $this->errores;
    }

    public function setErrores(int $errores): static
    {
        $this->errores = $errores;

        return $this;
    }

    public function getEnBlanco(): int
    {
        return $this->enBlanco;
    }

    public function setEnBlanco(int $enBlanco): static
    {
        $this->enBlanco = $enBlanco;

        return $this;
    }

    public function getRespuestas(): array
    {
        return $this->respuestas;
    }

    public function setRespuestas(array $respuestas): static
    {
        $this->respuestas = $respuestas;

        return $this;
    }

    /**
     * @return list<int>
     */
    public function getPreguntasIds(): array
    {
        return array_values($this->preguntasIds);
    }

    public function getExamenSemanal(): ?ExamenSemanal
    {
        return $this->examenSemanal;
    }

    public function setExamenSemanal(?ExamenSemanal $examenSemanal): static
    {
        $this->examenSemanal = $examenSemanal;

        return $this;
    }

    /**
     * @param list<int> $preguntasIds
     */
    public function setPreguntasIds(array $preguntasIds): static
    {
        $this->preguntasIds = array_values($preguntasIds);

        return $this;
    }
}
