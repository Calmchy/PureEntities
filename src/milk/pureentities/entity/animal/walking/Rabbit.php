<?php

namespace milk\pureentities\entity\animal\walking;

use milk\pureentities\entity\animal\WalkingAnimal;
use milk\pureentities\entity\monster\walking\Wolf;
use pocketmine\entity\Creature;
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\item\Item;
use pocketmine\math\Math;
use pocketmine\math\Vector3;
use pocketmine\nbt\tag\ByteTag;
use pocketmine\Player;

/**
 * Moves only by hopping: sits still, turns, leaps in a fixed direction, lands, sits again.
 * Speeds are in blocks per tick, delays in ticks.
 */
class Rabbit extends WalkingAnimal{
    const NETWORK_ID = 18;

    /** metadata index of the coat: 0-5 natural colours, 99 killer bunny look */
    const DATA_RABBIT_TYPE = 18;
    /** named in Genisys (Rabbit::DATA_JUMP_TYPE) but never used there */
    const DATA_JUMP_TYPE = 19;

    /** pause after landing [min, max]: calm, following food, fleeing */
    const DELAY_IDLE = [1, 1];
    const DELAY_TEMPTED = [1, 1];
    const DELAY_PANIC = [1, 1];
    /** babies wait this share of the adult pause */
    const BABY_DELAY_SCALE = 0.6;

    /** take-off speed upwards; LEDGE is used when a 1-block step is in the way */
    const HOP_UP_IDLE = 0.15;
    const HOP_UP_TEMPTED = 0.17;
    const HOP_UP_PANIC = 0.185;
    const HOP_UP_LEDGE = 0.45;
    /** take-off speed forwards, and the share of it kept each tick in the air */
    const HOP_FORWARD_IDLE = 0.16;
    const HOP_FORWARD_TEMPTED = 0.18;
    const HOP_FORWARD_PANIC = 0.22;
    const AIR_DRAG = 0.98;

    /** extra horizontal drag in water, on top of WalkingEntity::WATER_DRAG (lower = slower) */
    const WATER_PADDLE_DRAG = 0.5;
    /** upward kick while submerged, fall per tick otherwise, and how deep counts as submerged */
    const WATER_HOP_UP = 0.14;
    const WATER_SINK = 0.06;
    const WATER_PROBE = 0.25;

    /** flee from untamed wolves / from players not holding food within this range, 0 = never */
    const FEAR_WOLF_RANGE = 8;
    const FEAR_PLAYER_RANGE = 4;

    /**
     * Client animation. None of these is confirmed for a 0.14 client: the server has no
     * jump event of its own. Test them one at a time.
     */
    const SEND_HOP_MOTION = true;   // SetEntityMotionPacket at take-off and landing
    const HOP_ENTITY_EVENT = 1;     // "jump" event id of Java and later Bedrock, 0 = off
    const SEND_JUMP_DATA = true;   // byte at DATA_JUMP_TYPE: 1 in the air, 0 on the ground
    const CLIENT_NO_AI = false;     // other plugin mobs send true

    // Rabbit dimensions (vanilla 0.14.x: width=0.4, length=0.4, height=0.5)
    public $width = 0.4;
    public $length = 0.4;
    public $height = 0.5;

    private $variant = 0;
    private $hopDelay = 0;
    /** pause to take once the current hop lands */
    private $nextDelay = 0;
    private $hopX = 0;
    private $hopZ = 0;
    private $hopYaw = 0;
    /** true only during the tick the rabbit leaves the ground */
    private $launched = false;
    /** @var Vector3|null where the last hop started */
    private $hopStart = null;
    private $threat = null;
    private $fleeDelay = 0;
    private $scanDelay = 0;

    public function getSpeed() : float{
        return 1.2;
    }

    public function getName(){
        return "Rabbit";
    }

    public function initEntity(){
        parent::initEntity();

        $this->limitHealth(3);
        $this->dataProperties[self::DATA_NO_AI] = [self::DATA_TYPE_BYTE, self::CLIENT_NO_AI ? 1 : 0];
        if(isset($this->namedtag->RabbitType)){
            $type = (int) $this->namedtag["RabbitType"];
        }elseif(isset($this->namedtag->Variant)){
            $type = (int) $this->namedtag["Variant"];
        }else{
            $type = mt_rand(0, 5);
        }
        $this->setRabbitType($type);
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
        $wasKnockback = $this->isKnockback();
        parent::attack($damage, $source);

        if(!$source->isCancelled() && $source instanceof EntityDamageByEntityEvent){
            $this->threat = $source->getDamager();
            $this->fleeDelay = 0;
            $this->hopDelay = 0;
        }
        if(!$wasKnockback && $this->isKnockback()){
            // the knockback replaces the hop
            $this->jumping = false;
            $this->hopStart = null;
            $this->hopX = $this->hopZ = 0;
            $this->nextDelay = 0;
        }
    }

