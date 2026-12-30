<?php

namespace milk\pureentities\entity\monster\walking;

use milk\pureentities\entity\monster\WalkingMonster;
use pocketmine\entity\Entity;
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\item\Item;

class Witch extends WalkingMonster{
    const NETWORK_ID = 45;

    public $width = 0.6;
    public $height = 1.8;
    public $eyeHeight = 1.62;

    public function initEntity(){
        $this->setMaxHealth(26);
        parent::initEntity();

        $this->setDamage([0, 3, 4, 6]);
    }

    public function getName(){
        return "Witch";
    }

    // stay about 5 blocks away while casting
    protected function getStopDistance(){
        return 25;
    }

    public function attackEntity(Entity $player){
        if($this->attackDelay > 60 && $this->distanceSquared($player) <= 64){
            $this->attackDelay = 0;

            $ev = new EntityDamageByEntityEvent($this, $player, EntityDamageEvent::CAUSE_MAGIC, $this->getDamage());
            $this->playAttackAnimation();
            $player->attack($ev->getFinalDamage(), $ev);
        }
    }

    public function getDrops(){
        if($this->lastDamageCause instanceof EntityDamageByEntityEvent){
            return [Item::get(Item::REDSTONE_DUST, 0, mt_rand(0, 2)), Item::get(Item::GLASS_BOTTLE, 0, mt_rand(0, 2))];
        }
        return [];
    }

}
