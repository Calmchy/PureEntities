<?php

namespace milk\pureentities\entity\monster\walking;

use milk\pureentities\entity\monster\WalkingMonster;
use pocketmine\entity\Creature;
use pocketmine\entity\Entity;
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\item\Item;
use pocketmine\Player;

class Spider extends WalkingMonster{
    const NETWORK_ID = 35;

    public $width = 1.3;
    public $height = 1.12;

    public function getSpeed() : float{
        return 1.13;
    }

    public function initEntity(){
        parent::initEntity();

        $this->setMaxHealth(16);
        $this->setDamage([0, 2, 2, 3]);
    }

    public function getName(){
        return "Spider";
    }

    /** wander a few blocks at a time and stop now and then, not in one long straight line */
    protected function checkTarget(){
        $before = $this->baseTarget;
        parent::checkTarget();

        if($this->baseTarget instanceof Creature){
            $this->stayTime = 0;
        }elseif($this->baseTarget !== null && $this->baseTarget !== $before && $this->distanceSquared($this->baseTarget) > 300){
            $angle = deg2rad(mt_rand(0, 359));
            $length = mt_rand(3, 8);
            $this->baseTarget = $this->add(cos($angle) * $length, 0, sin($angle) * $length);
            $this->moveTime = mt_rand(40, 100);
            if(mt_rand(0, 1) === 1){
                $this->stayTime = mt_rand(20, 80);
            }
        }
    }

    public function updateMove($tickDiff){
        $target = parent::updateMove($tickDiff);

        if($target instanceof Creature && !$this->isKnockback()){
            $x = $this->x - $target->x;
            $z = $this->z - $target->z;
            $flat = $x * $x + $z * $z;
            $overlap = ($this->width + $target->width) / 2;

            if($this->y >= $target->y + $target->height * 0.6 && $flat < $overlap * $overlap){
                // on top of the target's head: slide off so it can fight from the ground
                $angle = $flat > 0.01 ? atan2($z, $x) : deg2rad(mt_rand(0, 359));
                $this->move(cos($angle) * 0.3 * $tickDiff, 0, sin($angle) * 0.3 * $tickDiff);
                $this->updateMovement();
            }elseif($this->onGround && !$this->jumping && $flat > 4 && $flat <= 16 && mt_rand(1, 20) === 1){
                $this->jumping = true; // leap at the target
                $this->motionY = 0.4;
            }
        }
        return $target;
    }

    public function attackEntity(Entity $player){
        if($this->attackDelay > 10 && !($this->isFriendly() && $player instanceof Player) && $this->inReach($player, 0.4)){
            $this->attackDelay = 0;

            $ev = new EntityDamageByEntityEvent($this, $player, EntityDamageEvent::CAUSE_ENTITY_ATTACK, $this->getDamage());
            $this->playAttackAnimation();
            $player->attack($ev->getFinalDamage(), $ev);
        }
    }

    public function getDrops(){
        return $this->lastDamageCause instanceof EntityDamageByEntityEvent ? [Item::get(Item::STRING, 0, mt_rand(0, 3))] : [];
    }

}
