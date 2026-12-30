<?php

namespace milk\pureentities\entity\monster\walking;

use milk\pureentities\entity\monster\WalkingMonster;
use pocketmine\entity\Entity;
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\item\Item;
use pocketmine\math\Vector3;
use pocketmine\entity\Creature;
use pocketmine\Player;

class IronGolem extends WalkingMonster{
    const NETWORK_ID = 20;

    public $width = 1.9;
    public $height = 2.1;

    public function getSpeed() : float{
        return 0.8;
    }

    public function initEntity(){
        $this->setMaxHealth(100);
        parent::initEntity();

        $this->setFriendly(true);
        $this->setDamage([0, 21, 21, 21]);
        $this->setMinDamage([0, 7, 7, 7]);
    }

    protected function canSwim() : bool{
        return false;
    }

    public function getName(){
        return "IronGolem";
    }

    public function attackEntity(Entity $player){
        if($this->attackDelay > 10 && $this->inReach($player, 0.6)){
            $this->attackDelay = 0;

            $ev = new EntityDamageByEntityEvent($this, $player, EntityDamageEvent::CAUSE_ENTITY_ATTACK, $this->getDamage());
            $this->playAttackAnimation();
            $player->attack($ev->getFinalDamage(), $ev);
            $player->setMotion(new Vector3(0, 0.7, 0));
        }
    }

    public function targetOption(Creature $creature, float $distance) : bool{
        // golems only fight hostile mobs, never players, villagers or animals
        return $creature instanceof \milk\pureentities\entity\monster\Monster && !($creature instanceof Wolf) && !$creature->isFriendly() && $creature->isAlive() && $distance <= 100;
    }

    public function getDrops(){
        if($this->lastDamageCause instanceof EntityDamageByEntityEvent){
            switch(mt_rand(0, 2)){
                case 0:
                    return [Item::get(Item::FEATHER, 0, 1)];
                case 1:
                    return [Item::get(Item::CARROT, 0, 1)];
                case 2:
                    return [Item::get(Item::POTATO, 0, 1)];
            }
        }
        return [];
    }

}
