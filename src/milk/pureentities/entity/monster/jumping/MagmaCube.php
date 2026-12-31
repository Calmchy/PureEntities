<?php

namespace milk\pureentities\entity\monster\jumping;

use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\item\Item;
use pocketmine\level\particle\FlameParticle;
use pocketmine\level\particle\LavaParticle;
use pocketmine\math\Math;
use pocketmine\math\Vector3;

/** a slime that jumps higher and less often, hurts at every size and ignores fire, lava and falls */
class MagmaCube extends Slime{
    const NETWORK_ID = 42;

    /** ticks on the ground between hops: idle and chasing (min, max) */
    const IDLE_DELAY = [40, 120];
    const CHASE_DELAY = [10, 30];
    /** hop velocity is HOP_UP + HOP_PER_SIZE * size */
    const HOP_PER_SIZE = 0.08;
    const LAVA_BUOYANCY = 0.06;
    const LAVA_MAX = 0.18;
    /** hop off the lava surface is HOP_UP + LAVA_HOP_PER_SIZE * size */
    const LAVA_HOP_PER_SIZE = 0.05;
    const MIN_ATTACK_SIZE = 1;
    /** armor points per point of size, each blocking 4% */
    const ARMOR_PER_SIZE = 3;

    public function getName(){
        return "MagmaCube";
    }

    public function initEntity(){
        $this->fireProof = true;
        parent::initEntity();
        $this->extinguish();
    }

    protected function getDamageTable(int $size) : array{
        return $size === 1 ? [0, 2, 3, 4] : ($size === 2 ? [0, 3, 4, 6] : [0, 4, 6, 9]);
    }

    protected function getHopVelocity() : float{
        return static::HOP_UP + static::HOP_PER_SIZE * $this->getSize();
    }

    protected function getLiquidPhysics() : array{
        $id = $this->level->getBlockIdAt(Math::floorFloat($this->x), Math::floorFloat($this->y + 0.05), Math::floorFloat($this->z));
        if($id !== 10 && $id !== 11){
            return parent::getLiquidPhysics();
        }
        return [static::LAVA_BUOYANCY, static::LAVA_MAX, static::HOP_UP + static::LAVA_HOP_PER_SIZE * $this->getSize()];
    }

    public function setOnFire($seconds){
    }

    public function fall($fallDistance){
    }

    public function attack($damage, EntityDamageEvent $source){
        $cause = $source->getCause();
        if($cause === EntityDamageEvent::CAUSE_FIRE || $cause === EntityDamageEvent::CAUSE_FIRE_TICK
            || $cause === EntityDamageEvent::CAUSE_LAVA || $cause === EntityDamageEvent::CAUSE_FALL){
            $source->setCancelled();
            return;
        }
        // natural armor, against hits and explosions only
        if($source instanceof EntityDamageByEntityEvent || $cause === EntityDamageEvent::CAUSE_BLOCK_EXPLOSION){
            $left = 1 - 0.04 * static::ARMOR_PER_SIZE * $this->getSize();
            $source->setDamage(max(1, round($source->getDamage() * $left)));
            $damage = $source->getFinalDamage();
        }
        parent::attack($damage, $source);
    }

    protected function landEffect(){
        $half = $this->width / 2;
        for($i = 0; $i < 4 * $this->getSize(); $i++){
            $pos = new Vector3($this->x + mt_rand(-100, 100) / 100 * $half, $this->y + 0.1,
                $this->z + mt_rand(-100, 100) / 100 * $half);
            $this->level->addParticle($i % 4 === 0 ? new LavaParticle($pos) : new FlameParticle($pos));
        }
    }

    public function getDrops(){
        if($this->getSize() > 1 && $this->lastDamageCause instanceof EntityDamageByEntityEvent){
            return [Item::get(Item::MAGMA_CREAM, 0, mt_rand(0, 1))];
        }
        return [];
    }
}
