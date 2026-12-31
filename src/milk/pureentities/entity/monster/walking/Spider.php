<?php

namespace milk\pureentities\entity\monster\walking;

use milk\pureentities\entity\monster\WalkingMonster;
use pocketmine\entity\Creature;
use pocketmine\entity\Effect;
use pocketmine\entity\Entity;
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\item\Item;
use pocketmine\math\Math;
use pocketmine\math\Vector3;
use pocketmine\Player;

/**
 * AI states:
 *  neutral  - light 12 or more: does not pick new targets
 *  hostile  - light 11 or less: takes the nearest survival player in range, walls do not matter
 *  provoked - hit by a player or golem: hunts the attacker whatever the light
 * A target already taken is kept until it dies, leaves range or stops being a valid target.
 * Movement: climbs walls in its way and leaps at a close target.
 */
class Spider extends WalkingMonster{
    const NETWORK_ID = 35;

    const FOLLOW_RANGE = 16;
    const NEUTRAL_LIGHT = 12;
    /** ticks between target scans and between light checks */
    const SCAN_INTERVAL = 10;
    const LIGHT_INTERVAL = 20;

    const CLIMB_SPEED = 0.2;
    /** ticks without rising before giving up (overhang), then the pause before trying again */
    const CLIMB_STALL = 5;
    const CLIMB_COOLDOWN = 40;

    const LEAP_UP = 0.4;
    const LEAP_FORWARD = 0.35;
    const LEAP_COOLDOWN = 40;

    /** block ids that are never climbed: cobweb, magma */
    const NO_CLIMB = [30, 213];

    public $width = 1.3;
    public $height = 1.12;

    /** @var Creature|null whoever hit this spider */
    private $provoker = null;
    private $scanDelay = 0;
    private $bright = false;
    private $lightDelay = 0;

    private $climbing = false;
    private $climbY = 0;
    private $climbStall = 0;
    private $climbCooldown = 0;

    /** 0 when not leaping, otherwise ticks since take-off */
    private $leapTicks = 0;
    private $leapX = 0;
    private $leapZ = 0;
    private $leapCooldown = 0;

    public function getSpeed() : float{
        return 1.13; // about 3.4 blocks per second
    }

    public function initEntity(){
        parent::initEntity();

        $this->setMaxHealth(16);
        $this->setDamage([0, 2, 2, 3]);
    }

    public function getName(){
        return "Spider";
    }

    public function addEffect(Effect $effect){
        if($effect->getId() === Effect::POISON){
            return; // immune
        }
        parent::addEffect($effect);
    }

    /** block light, or full daylight under open sky */
    private function isBright() : bool{
        $time = $this->level->getTime() % 24000;
        if($this->level->getName() !== "nether" && ($time < 12500 || $time > 23450) && $this->seesSky()){
            return true;
        }
        return $this->level->getBlockLightAt(Math::floorFloat($this->x), Math::floorFloat($this->y + 0.5),
            Math::floorFloat($this->z)) >= self::NEUTRAL_LIGHT;
    }

    public function targetOption(Creature $creature, float $distance) : bool{
        if($creature->closed || !$creature->isAlive() || $creature->getLevel() !== $this->level
            || $distance > self::FOLLOW_RANGE ** 2){
            return false;
        }
        if($creature instanceof Player && (!$creature->spawned || !$creature->isSurvival())){
            return false;
        }
        if($creature === $this->baseTarget || $creature === $this->provoker){
            return true;
        }
        return $creature instanceof Player && !$this->bright;
    }

