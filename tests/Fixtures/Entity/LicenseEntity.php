<?php

declare(strict_types=1);

namespace Tangible\Doctrine\Tests\Fixtures\Entity;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

/**
 * Fixture entity in the shape MemberSync uses: the table and the join table
 * are named explicitly with the bare plugin prefix (`tngtest_`), which the
 * middleware rewrites to the full prefix at runtime. ensureTablePrefix() must
 * recognise both the entity table and the owning-side many-to-many join table
 * under this spelling.
 */
#[ORM\Entity]
#[ORM\Table(name: 'tngtest_license')]
class LicenseEntity {
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    /** @var Collection<int, ActorEntity> */
    #[ORM\ManyToMany(targetEntity: ActorEntity::class)]
    #[ORM\JoinTable(
        name: 'tngtest_license_actors',
        joinColumns: [new ORM\JoinColumn(name: 'license_id', referencedColumnName: 'id', onDelete: 'CASCADE')],
        inverseJoinColumns: [new ORM\JoinColumn(name: 'actor_id', referencedColumnName: 'id', onDelete: 'CASCADE')],
    )]
    private Collection $actors;

    public function __construct() {
        $this->actors = new ArrayCollection();
    }

    public function getId(): ?int {
        return $this->id;
    }
}
