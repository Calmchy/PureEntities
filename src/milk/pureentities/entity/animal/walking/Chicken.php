<?php

namespace milk\pureentities\entity\animal\walking;

use milk\pureentities\entity\animal\WalkingAnimal;
use pocketmine\item\Item;
use pocketmine\Player;
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\event\entity\EntityDamageEvent;

class Chicken extends WalkingAnimal{
    const NETWORK_ID = 10;

    public $width = 0.4;
    public $height = 0.7;
    public $eyeHeight = 0.7;

    public function getName(){
        return "Chicken";
    }

    public function initEntity(){
        parent::initEntity();

        $this->limitHealth(4);
    }

    // chickens flutter down slowly
    protected function getMaxFallSpeed() : float{
        return 0.1;
    }

    // and never take fall damage
    public function attack($damage, EntityDamageEvent $source){
        if($source->getCause() === EntityDamageEvent::CAUSE_FALL){
            return;
        }
        parent::attack($damage, $source);
    }

    public function getBreedFoods() : array{
        return [Item::SEEDS, Item::MELON_SEEDS, Item::PUMPKIN_SEEDS, Item::BEETROOT_SEEDS];
    }

    public function getDrops(){
        if($this->isBaby()){
            return [];
        }
        if($this->lastDamageCause instanceof EntityDamageByEntityEvent){
            switch(mt_rand(0, 2)){
                case 0:
                    return [Item::get(Item::RAW_CHICKEN, 0, 1)];
                case 1:
                    return [Item::get(Item::EGG, 0, 1)];
                case 2:
                    return [Item::get(Item::FEATHER, 0, 1)];
            }
        }
        return [];
    }

}
