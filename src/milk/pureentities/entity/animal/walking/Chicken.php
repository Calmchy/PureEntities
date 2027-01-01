<?php

namespace milk\pureentities\entity\animal\walking;

use milk\pureentities\entity\animal\WalkingAnimal;
use pocketmine\item\Item;
use pocketmine\Player;
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\event\entity\EntityDamageEvent;

class Chicken extends WalkingAnimal{
    const NETWORK_ID = 10;

    // Chicken dimensions (vanilla 0.14.x: width=0.4, length=0.4, height=0.7)
    public $width = 0.4;
    public $length = 0.4;
    public $height = 0.7;
    public $eyeHeight = 0.5;

    /** share of the falling speed kept each tick (lower = slower glide) */
    const GLIDE_DAMPING = 0.6;
    /** send motion packets while falling, so the client can flap the wings */
    const SEND_FALL_MOTION = true;

    private $gliding = false;

    public function getName(){
        return "Chicken";
    }

    public function initEntity(){
        parent::initEntity();

        $this->limitHealth(4);
        // with the no-AI flag the client draws a walking chicken as if it were flying
        $this->dataProperties[self::DATA_NO_AI] = [self::DATA_TYPE_BYTE, 0];
    }

    // chickens flutter down slowly: gravity, then damping (settles at 0.12 blocks per tick)
    protected function fallMotionY($motionY) : float{
        $motionY -= 0.08;
        return $motionY < 0 ? $motionY * self::GLIDE_DAMPING : $motionY;
    }

    // the same limit while knocked back
    protected function getMaxFallSpeed() : float{
        return 0.12;
    }

    // falls straight down; a 1-block step jump and swimming still move forward
    protected function limitStep($dx, $dz, $tickDiff) : array{
        if(!$this->onGround && !$this->jumping && !$this->inLiquid){
            return [0, 0];
        }
        return [$dx, $dz];
    }

    protected function onPositionChanged(){
        parent::onPositionChanged();
        $this->fallDistance = 0;
    }

    public function updateMovement(){
        parent::updateMovement();
        if(!self::SEND_FALL_MOTION){
            return;
        }
        $falling = !$this->onGround && !$this->inLiquid && $this->motionY < 0;
        if($falling || $this->gliding){
            // vertical only: the position packets already handle walking. Zero once on landing.
            $this->level->addEntityMotion($this->chunk->getX(), $this->chunk->getZ(), $this->id, 0, $falling ? $this->motionY : 0, 0);
            $this->gliding = $falling;
        }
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
