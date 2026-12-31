<?php

namespace milk\pureentities\entity\animal;

use milk\pureentities\entity\animal\walking\Villager;
use milk\pureentities\entity\Breedable;
use milk\pureentities\entity\WalkingEntity;
use pocketmine\entity\Creature;
use pocketmine\item\Item;
use pocketmine\entity\Effect;
use pocketmine\entity\Entity;
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\event\Timings;
use pocketmine\math\Vector3;
use pocketmine\Player;

abstract class WalkingAnimal extends WalkingEntity implements Animal{
    use Breedable;

    /** entity being walked towards on purpose: mate, food, parent, owner or prey */
    protected $goal = null;
    private $goalDelay = 0;
    /** ticks left running around after being hurt */
    private $panicTime = 0;
    private $panicTurn = 0;

    public function getSpeed() : float{
        return 0.7;
    }

    public function isPanicking() : bool{
        return $this->panicTime > 0;
    }

    /** run around for at least this many ticks */
    protected function startPanic(int $ticks){
        if(!$this->isPanicking()){
            $this->panicTurn = 0;
        }
        $this->panicTime = max($this->panicTime, $ticks);
    }

    public function getSpeedBoost() : float{
        return $this->isPanicking() ? 1.8 : 1.0;
    }

    public function attack($damage, EntityDamageEvent $source){
        parent::attack($damage, $source);

        // villagers already have their own way of fleeing
        if($source->isCancelled() || $this instanceof Villager){
            return;
        }
        $cause = $source->getCause();
        if($source instanceof EntityDamageByEntityEvent
            || $cause === EntityDamageEvent::CAUSE_FIRE
            || $cause === EntityDamageEvent::CAUSE_FIRE_TICK
            || $cause === EntityDamageEvent::CAUSE_LAVA){
            if(!$this->isPanicking()){
                $this->panicTurn = 0;
            }
            $this->panicTime = 100; // 5 seconds
        }
    }

    /** picks a random spot within 5 blocks, preferring grass */
    private function pickPanicSpot(){
        $best = null;
        $bestScore = -1;
        $y = (int) floor($this->y + 0.05);
        for($i = 0; $i < 10; $i++){
            $x = (int) floor($this->x) + mt_rand(-5, 5);
            $z = (int) floor($this->z) + mt_rand(-5, 5);
            $dx = $x + 0.5 - $this->x;
            $dz = $z + 0.5 - $this->z;
            $length = sqrt($dx * $dx + $dz * $dz);
            // skip spots that are too close, or behind a wall, water or a drop
            if($length < 2 || !$this->isOpen($dx / $length, $dz / $length)){
                continue;
            }
            $below = $this->level->getBlock(new Vector3($x, $y - 1, $z));
            $score = $below->getId() === 2 ? 1 : 0; // 2 = grass
            if($score > $bestScore){
                $bestScore = $score;
                $best = new Vector3($x + 0.5, $this->y, $z + 0.5);
            }
        }
        // nowhere looked safe: try any direction so it doesn't just stand there
        $this->baseTarget = $best ?? new Vector3($this->x + mt_rand(-5, 5), $this->y, $this->z + mt_rand(-5, 5));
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
            $this->panicTurn = 0; // pick a spot as soon as the knockback ends
            $this->jumping = false;
            return;
        }

        if($this->isPanicking()){
            $this->goal = null;
            $this->stayTime = 0;
            $this->moveTime = 100;
            // drop straight down first, start running only after landing
            if(!$this->onGround && !$this->jumping && !$this->isWaterAt($this->y + 0.05)){
                $this->motionX = $this->motionZ = 0;
                $this->panicTurn = 0;
                return;
            }
            $t = $this->baseTarget;
            $reached = !($t instanceof Vector3)
                || ($t->x - $this->x) ** 2 + ($t->z - $this->z) ** 2 < 1;
            // new spot on arrival, or after 2 seconds if it got stuck
            if(--$this->panicTurn <= 0 || $reached){
                $this->panicTurn = 40;
                $this->pickPanicSpot();
            }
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
        if($this->panicTime > 0){
            $this->panicTime -= $tickDiff;
            if($this->panicTime <= 0){
                $this->baseTarget = null;
                $this->moveTime = 0;
            }
        }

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
