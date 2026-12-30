<?php

namespace milk\pureentities\entity\monster\walking;

use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\item\Item;

class CaveSpider extends Spider{
    const NETWORK_ID = 40;

    public $width = 0.9;
    public $height = 0.8;

    public function getSpeed() : float{
        return 1.3;
    }

    public function initEntity(){
        parent::initEntity();

        $this->setMaxHealth(12);
        $this->setDamage([0, 2, 3, 3]);
    }

    public function getName(){
        return "CaveSpider";
    }

    public function getDrops(){
        return $this->lastDamageCause instanceof EntityDamageByEntityEvent ? [Item::get(Item::STRING, 0, mt_rand(0, 2))] : [];
    }

}
