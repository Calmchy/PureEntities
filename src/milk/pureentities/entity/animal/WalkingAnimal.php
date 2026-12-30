<?php

namespace milk\pureentities\entity\animal;

use milk\pureentities\entity\Breedable;
use milk\pureentities\entity\WalkingEntity;
use pocketmine\entity\Creature;
use pocketmine\item\Item;
use pocketmine\entity\Effect;
use pocketmine\entity\Entity;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\event\Timings;
use pocketmine\math\Vector3;
use pocketmine\Player;

abstract class WalkingAnimal extends WalkingEntity implements Animal{
    use Breedable;

    /** entity being walked towards on purpose: mate, food, parent, owner or prey */
    protected $goal = null;
    private $goalDelay = 0;

    public function getSpeed() : float{
        return 0.7;
    }

    public function initEntity(){
        parent::initEntity();

        if($this->getDataProperty(self::DATA_AGEABLE_FLAGS) === null){
            $this->setDataProperty(self::DATA_AGEABLE_FLAGS, self::DATA_TYPE_BYTE, 0);
        }
        $this->initBreeding();
    }

    public function saveNBT(){
        parent::saveNBT();
        $this->saveBreeding();
    }

    /** sets the health limit and keeps the current health within it */
    protected function limitHealth(int $max){
        $this->setMaxHealth($max);
        if($this->getHealth() > $max){
            $this->setHealth($max);
        }
    }

    // animals choose their goals in findGoal(), never through the hunting search
    public function targetOption(Creature $creature, float $distance) : bool{
        return false;
    }

    public function onInteract(Player $player, Item $item) : bool{
        return $this->feedForBreeding($player, $item);
    }

    protected function findGoal(){
        return $this->findMate() ?? $this->findTempter() ?? $this->findParent();
    }

    protected function getStopDistance(){
        if($this->goal instanceof Player){
            return 4;
        }
        return $this->goal !== null && $this->goal === $this->findParent() ? 4 : 0.7;
    }

    protected function checkTarget(){
        if($this->isKnockback()){
            return;
        }

        if(--$this->goalDelay <= 0 || ($this->goal !== null && ($this->goal->closed || !$this->goal->isAlive()))){
            $this->goalDelay = 5;
            $goal = $this->findGoal();
            if($goal === null && $this->goal !== null){
                $this->baseTarget = null;
                $this->moveTime = 0;
            }
            $this->goal = $goal;
        }

        if($this->goal !== null){
            $this->baseTarget = $this->goal;
            $this->moveTime = 100;
            $this->stayTime = 0;
            return;
        }
        parent::checkTarget();
    }

    public function entityBaseTick($tickDiff = 1, $EnchantL = 0){
        Timings::$timerEntityBaseTick->startTiming();

        $hasUpdate = parent::entityBaseTick($tickDiff, $EnchantL);
        $this->breedTick($tickDiff);

        if(!$this->hasEffect(Effect::WATER_BREATHING) && $this->isInsideOfWater()){
            $hasUpdate = true;
            $airTicks = $this->getDataProperty(self::DATA_AIR) - $tickDiff;
            if($airTicks <= -20){
                $airTicks = 0;
                $ev = new EntityDamageEvent($this, EntityDamageEvent::CAUSE_DROWNING, 2);
                $this->attack($ev->getFinalDamage(), $ev);
            }
            $this->setDataProperty(Entity::DATA_AIR, Entity::DATA_TYPE_SHORT, $airTicks);
        }else{
            $this->setDataProperty(Entity::DATA_AIR, Entity::DATA_TYPE_SHORT, 300);
        }

        Timings::$timerEntityBaseTick->stopTiming();
        return $hasUpdate;
    }

    public function onUpdate($currentTick){
        if(!$this->isAlive()){
            if(++$this->deadTicks >= 23){
                $this->close();
                return false;
            }
            return true;
        }

        $tickDiff = $currentTick - $this->lastUpdate;
        $this->lastUpdate = $currentTick;
        $this->entityBaseTick($tickDiff);

        $target = $this->updateMove($tickDiff);
        if($target instanceof Player){
            if($this->distance($target) <= 2){
                $this->pitch = 22;
                $this->x = $this->lastX;
                $this->y = $this->lastY;
                $this->z = $this->lastZ;
            }
        }elseif(
            $target instanceof Vector3
            && $this->distance($target) <= 1
        ){
            $this->moveTime = 0;
        }
        return true;
    }

}