    protected function checkTarget(){
        if($this->isKnockback()){
            return;
        }
        if($this->baseTarget instanceof Creature){
            if($this->targetOption($this->baseTarget, $this->distanceSquared($this->baseTarget))){
                return;
            }
            $this->baseTarget = $this->provoker = null;
            $this->moveTime = 0;
        }

        if(--$this->scanDelay <= 0){
            $this->scanDelay = self::SCAN_INTERVAL;
            $near = PHP_INT_MAX;
            $found = null;
            foreach($this->level->getPlayers() as $player){
                $distance = $this->distanceSquared($player);
                if($distance < $near && $this->targetOption($player, $distance)){
                    $near = $distance;
                    $found = $player;
                }
            }
            if($found !== null){
                $this->baseTarget = $found;
                $this->stayTime = 0;
                return;
            }
        }

        // idle: stroll a few blocks, often pausing first
        if($this->moveTime <= 0 || !($this->baseTarget instanceof Vector3)){
            $angle = deg2rad(mt_rand(0, 359));
            $length = mt_rand(3, 8);
            $this->baseTarget = $this->add(cos($angle) * $length, 0, sin($angle) * $length);
            $this->moveTime = mt_rand(60, 140);
            $this->stayTime = mt_rand(0, 1) === 1 ? mt_rand(20, 80) : 0;
        }
    }

    public function attack($damage, EntityDamageEvent $source){
        parent::attack($damage, $source);

        if($source->isCancelled() || !($source instanceof EntityDamageByEntityEvent)){
            return;
        }
        $damager = $source->getDamager();
        if(($damager instanceof Player && $damager->isSurvival()) || $damager instanceof IronGolem || $damager instanceof SnowGolem){
            // neutral or idle -> provoked
            $this->provoker = $this->baseTarget = $damager;
            $this->stayTime = 0;
        }
    }

    private function setClimbing(bool $value){
        if($this->climbing === $value){
            return;
        }
        $this->climbing = $value;
        $this->climbStall = 0;
        // only servers that define the climbing flag get it
        $key = Entity::class . "::DATA_FLAG_CLIMBING";
        if(defined($key) && method_exists($this, "setDataFlag")){
            $this->setDataFlag(self::DATA_FLAGS, constant($key), $value);
        }
    }

    /** true if a solid block is just in front of any part of the body */
    private function isWallAhead($dx, $dz) : bool{
        $length = sqrt($dx * $dx + $dz * $dz);
        if($length <= 0){
            return false;
        }
        $nx = $dx / $length;
        $nz = $dz / $length;
        $half = $this->width / 2;
        foreach([0.05 - $half, 0, $half - 0.05] as $side){
            $x = Math::floorFloat($this->x + $nx * ($half + 0.2) - $nz * $side);
            $z = Math::floorFloat($this->z + $nz * ($half + 0.2) + $nx * $side);
            for($y = Math::floorFloat($this->y), $top = Math::floorFloat($this->y + $this->height); $y <= $top; $y++){
                $block = $this->level->getBlock(new Vector3($x, $y, $z));
                if(!$block->isSolid() || in_array($block->getId(), self::NO_CLIMB)){
                    continue;
                }
                $bb = $block->getBoundingBox();
                if($bb !== null && $bb->maxY > $this->y + 0.001 && $bb->minY < $this->y + $this->height){
                    return true;
                }
            }
        }
        return false;
    }

    /** walls are climbed; everything else is left to the walking code */
    protected function checkJump($dx, $dz){
        if($this->climbCooldown > 0){
            $this->climbCooldown--;
        }elseif(!$this->inLiquid && $this->stayTime <= 0 && $this->isWallAhead($dx, $dz)){
            if($this->climbing){
                $this->climbStall = $this->y <= $this->climbY + 0.01 ? $this->climbStall + 1 : 0;
            }
            if($this->climbStall < self::CLIMB_STALL){
                $this->setClimbing(true);
                $this->climbY = $this->y;
                $this->leapTicks = 0;
                $this->jumping = false;
                $this->fallDistance = 0;
                $this->motionY = self::CLIMB_SPEED;
                return true;
            }
            // blocked from above: drop and try elsewhere
            $this->climbCooldown = self::CLIMB_COOLDOWN;
            $this->moveTime = 0;
        }
        $this->setClimbing(false);
        return parent::checkJump($dx, $dz);
    }

    /** a leap keeps its take-off direction until landing */
    protected function limitStep($dx, $dz, $tickDiff) : array{
        return $this->leapTicks > 0 ? [$this->leapX * $tickDiff, $this->leapZ * $tickDiff] : [$dx, $dz];
    }