    protected function checkTarget(){
        if(--$this->scanDelay <= 0){
            $this->scanDelay = 10;
            $this->watchForDanger();
        }

        // run away from whoever hit or scared it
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

    private function watchForDanger(){
        if(self::FEAR_WOLF_RANGE <= 0 && self::FEAR_PLAYER_RANGE <= 0){
            return;
        }
        foreach($this->level->getEntities() as $entity){
            if($entity instanceof Wolf){
                $range = $entity->isTamed() ? 0 : self::FEAR_WOLF_RANGE;
            }elseif($entity instanceof Player){
                $scary = $entity->spawned && $entity->isSurvival() && !$this->isBreedFood($entity->getInventory()->getItemInHand());
                $range = $scary ? self::FEAR_PLAYER_RANGE : 0;
            }else{
                continue;
            }
            if($range <= 0 || $entity->closed || !$entity->isAlive() || $this->distanceSquared($entity) > $range * $range){
                continue;
            }
            if(!$this->isPanicking()){
                $this->threat = $entity;
                $this->fleeDelay = 0;
                $this->hopDelay = 0;
            }
            $this->startPanic(40);
            return;
        }
    }

    /** replaces walking: no horizontal movement except during a hop */
    protected function limitStep($dx, $dz, $tickDiff) : array{
        if($this->inLiquid){
            if($this->jumping && $this->motionY > 0){
                return [$this->hopX * $tickDiff, $this->hopZ * $tickDiff]; // climbing out
            }
            $this->jumping = false;
            $this->hopStart = null;
            return [$dx * self::WATER_PADDLE_DRAG, $dz * self::WATER_PADDLE_DRAG];
        }
        if(!$this->onGround || ($this->jumping && $this->motionY > 0)){
            // in the air: keep the take-off direction, whatever the target does meanwhile
            $this->motionX = $this->hopX;
            $this->motionZ = $this->hopZ;
            if($this->jumping){
                $this->yaw = $this->hopYaw;
                $this->pitch = 0;
            }
            $step = [$this->hopX * $tickDiff, $this->hopZ * $tickDiff];
            $this->hopX *= self::AIR_DRAG;
            $this->hopZ *= self::AIR_DRAG;
            return $step;
        }

        $this->motionX = $this->motionZ = 0;
        if($this->jumping){
            $this->land();
            return [0, 0];
        }
        $this->hopX = $this->hopZ = 0;

        $target = $this->baseTarget;
        $this->hopDelay -= $tickDiff;
        if($this->stayTime > 0 || $this->hopDelay > 0 || !($target instanceof Vector3)){
            return [0, 0];
        }
        $x = $target->x - $this->x;
        $z = $target->z - $this->z;
        $distance = $x * $x + $z * $z;
        if($distance < $this->getStopRange()){
            return [0, 0];
        }
        // the last hop got nowhere (wall or fence): pick another way
        $start = $this->hopStart;
        if($start !== null && ($this->x - $start->x) ** 2 + ($this->z - $start->z) ** 2 < 0.01){
            $this->hopStart = null;
            $this->hopDelay = self::DELAY_IDLE[0];
            $this->moveTime = 0;
            $this->fleeDelay = 0;
            if(!($target instanceof Creature)){
                $this->baseTarget = null;
            }
            return [0, 0];
        }

        $length = sqrt($distance);
        $this->launch($x / $length, $z / $length, $target instanceof Creature);
        return [$this->hopX * $tickDiff, $this->hopZ * $tickDiff];
    }

    private function launch($nx, $nz, bool $tempted){
        if($this->isPanicking()){
            list($up, $forward, $delay) = [self::HOP_UP_PANIC, self::HOP_FORWARD_PANIC, self::DELAY_PANIC];
        }elseif($tempted){
            list($up, $forward, $delay) = [self::HOP_UP_TEMPTED, self::HOP_FORWARD_TEMPTED, self::DELAY_TEMPTED];
        }else{
            list($up, $forward, $delay) = [self::HOP_UP_IDLE, self::HOP_FORWARD_IDLE, self::DELAY_IDLE];
        }
        $pause = mt_rand($delay[0], $delay[1]);
        $this->nextDelay = $this->isBaby() ? max(1, (int) round($pause * self::BABY_DELAY_SCALE)) : $pause;

        $this->hopX = $this->motionX = $nx * $forward;
        $this->hopZ = $this->motionZ = $nz * $forward;
        $this->motionY = $this->isStepAhead($nx, $nz) ? self::HOP_UP_LEDGE : $up;
        $this->yaw = $this->hopYaw = rad2deg(atan2(-$nx, $nz));
        $this->pitch = 0;
        $this->jumping = true;
        $this->launched = true;
        $this->hopStart = new Vector3($this->x, $this->y, $this->z);

        $this->sendHopMotion($this->hopX, $this->motionY, $this->hopZ);
        if(self::HOP_ENTITY_EVENT > 0){
            $this->sendEntityEvent(self::HOP_ENTITY_EVENT);
        }
        $this->setJumpData(1);
    }

    private function land(){
        $this->jumping = false;
        $this->hopX = $this->hopZ = 0;
        $this->hopDelay = $this->nextDelay;
        $this->sendHopMotion(0, 0, 0);
        $this->setJumpData(0);
    }

    protected function checkJump($dx, $dz){
        if($this->inLiquid){
            return $this->paddle($dx, $dz);
        }
        if($this->launched){
            $this->launched = false;
            return true; // the first tick moves at the full take-off speed
        }
        if($this->jumping){
            $this->motionY = $this->fallMotionY($this->motionY);
            return true;
        }
        return false; // sitting or falling; no walking jumps
    }

    /** no swimming: kicks upward again and again, and hops onto a bank in the way */
    private function paddle($dx, $dz) : bool{
        $motionY = $this->motionY;
        $climbing = $this->jumping && $motionY > 0;
        parent::checkJump($dx, $dz);
        if($this->jumping){
            if(!$climbing){
                $length = sqrt($dx * $dx + $dz * $dz);
                $this->hopX = $dx / $length * self::HOP_FORWARD_IDLE;
                $this->hopZ = $dz / $length * self::HOP_FORWARD_IDLE;
                $this->hopYaw = $this->yaw;
                $this->nextDelay = self::DELAY_IDLE[0];
            }
            return true;
        }
        $this->motionY = $this->isWaterAt($this->y + self::WATER_PROBE)
            ? self::WATER_HOP_UP
            : max($motionY - self::WATER_SINK, -self::WATER_MAX_SPEED);
        return true;
    }

    /** a 1-block step anywhere along the first part of the hop, including its corners */
    private function isStepAhead($nx, $nz) : bool{
        $half = $this->width / 2;
        $y = Math::floorFloat($this->y + 0.05);
        foreach([0.1, 0.3, 0.5] as $distance){
            foreach([-$half, 0, $half] as $side){
                $x = Math::floorFloat($this->x + $nx * ($half + $distance) - $nz * $side);
                $z = Math::floorFloat($this->z + $nz * ($half + $distance) + $nx * $side);
                if($this->level->getBlock(new Vector3($x, $y, $z))->isSolid()
                    && !$this->level->getBlock(new Vector3($x, $y + 1, $z))->isSolid()){
                    return true;
                }
            }
        }
        return false;
    }

    /** nothing is sent while the rabbit sits still */
    public function updateMovement(){
        if($this->lastX === $this->x && $this->lastY === $this->y && $this->lastZ === $this->z
            && $this->lastYaw === $this->yaw && $this->lastPitch === $this->pitch){
            return;
        }
        parent::updateMovement();
    }

    private function sendHopMotion($x, $y, $z){
        if(self::SEND_HOP_MOTION){
            $this->level->addEntityMotion($this->chunk->getX(), $this->chunk->getZ(), $this->id, $x, $y, $z);
        }
    }

    private function setJumpData(int $value){
        if(self::SEND_JUMP_DATA){
            $this->setDataProperty(self::DATA_JUMP_TYPE, self::DATA_TYPE_BYTE, $value);
        }
    }

    public function getDrops(){
        if($this->isBaby()){
            return [];
        }
        $drops = [];
        if(mt_rand(0, 1)){
            $drops[] = Item::get(Item::RABBIT_HIDE, 0, 1);
        }
        if(mt_rand(0, 1)){
            $drops[] = Item::get($this->fireTicks > 0 ? Item::COOKED_RABBIT : Item::RAW_RABBIT, 0, 1);
        }
        $cause = $this->lastDamageCause;
        if($cause instanceof EntityDamageByEntityEvent && $cause->getDamager() instanceof Player && mt_rand(1, 10) === 1){
            $drops[] = Item::get(Item::RABBIT_FOOT, 0, 1);
        }
        return $drops;
    }

}
