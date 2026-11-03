<?php

declare(strict_types=1);

namespace Tangible\Doctrine\Tests\Fixtures\Entity;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

/**
 * Fixture entity whose table and join table are both named by the naming
 * strategy: `wp_tngtest_tag_entity` and, for the unnamed many-to-many to
 * ItemEntity, `wp_tngtest_tag_entity_item_entity`.
 */
#[ORM\Entity]
class TagEntity {
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    /** @var Collection<int, ItemEntity> */
    #[ORM\ManyToMany(targetEntity: ItemEntity::class)]
    private Collection $items;

    public function __construct() {
        $this->items = new ArrayCollection();
    }

    public function getId(): ?int {
        return $this->id;
    }
}
