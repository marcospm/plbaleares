<?php

namespace App\Entity;

use App\Repository\RecursoEspecificoRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: RecursoEspecificoRepository::class)]
class RecursoEspecifico
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 255)]
    private ?string $nombre = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $descripcion = null;

    #[ORM\Column(length: 500, nullable: true)]
    private ?string $rutaArchivo = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $enlace = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $nombreArchivoOriginal = null;

    #[ORM\Column(length: 36, nullable: true)]
    private ?string $lote = null;

    #[ORM\Column(type: Types::DATETIME_MUTABLE)]
    private ?\DateTimeInterface $fechaCreacion = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private ?User $profesor = null;

    #[ORM\ManyToMany(targetEntity: User::class)]
    #[ORM\JoinTable(name: 'recurso_especifico_alumno')]
    private Collection $alumnos;

    #[ORM\ManyToOne(targetEntity: \App\Entity\Grupo::class)]
    #[ORM\JoinColumn(nullable: true)]
    private ?\App\Entity\Grupo $grupo = null;

    #[ORM\Column(options: ['default' => false])]
    private bool $paraTodos = false;

    #[ORM\ManyToMany(targetEntity: Convocatoria::class)]
    #[ORM\JoinTable(name: 'recurso_especifico_convocatoria')]
    private Collection $convocatorias;

    public function __construct()
    {
        $this->alumnos = new ArrayCollection();
        $this->convocatorias = new ArrayCollection();
        $this->fechaCreacion = new \DateTime();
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

    public function getRutaArchivo(): ?string
    {
        return $this->rutaArchivo;
    }

    public function setRutaArchivo(?string $rutaArchivo): static
    {
        $this->rutaArchivo = $rutaArchivo;

        return $this;
    }

    public function getEnlace(): ?string
    {
        return $this->enlace;
    }

    public function setEnlace(?string $enlace): static
    {
        $this->enlace = $enlace;

        return $this;
    }

    public function tieneArchivo(): bool
    {
        return $this->rutaArchivo !== null && $this->rutaArchivo !== '';
    }

    public function esPdf(): bool
    {
        $nombre = strtolower((string) ($this->nombreArchivoOriginal ?: $this->rutaArchivo));

        return str_ends_with($nombre, '.pdf');
    }

    public function tieneEnlace(): bool
    {
        return $this->enlace !== null && trim($this->enlace) !== '';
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

    public function getLote(): ?string
    {
        return $this->lote;
    }

    public function setLote(?string $lote): static
    {
        $this->lote = $lote;

        return $this;
    }

    public function getNombreBase(): string
    {
        $nombre = $this->nombre ?? '';
        if ($this->lote === null || $this->lote === '') {
            return $nombre;
        }

        $separador = ' — ';
        $posicion = strpos($nombre, $separador);
        if ($posicion === false) {
            return $nombre;
        }

        return substr($nombre, 0, $posicion);
    }

    public function getFechaCreacion(): ?\DateTimeInterface
    {
        return $this->fechaCreacion;
    }

    public function setFechaCreacion(\DateTimeInterface $fechaCreacion): static
    {
        $this->fechaCreacion = $fechaCreacion;

        return $this;
    }

    public function getProfesor(): ?User
    {
        return $this->profesor;
    }

    public function setProfesor(?User $profesor): static
    {
        $this->profesor = $profesor;

        return $this;
    }

    /**
     * @return Collection<int, User>
     */
    public function getAlumnos(): Collection
    {
        return $this->alumnos;
    }

    public function addAlumno(User $alumno): static
    {
        if (!$this->alumnos->contains($alumno)) {
            $this->alumnos->add($alumno);
        }

        return $this;
    }

    public function removeAlumno(User $alumno): static
    {
        $this->alumnos->removeElement($alumno);

        return $this;
    }

    public function getGrupo(): ?\App\Entity\Grupo
    {
        return $this->grupo;
    }

    public function setGrupo(?\App\Entity\Grupo $grupo): static
    {
        $this->grupo = $grupo;

        return $this;
    }

    public function isParaTodos(): bool
    {
        return $this->paraTodos;
    }

    public function setParaTodos(bool $paraTodos): static
    {
        $this->paraTodos = $paraTodos;

        return $this;
    }

    /**
     * @return Collection<int, Convocatoria>
     */
    public function getConvocatorias(): Collection
    {
        return $this->convocatorias;
    }

    public function addConvocatoria(Convocatoria $convocatoria): static
    {
        if (!$this->convocatorias->contains($convocatoria)) {
            $this->convocatorias->add($convocatoria);
        }

        return $this;
    }

    public function removeConvocatoria(Convocatoria $convocatoria): static
    {
        $this->convocatorias->removeElement($convocatoria);

        return $this;
    }

    public function __toString(): string
    {
        return $this->nombre ?? '';
    }
}











