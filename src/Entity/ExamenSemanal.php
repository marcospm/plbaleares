<?php

namespace App\Entity;

use App\Repository\ExamenSemanalRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: ExamenSemanalRepository::class)]
class ExamenSemanal
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 255)]
    private ?string $nombre = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $descripcion = null;

    #[ORM\Column(type: Types::DATETIME_MUTABLE)]
    private ?\DateTimeInterface $fechaApertura = null;

    #[ORM\Column(type: Types::DATETIME_MUTABLE)]
    private ?\DateTimeInterface $fechaCierre = null;

    #[ORM\Column(length: 20)]
    private ?string $dificultad = null;

    #[ORM\Column(type: Types::INTEGER, nullable: true)]
    private ?int $numeroPreguntas = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private ?User $creadoPor = null;

    #[ORM\Column(type: 'boolean', options: ['default' => true])]
    private bool $activo = true;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private ?\DateTimeImmutable $fechaCreacion = null;

    #[ORM\ManyToMany(targetEntity: Tema::class)]
    #[ORM\JoinTable(name: 'examen_semanal_tema')]
    private Collection $temas;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true)]
    private ?Municipio $municipio = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true)]
    private ?Convocatoria $convocatoria = null;

    #[ORM\ManyToMany(targetEntity: TemaMunicipal::class)]
    #[ORM\JoinTable(name: 'examen_semanal_tema_municipal')]
    private Collection $temasMunicipales;

    #[ORM\OneToMany(targetEntity: Examen::class, mappedBy: 'examenSemanal')]
    private Collection $examenes;

    #[ORM\Column(length: 50, nullable: true, options: ['default' => 'temas'])]
    private ?string $modoCreacion = 'temas';

    #[ORM\ManyToMany(targetEntity: Pregunta::class)]
    #[ORM\JoinTable(name: 'examen_semanal_pregunta')]
    private Collection $preguntas;

    #[ORM\ManyToMany(targetEntity: PreguntaMunicipal::class)]
    #[ORM\JoinTable(name: 'examen_semanal_pregunta_municipal')]
    private Collection $preguntasMunicipales;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true)]
    private ?Grupo $grupo = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $alumno = null;

    #[ORM\Column(options: ['default' => false])]
    private bool $borrador = false;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $bloqueBorrador = null;

    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $borradorMeta = null;

    #[ORM\Column(options: ['default' => false])]
    private bool $psicotecnico = false;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?DificultadPsicotecnico $dificultadPsicotecnico = null;

    /** @var list<int>|null */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $ejerciciosIds = null;

    public function __construct()
    {
        $this->temas = new ArrayCollection();
        $this->temasMunicipales = new ArrayCollection();
        $this->examenes = new ArrayCollection();
        $this->preguntas = new ArrayCollection();
        $this->preguntasMunicipales = new ArrayCollection();
        $this->fechaCreacion = new \DateTimeImmutable();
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

    public function getDescripcion(): ?string
    {
        return $this->descripcion;
    }

    public function setDescripcion(?string $descripcion): static
    {
        $this->descripcion = $descripcion;

        return $this;
    }

    public function getFechaApertura(): ?\DateTimeInterface
    {
        return $this->fechaApertura;
    }

    public function setFechaApertura(\DateTimeInterface $fechaApertura): static
    {
        $this->fechaApertura = $fechaApertura;

        return $this;
    }

    public function getFechaCierre(): ?\DateTimeInterface
    {
        return $this->fechaCierre;
    }

    public function setFechaCierre(\DateTimeInterface $fechaCierre): static
    {
        $this->fechaCierre = $fechaCierre;

        return $this;
    }

    public function getDificultad(): ?string
    {
        return $this->dificultad;
    }

    public function setDificultad(string $dificultad): static
    {
        $this->dificultad = $dificultad;

        return $this;
    }

    public function getNumeroPreguntas(): ?int
    {
        return $this->numeroPreguntas;
    }

    public function setNumeroPreguntas(?int $numeroPreguntas): static
    {
        $this->numeroPreguntas = $numeroPreguntas;

        return $this;
    }

    public function getCreadoPor(): ?User
    {
        return $this->creadoPor;
    }

    public function setCreadoPor(?User $creadoPor): static
    {
        $this->creadoPor = $creadoPor;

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

    public function getFechaCreacion(): ?\DateTimeImmutable
    {
        return $this->fechaCreacion;
    }

    public function setFechaCreacion(\DateTimeImmutable $fechaCreacion): static
    {
        $this->fechaCreacion = $fechaCreacion;

        return $this;
    }

    /**
     * @return Collection<int, Tema>
     */
    public function getTemas(): Collection
    {
        return $this->temas;
    }

    public function addTema(Tema $tema): static
    {
        if (!$this->temas->contains($tema)) {
            $this->temas->add($tema);
        }

        return $this;
    }

    public function removeTema(Tema $tema): static
    {
        $this->temas->removeElement($tema);

        return $this;
    }

    public function getMunicipio(): ?Municipio
    {
        return $this->municipio;
    }

    public function setMunicipio(?Municipio $municipio): static
    {
        $this->municipio = $municipio;

        return $this;
    }

    /**
     * @return Collection<int, TemaMunicipal>
     */
    public function getTemasMunicipales(): Collection
    {
        return $this->temasMunicipales;
    }

    public function addTemasMunicipale(TemaMunicipal $temasMunicipale): static
    {
        if (!$this->temasMunicipales->contains($temasMunicipale)) {
            $this->temasMunicipales->add($temasMunicipale);
        }

        return $this;
    }

    public function removeTemasMunicipale(TemaMunicipal $temasMunicipale): static
    {
        $this->temasMunicipales->removeElement($temasMunicipale);

        return $this;
    }

    /**
     * @return Collection<int, Examen>
     */
    public function getExamenes(): Collection
    {
        return $this->examenes;
    }

    public function addExamen(Examen $examen): static
    {
        if (!$this->examenes->contains($examen)) {
            $this->examenes->add($examen);
            $examen->setExamenSemanal($this);
        }

        return $this;
    }

    public function removeExamen(Examen $examen): static
    {
        if ($this->examenes->removeElement($examen)) {
            if ($examen->getExamenSemanal() === $this) {
                $examen->setExamenSemanal(null);
            }
        }

        return $this;
    }

    public function getDificultadLabel(): string
    {
        if ($this->isPsicotecnico()) {
            $nivel = $this->getDificultadPsicotecnico();
            if ($nivel !== null) {
                return (string) $nivel->getNombre();
            }
        }

        return match($this->dificultad) {
            'facil' => 'Fácil',
            'moderada' => 'Moderada',
            'dificil' => 'Difícil',
            default => $this->dificultad ?? '',
        };
    }

    public function isPsicotecnico(): bool
    {
        return isset($this->psicotecnico) && $this->psicotecnico;
    }

    public function setPsicotecnico(bool $psicotecnico): static
    {
        $this->psicotecnico = $psicotecnico;

        return $this;
    }

    public function getDificultadPsicotecnico(): ?DificultadPsicotecnico
    {
        return isset($this->dificultadPsicotecnico) ? $this->dificultadPsicotecnico : null;
    }

    public function setDificultadPsicotecnico(?DificultadPsicotecnico $dificultadPsicotecnico): static
    {
        $this->dificultadPsicotecnico = $dificultadPsicotecnico;

        return $this;
    }

    /**
     * @return list<int>
     */
    public function getEjerciciosIds(): array
    {
        $ids = isset($this->ejerciciosIds) ? $this->ejerciciosIds : null;

        return array_values(array_map(static fn ($id): int => (int) $id, $ids ?? []));
    }

    /**
     * @param list<int> $ejerciciosIds
     */
    public function setEjerciciosIds(array $ejerciciosIds): static
    {
        $this->ejerciciosIds = array_values(array_map(static fn ($id): int => (int) $id, $ejerciciosIds));

        return $this;
    }

    public function estaDisponible(): bool
    {
        $ahora = new \DateTime();
        return $this->activo 
            && $this->fechaApertura <= $ahora 
            && $this->fechaCierre >= $ahora;
    }

    public function estaCerrado(): bool
    {
        $ahora = new \DateTime();
        return $this->fechaCierre < $ahora;
    }

    public function estaPendiente(): bool
    {
        $ahora = new \DateTime();
        return $this->activo && $this->fechaApertura > $ahora;
    }

    public function __toString(): string
    {
        return $this->nombre ?? '';
    }

    public function getModoCreacion(): ?string
    {
        return $this->modoCreacion;
    }

    public function setModoCreacion(?string $modoCreacion): static
    {
        $this->modoCreacion = $modoCreacion;

        return $this;
    }

    /**
     * @return Collection<int, Pregunta>
     */
    public function getPreguntas(): Collection
    {
        return $this->preguntas;
    }

    public function addPregunta(Pregunta $pregunta): static
    {
        if (!$this->preguntas->contains($pregunta)) {
            $this->preguntas->add($pregunta);
        }

        return $this;
    }

    public function removePregunta(Pregunta $pregunta): static
    {
        $this->preguntas->removeElement($pregunta);

        return $this;
    }

    /**
     * @return Collection<int, PreguntaMunicipal>
     */
    public function getPreguntasMunicipales(): Collection
    {
        return $this->preguntasMunicipales;
    }

    public function addPreguntasMunicipale(PreguntaMunicipal $preguntasMunicipale): static
    {
        if (!$this->preguntasMunicipales->contains($preguntasMunicipale)) {
            $this->preguntasMunicipales->add($preguntasMunicipale);
        }

        return $this;
    }

    public function removePreguntasMunicipale(PreguntaMunicipal $preguntasMunicipale): static
    {
        $this->preguntasMunicipales->removeElement($preguntasMunicipale);

        return $this;
    }

    public function getConvocatoria(): ?Convocatoria
    {
        return $this->convocatoria;
    }

    public function setConvocatoria(?Convocatoria $convocatoria): static
    {
        $this->convocatoria = $convocatoria;

        return $this;
    }

    public function getGrupo(): ?Grupo
    {
        return $this->grupo;
    }

    public function setGrupo(?Grupo $grupo): static
    {
        $this->grupo = $grupo;

        return $this;
    }

    public function getAlumno(): ?User
    {
        return $this->alumno;
    }

    public function setAlumno(?User $alumno): static
    {
        $this->alumno = $alumno;

        return $this;
    }

    /**
     * Un alumno concreto excluye al grupo: el examen queda solo para esa persona.
     */
    public function dejarSoloAlumnoSiHay(): void
    {
        if ($this->alumno !== null) {
            $this->grupo = null;
        }
    }

    public function visiblePara(User $usuario): bool
    {
        if ($this->alumno !== null) {
            return $this->alumno->getId() === $usuario->getId();
        }

        if ($this->grupo === null) {
            return true;
        }

        foreach ($usuario->getGrupos() as $grupoAlumno) {
            if ($grupoAlumno->getId() === $this->grupo->getId()) {
                return true;
            }
        }

        return false;
    }

    public function isBorrador(): bool
    {
        return $this->borrador;
    }

    public function setBorrador(bool $borrador): static
    {
        $this->borrador = $borrador;

        return $this;
    }

    public function getBloqueBorrador(): ?string
    {
        return $this->bloqueBorrador;
    }

    public function setBloqueBorrador(?string $bloqueBorrador): static
    {
        $this->bloqueBorrador = $bloqueBorrador;

        return $this;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getBorradorMeta(): ?array
    {
        return $this->borradorMeta;
    }

    /**
     * @param array<string, mixed>|null $borradorMeta
     */
    public function setBorradorMeta(?array $borradorMeta): static
    {
        $this->borradorMeta = $borradorMeta;

        return $this;
    }
}
