<?php

namespace milk\pureentities\entity\monster\walking;

use pocketmine\entity\Effect;
use pocketmine\entity\Entity;
use pocketmine\entity\Living;
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\item\Item;

class CaveSpider extends Spider{
    const NETWORK_ID = 40;

    /** poison ticks by difficulty: peaceful, easy, normal (7 s), hard (15 s) */
    const POISON_TICKS = [0, 0, 140, 300];

    // Cave Spider dimensions (vanilla 0.14.x: width=0.7, length=0.7, height=0.5)
    public $width = 0.7;
    public $length = 0.7;
    public $height = 0.5;

    public function initEntity(){
        parent::initEntity();

        $this->setMaxHealth(12);
        $this->setDamage([0, 2, 3, 3]);
    }

    public function getName(){
        return "CaveSpider";
    }

    protected function onBite(Entity $target){
        // difficulty-scaled Poison I; nothing on easy
        $ticks = self::POISON_TICKS[$this->server->getDifficulty()] ?? 0;
        if($ticks > 0 && $target instanceof Living && $target->isAlive()){
            $target->addEffect(Effect::getEffect(Effect::POISON)->setDuration($ticks)->setAmplifier(0));
        }
    }

    public function getDrops(){
        return $this->lastDamageCause instanceof EntityDamageByEntityEvent ? [Item::get(Item::STRING, 0, mt_rand(0, 2))] : [];
    }

}
