<?php

namespace milk\pureentities\entity\animal\walking;

use milk\pureentities\entity\animal\WalkingAnimal;
use pocketmine\entity\Rideable;
use pocketmine\item\Item;
use pocketmine\Player;
use pocketmine\event\entity\EntityDamageByEntityEvent;

class Pig extends WalkingAnimal implements Rideable{
    const NETWORK_ID = 12;

    // Pig dimensions (vanilla 0.14.x: width=0.9, length=0.9, height=0.9)
    public $width = 0.9;
    public $length = 0.9;
    public $height = 0.9;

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