    /** on the ground, or standing on the floor of 1 block deep water */
    private function canLeap() : bool{
        if(!$this->inLiquid){
            return $this->onGround;
        }
        return !$this->isWaterAt($this->y + 1)
            && $this->level->getBlock(new Vector3(Math::floorFloat($this->x), Math::floorFloat($this->y - 0.1), Math::floorFloat($this->z)))->isSolid();
    }

    private function tryLeap(Creature $target){
        $x = $target->x - $this->x;
        $z = $target->z - $this->z;
        $flat = $x * $x + $z * $z;
        if($this->leapTicks > 0 || $this->leapCooldown > 0 || $this->climbing || $flat <= 4 || $flat > 16
            || abs($target->y - $this->y) > 2 || !$this->canLeap() || mt_rand(1, 5) !== 1 || !$this->canSee($target)){
            return;
        }
        $length = sqrt($flat);
        $this->leapX = $x / $length * self::LEAP_FORWARD;
        $this->leapZ = $z / $length * self::LEAP_FORWARD;
        $this->leapTicks = 1;
        $this->leapCooldown = self::LEAP_COOLDOWN;
        $this->jumping = true;
        $this->motionY = self::LEAP_UP + 0.08; // gravity is taken off before the first move
    }

    public function updateMove($tickDiff){
        $this->lightDelay -= $tickDiff;
        if($this->lightDelay <= 0){
            $this->lightDelay = self::LIGHT_INTERVAL;
            $this->bright = $this->isBright();
        }
        $this->leapCooldown = max(0, $this->leapCooldown - $tickDiff);
        if($this->leapTicks > 0){
            $this->leapTicks += $tickDiff;
            if(($this->leapTicks > 3 && ($this->onGround || $this->inLiquid)) || $this->leapTicks > 30){
                $this->leapTicks = 0;
            }
        }
        if($this->isKnockback()){
            $this->leapTicks = 0;
            $this->setClimbing(false);
        }

        $target = parent::updateMove($tickDiff);
        if($this->isKnockback()){
            return $target;
        }

        if($target instanceof Creature){
            $x = $this->x - $target->x;
            $z = $this->z - $target->z;
            $flat = $x * $x + $z * $z;
            $overlap = ($this->width + $target->width) / 2;

            if($this->y >= $target->y + $target->height * 0.6 && $flat < $overlap * $overlap){
                // on top of the target's head: slide off so it can fight from the ground
                $angle = $flat > 0.01 ? atan2($z, $x) : deg2rad(mt_rand(0, 359));
                $this->move(cos($angle) * 0.3 * $tickDiff, 0, sin($angle) * 0.3 * $tickDiff);
                $this->updateMovement();
            }else{
                $this->tryLeap($target);
            }
        }else{
            $this->idleLook();
        }
        return $target;
    }

    /** while pausing: watch a nearby player or glance around; while strolling: face forward */
    private function idleLook(){
        $yaw = $this->yaw;
        if($this->stayTime > 0){
            if($this->scanDelay === self::SCAN_INTERVAL){
                foreach($this->level->getPlayers() as $player){
                    if($player->spawned && $this->distanceSquared($player) <= 64){
                        $this->yaw = -atan2($player->x - $this->x, $player->z - $this->z) * 180 / M_PI;
                        break;
                    }
                }
            }
            if($yaw === $this->yaw && mt_rand(1, 40) === 1){
                $this->yaw = mt_rand(0, 359);
            }
        }elseif($this->motionX != 0 || $this->motionZ != 0){
            $this->yaw = -atan2($this->motionX, $this->motionZ) * 180 / M_PI;
        }
        $this->pitch = 0;
        if($yaw !== $this->yaw){
            $this->updateMovement();
        }
    }

    public function attackEntity(Entity $player){
        if($this->attackDelay > 20 && !($this->isFriendly() && $player instanceof Player) && $this->inReach($player, 0.4)){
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
