<?php

namespace milk\pureentities\entity\animal\walking;

use milk\pureentities\entity\animal\WalkingAnimal;
use pocketmine\entity\Creature;
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\item\Item;
use pocketmine\math\Math;
use pocketmine\math\Vector3;
use pocketmine\nbt\tag\ByteTag;

/** moves in short hops with a pause on the ground between them */
class Rabbit extends WalkingAnimal{
    const NETWORK_ID = 18;

    /** metadata index of the coat: 0-5 natural colours, 99 killer bunny look */
    const DATA_RABBIT_TYPE = 18;

    /** ticks on the ground between hops: calm, following food, fleeing */
    const HOP_DELAY = 10;
    const HOP_DELAY_TEMPTED = 5;
    const HOP_DELAY_PANIC = 2;
    /** take-off speed upwards, and the higher one for a 1-block step */
    const HOP_VELOCITY = 0.36;
    const HOP_LEDGE_VELOCITY = 0.5;
    /** horizontal speed while airborne, as a multiple of walking speed */
    const HOP_BURST = 1.2;
    const PANIC_BOOST = 1.6;
    /** send motion packets at take-off and landing */
    const SEND_HOP_MOTION = true;

    public $width = 0.4;
    public $height = 0.75;

    private $variant = 0;
    private $hopDelay = 0;
    /** @var Vector3|null where the last hop started */
    private $hopStart = null;
    private $threat = null;
    private $fleeDelay = 0;

    public function getSpeed() : float{
        return 1.2;
    }

    public function getSpeedBoost() : float{
        return $this->isPanicking() ? self::PANIC_BOOST : 1.0;
    }

    public function getName(){
        return "Rabbit";
    }

    public function initEntity(){
        parent::initEntity();

        $this->limitHealth(3);
        $this->setRabbitType(isset($this->namedtag->RabbitType) ? (int) $this->namedtag["RabbitType"] : mt_rand(0, 5));
    }

    public function saveNBT(){
        parent::saveNBT();
        $this->namedtag->RabbitType = new ByteTag("RabbitType", $this->variant);
    }

    public function getRabbitType() : int{
        return $this->variant;
    }

    public function setRabbitType(int $type){
        $this->variant = $type;
        $this->setDataProperty(self::DATA_RABBIT_TYPE, self::DATA_TYPE_BYTE, $type);
    }

    protected function prepareBaby($baby, $mate){
        parent::prepareBaby($baby, $mate);
        $baby->setRabbitType(mt_rand(0, 1) ? $this->variant : $mate->getRabbitType());
    }

    public function getBreedFoods() : array{
        return [Item::CARROT, Item::GOLDEN_CARROT, Item::DANDELION];
    }

    public function attack($damage, EntityDamageEvent $source){
        parent::attack($damage, $source);

        if(!$source->isCancelled() && $source instanceof EntityDamageByEntityEvent){
            $this->threat = $source->getDamager();
            $this->fleeDelay = 0;
            $this->hopDelay = 0;
        }
    }

    protected function checkTarget(){
        // run away from whoever hit it
        if($this->isPanicking() && !$this->isKnockback() && $this->threat !== null && !$this->threat->closed){
            $this->goal = null;
            $this->stayTime = 0;
            $this->moveTime = 100;
            if(--$this->fleeDelay <= 0 || !($this->baseTarget instanceof Vector3)){
                $this->fleeDelay = 20;
                $this->baseTarget = $this->escapePoint($this->threat);
            }
            return;
        }
        if(!$this->isPanicking()){
            $this->threat = null;
        }

        parent::checkTarget();

        // wander a few blocks at a time instead of in one long line
        $target = $this->baseTarget;
        if($target !== null && !($target instanceof Creature) && $this->distanceSquared($target) > 100){
            $angle = deg2rad(mt_rand(0, 359));
            $length = mt_rand(3, 8);
            $this->baseTarget = new Vector3($this->x + cos($angle) * $length, $this->y, $this->z + sin($angle) * $length);
            $this->moveTime = mt_rand(60, 160);
        }
    }

    /** stands still between hops and leaps when the pause is over */
    protected function limitStep($dx, $dz, $tickDiff) : array{
        if($this->inLiquid){
            return [$dx, $dz]; // bobbing, handled like other mobs
        }
        if($this->jumping){
            if(!$this->onGround || $this->motionY > 0){
                return [$this->motionX * self::HOP_BURST * $tickDiff, $this->motionZ * self::HOP_BURST * $tickDiff];
            }
            $this->jumping = false; // landed: the pause starts now
            $this->sendHopMotion(0, 0, 0);
            return [0, 0];
        }
        $target = $this->baseTarget;
        if(!$this->onGround){
            return [$dx, $dz]; // falling
        }
        $this->hopDelay -= $tickDiff;
        if($this->stayTime > 0 || $this->hopDelay > 0 || !($target instanceof Vector3)){
            return [0, 0];
        }

        $x = $target->x - $this->x;
        $z = $target->z - $this->z;
        $distance = $x * $x + $z * $z;
        if($distance < $this->getStopRange()){
            $this->motionX = $this->motionZ = 0;
            return [0, 0];
        }
        // the last hop got nowhere (wall or fence): pick another way
        $start = $this->hopStart;
        if($start !== null && ($this->x - $start->x) ** 2 + ($this->z - $start->z) ** 2 < 0.04){
            $this->hopStart = null;
            $this->hopDelay = self::HOP_DELAY;
            $this->moveTime = 0;
            $this->fleeDelay = 0;
            if(!($target instanceof Creature)){
                $this->baseTarget = null;
            }
            return [0, 0];
        }

        $length = sqrt($distance);
        $speed = $this->getSpeed() * $this->getSpeedBoost() * 0.15;
        $this->motionX = $x / $length * $speed;
        $this->motionZ = $z / $length * $speed;
        $this->yaw = rad2deg(atan2(-$x, $z));
        $this->pitch = 0;

        $this->jumping = true;
        $this->motionY = $this->isStepAhead($x / $length, $z / $length) ? self::HOP_LEDGE_VELOCITY : self::HOP_VELOCITY;
        $this->hopDelay = $this->isPanicking() ? self::HOP_DELAY_PANIC : ($target instanceof Creature ? self::HOP_DELAY_TEMPTED : self::HOP_DELAY);
        $this->hopStart = new Vector3($this->x, $this->y, $this->z);
        $dx = $this->motionX * self::HOP_BURST;
        $dz = $this->motionZ * self::HOP_BURST;
        $this->sendHopMotion($dx, $this->motionY, $dz);
        return [$dx * $tickDiff, $dz * $tickDiff];
    }

    protected function checkJump($dx, $dz){
        // sitting out the pause: nothing to jump over
        if(!$this->inLiquid && !$this->jumping && $this->onGround && $dx == 0 && $dz == 0){
            return false;
        }
        return parent::checkJump($dx, $dz);
    }

    private function isStepAhead($nx, $nz) : bool{
        $ahead = $this->width / 2 + 0.6;
        return $this->level->getBlock(new Vector3(
            Math::floorFloat($this->x + $nx * $ahead),
            Math::floorFloat($this->y + 0.05),
            Math::floorFloat($this->z + $nz * $ahead)
        ))->isSolid();
    }

    private function sendHopMotion($x, $y, $z){
        if(self::SEND_HOP_MOTION){
            $this->level->addEntityMotion($this->chunk->getX(), $this->chunk->getZ(), $this->id, $x, $y, $z);
        }
    }

    public function getDrops(){
        return [];
    }

}
