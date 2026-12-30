<?php

namespace milk\pureentities\entity\animal\walking;

use milk\pureentities\entity\animal\WalkingAnimal;
use pocketmine\entity\Creature;

class Villager extends WalkingAnimal{
    const NETWORK_ID = 15;

    public $width = 0.6;
    public $height = 1.8;
    public $eyeHeight = 1.62;

    public function getName(){
        return "Villager";
    }

    public function initEntity(){
        $this->setMaxHealth(20);
        parent::initEntity();
    }

    // villagers just wander
    public function targetOption(Creature $creature, float $distance) : bool{
        return false;
    }

    public function getDrops(){
        return [];
    }

}
