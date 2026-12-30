<?php

namespace milk\pureentities\entity\animal\walking;

use milk\pureentities\entity\animal\WalkingAnimal;
use pocketmine\item\Item;
use pocketmine\Player;

class Rabbit extends WalkingAnimal{
    const NETWORK_ID = 18;

    public $width = 0.4;
    public $height = 0.75;

    public function getSpeed() : float{
        return 1.2;
    }
    
    public function getName(){
        return "Rabbit";
    }

    public function initEntity(){
        parent::initEntity();

        $this->limitHealth(3);
    }

    public function getBreedFoods() : array{
        return [Item::CARROT, Item::GOLDEN_CARROT, Item::DANDELION];
    }

    public function getDrops(){
        if($this->isBaby()){
            return [];
        }
        return [];
    }

}