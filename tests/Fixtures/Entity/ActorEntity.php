<?php

declare(strict_types=1);

namespace Tangible\Doctrine\Tests\Fixtures\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * Target side of LicenseEntity's many-to-many. Explicitly named with the bare
 * plugin prefix, like the MemberSync entities.
 */
#[ORM\Entity]
#[ORM\Table(name: 'tngtest_actor')]
class ActorEntity {
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    public function getId(): ?int {
        return $this->id;
    }
}
