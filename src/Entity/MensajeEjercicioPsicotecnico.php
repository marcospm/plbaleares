<?php

namespace App\Entity;

use App\Repository\MensajeEjercicioPsicotecnicoRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: MensajeEjercicioPsicotecnicoRepository::class)]
#[ORM\Table(name: 'mensaje_ejercicio_psicotecnico')]
class MensajeEjercicioPsicotecnico
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?EjercicioPsicotecnico $ejercicio = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?User $autor = null;

    #[ORM\Column(type: Types::TEXT)]
    private ?string $mensaje = null;

    #[ORM\Column(type: Types::DATETIME_MUTABLE)]
    private ?\DateTimeInterface $fechaCreacion = null;

    #[ORM\ManyToOne(targetEntity: self::class, inversedBy: 'respuestas')]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    private ?self $mensajePadre = null;

    /**
     * @var Collection<int, self>
     */
    #[ORM\OneToMany(targetEntity: self::class, mappedBy: 'mensajePadre', cascade: ['remove'])]
    private Collection $respuestas;

    #[ORM\Column(type: 'boolean', options: ['default' => false])]
    private bool $esRespuesta = false;

    public function __construct()
    {
        $this->respuestas = new ArrayCollection();
        $this->fechaCreacion = new \DateTime();
        $this->esRespuesta = false;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getEjercicio(): ?EjercicioPsicotecnico
    {
        return $this->ejercicio;
    }

    public function setEjercicio(?EjercicioPsicotecnico $ejercicio): static
    {
        $this->ejercicio = $ejercicio;

        return $this;
    }

    public function getAutor(): ?User
    {
        return $this->autor;
    }

    public function setAutor(?User $autor): static
    {
        $this->autor = $autor;

        return $this;
    }

    public function getMensaje(): ?string
    {
        return $this->mensaje;
    }

    public function setMensaje(string $mensaje): static
    {
        $this->mensaje = $mensaje;

        return $this;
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

    public function getMensajePadre(): ?self
    {
        return $this->mensajePadre;
    }

    public function setMensajePadre(?self $mensajePadre): static
    {
        $this->mensajePadre = $mensajePadre;

        return $this;
    }

    /**
     * @return Collection<int, self>
     */
    public function getRespuestas(): Collection
    {
        return $this->respuestas;
    }

    public function addRespuesta(self $respuesta): static
    {
        if (!$this->respuestas->contains($respuesta)) {
            $this->respuestas->add($respuesta);
            $respuesta->setMensajePadre($this);
        }

        return $this;
    }

    public function removeRespuesta(self $respuesta): static
    {
        if ($this->respuestas->removeElement($respuesta) && $respuesta->getMensajePadre() === $this) {
            $respuesta->setMensajePadre(null);
        }

        return $this;
    }

    public function isEsRespuesta(): bool
    {
        return $this->esRespuesta;
    }

    public function setEsRespuesta(bool $esRespuesta): static
    {
        $this->esRespuesta = $esRespuesta;

        return $this;
    }

    public function esDeProfesor(): bool
    {
        return $this->autor && (
            in_array('ROLE_PROFESOR', $this->autor->getRoles(), true)
            || in_array('ROLE_ADMIN', $this->autor->getRoles(), true)
        );
    }
}
