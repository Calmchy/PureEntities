<?php

namespace milk\pureentities\entity\animal\walking;

use milk\pureentities\entity\animal\WalkingAnimal;
use pocketmine\entity\Rideable;
use pocketmine\item\Item;
use pocketmine\Player;
use pocketmine\event\entity\EntityDamageByEntityEvent;

class Pig extends WalkingAnimal implements Rideable{
    const NETWORK_ID = 12;

    public $width = 1.45;
    public $height = 1.12;

    public function getName(){
        return "Pig";
    }

    public function initEntity(){
        parent::initEntity();

        $this->limitHealth(10);
    }

    public function getBreedFoods() : array{
        return [Item::CARROT, Item::POTATO, Item::BEETROOT];
    }

    public function getDrops(){
        if($this->isBaby()){
            return [];
        }
        if($this->lastDamageCause instanceof EntityDamageByEntityEvent){
            return [Item::get(Item::RAW_PORKCHOP, 0, 1)];
        }
        return [];
    }

}