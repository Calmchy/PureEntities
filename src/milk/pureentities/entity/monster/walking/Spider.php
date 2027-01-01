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
 *  neutral  - effective light 12 or more: does not pick new targets
 *  hostile  - effective light 11 or less: takes the nearest survival player in range, walls do not matter
 *  provoked - hit by a player or golem: hunts the attacker whatever the light
 * A target is kept until it dies, leaves range or stops being valid; an unprovoked chase
 * is also given up after a while in bright light.
 * Movement: climbs walls in its way and leaps at a close target.
 */
class Spider extends WalkingMonster{
    const NETWORK_ID = 35;

    const FOLLOW_RANGE = 16;
    const NEUTRAL_LIGHT = 12;
    /** ticks between target scans while there is no target: a short, natural reaction time */
    const SCAN_INTERVAL = 10;
    /** in bright light an unprovoked chase is given up with a 1 in this chance each tick */
    const GIVE_UP_CHANCE = 100;
    /** ticks between bites; separate from LEAP_COOLDOWN */
    const ATTACK_COOLDOWN = 20;

    /*
     * Speed tuning, in blocks per tick (x20 = blocks per second).
     * A player walks about 4.3 and sprints about 5.6 blocks per second.
     */
    const CHASE_STEP = 0.15;  // 3.0 b/s, a walking player pulls away
    const STROLL_STEP = 0.07; // 1.4 b/s

    const CLIMB_SPEED = 0.12; // about 2.4 blocks per second, close to vanilla
    /** ticks without rising before giving up (overhang), then the pause before trying again */
    const CLIMB_STALL = 5;
    const CLIMB_COOLDOWN = 40;

    /** height difference from which the target counts as above or below */
    const LEVEL_GAP = 0.9;

    const LEAP_UP = 0.4;
    const LEAP_FORWARD = 0.22; // 4.4 b/s, a short pounce
    const LEAP_COOLDOWN = 40;

    /** block ids that are never climbed: cobweb, magma */
    const NO_CLIMB = [30, 213];

    // Spider dimensions (vanilla 0.14.x: width=1.4, length=1.4, height=0.9)
    public $width = 1.4;
    public $length = 1.4;
    public $height = 0.9;

    /** @var Creature|null whoever hit this spider */
    private $provoker = null;
    private $scanDelay = 0;
    private $bright = false;
    private $lightTick = -1;

    private $climbing = false;
    private $climbY = 0;
    private $climbStall = 0;
    private $climbCooldown = 0;

    /** last direction towards the wall being climbed */
    private $climbDX = 0;
    private $climbDZ = 0;

    /** @var Vector3|null edge to walk to when the target is below */
    private $ledge = null;
    private $ledgeDelay = 0;

    /** 0 when not leaping, otherwise ticks since take-off */
    private $leapTicks = 0;
    private $leapX = 0;
    private $leapZ = 0;
    private $leapCooldown = 0;

    public function getSpeed() : float{
        // WalkingEntity moves getSpeed() * 0.15 blocks per tick
        return ($this->baseTarget instanceof Creature ? self::CHASE_STEP : self::STROLL_STEP) / 0.15;
    }

    public function initEntity(){
        parent::initEntity();

        $this->setMaxHealth(16);
        $this->setDamage([0, 2, 2, 3]);
        $this->attackDelay = self::ATTACK_COOLDOWN; // a new spider can bite at once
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

    /*
     * Effective light = max(block light, sky light - darkening for time and weather).
     *
     * The stored sky light is not used: this server generation does not reliably update it when
     * blocks change. Sky light is worked out live instead: 15 under open sky, minus 1 for each
     * block it has to travel sideways. So under a tree or beside a window still counts as lit.
     * Sky light is measured at head height, so a floating spider is not "roofed" by its own water.
     * Only the threshold matters, so the search stops as soon as the light could not reach 12.
     */
    private function isBright() : bool{
        $tick = $this->server->getTick();
        if($this->lightTick !== $tick){ // at most one calculation per tick
            $this->lightTick = $tick;
            $x = Math::floorFloat($this->x);
            $y = Math::floorFloat($this->y + 0.5);
            $z = Math::floorFloat($this->z);
            $this->bright = $this->level->getBlockLightAt($x, $y, $z) >= self::NEUTRAL_LIGHT
                || ($this->level->getName() !== "nether"
                    && $this->hasSkyWithin($x, Math::floorFloat($this->y + $this->height), $z, 15 - $this->getSkyDarkening() - self::NEUTRAL_LIGHT));
        }
        return $this->bright;
    }

    /** how much is taken off sky light: 0 at a clear noon, 11 at night (the vanilla formula) */
    private function getSkyDarkening() : int{
        $day = fmod($this->level->getTime() % 24000 / 24000 + 0.75, 1);
        $angle = ($day * 2 + 0.5 - cos($day * M_PI) / 2) / 3;
        $light = max(0, min(1, cos($angle * 2 * M_PI) * 2 + 0.5));
        if(method_exists($this->level, "getWeather")){
            $weather = $this->level->getWeather();
            if($weather->isRainyThunder()){
                $light *= (11 / 16) ** 2;
            }elseif($weather->isRainy()){
                $light *= 11 / 16;
            }
        }
        return (int) ((1 - $light) * 11);
    }

    /** true if open sky is at most $steps blocks away sideways, going around solid blocks */
    private function hasSkyWithin(int $x, int $y, int $z, int $steps) : bool{
        if($steps < 0){
            return false; // too dark outside to matter
        }
        $edge = [[$x, $z]];
        $seen = ["$x:$z" => true];
        for($step = 0; $step <= $steps; $step++){
            $next = [];
            foreach($edge as list($cx, $cz)){
                if(!$this->hasRoof($cx, $y, $cz, 128)){
                    return true;
                }
                if($step === $steps){
                    continue;
                }
                foreach([[1, 0], [-1, 0], [0, 1], [0, -1]] as list($i, $k)){
                    $nx = $cx + $i;
                    $nz = $cz + $k;
                    if(isset($seen["$nx:$nz"])){
                        continue;
                    }
                    $seen["$nx:$nz"] = true;
                    $block = $this->level->getBlock(new Vector3($nx, $y, $nz));
                    if(!$block->isSolid() || $block->isTransparent()){
                        $next[] = [$nx, $nz];
                    }
                }
            }
            $edge = $next;
        }
        return false;
    }

    public function targetOption(Creature $creature, float $distance) : bool{
        if($creature->closed || !$creature->isAlive() || $creature->getLevel() !== $this->level
            || $distance > self::FOLLOW_RANGE ** 2){
            return false;
        }
        if($creature instanceof Player && (!$creature->spawned || !$creature->isSurvival())){
            return false;
        }
        // aggro persistence: light is never re-checked for a target already locked or a provoker,
        // so only death, range, disconnect or a change of level/gamemode ends the chase
        if($creature === $this->baseTarget || $creature === $this->provoker){
            return true;
        }
        // light is checked only now, when a player is really in range, so it is never stale
        return $creature instanceof Player && !$this->isBright();
    }

    protected function checkTarget(){
        if($this->isKnockback()){
            return;
        }
        if($this->baseTarget instanceof Creature){
            // daylight calms a spider that was not hit
            $giveUp = $this->baseTarget !== $this->provoker && mt_rand(1, self::GIVE_UP_CHANCE) === 1 && $this->isBright();
            if(!$giveUp && $this->targetOption($this->baseTarget, $this->distanceSquared($this->baseTarget))){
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
            if($damager !== $this->baseTarget){
                // new enemy: bite ready at once. Further hits do not reset it (no faster biting)
                $this->attackDelay = self::ATTACK_COOLDOWN;
                $this->scanDelay = 0;
            }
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

    /** height of the chased target above the feet; 0 when only strolling */
    private function targetHeight() : float{
        return $this->baseTarget instanceof Creature ? $this->baseTarget->y - $this->y : 0;
    }

    /** do not stop short while the target is higher or lower: keep going to reach it */
    protected function getStopDistance(){
        return abs($this->targetHeight()) > self::LEVEL_GAP ? 0.01 : parent::getStopDistance();
    }

    /** climbs walls up, crawls down them; everything else is left to the walking code */
    protected function checkJump($dx, $dz){
        $height = $this->targetHeight();
        if($this->climbCooldown > 0){
            $this->climbCooldown--;
        }

        // target below: crawl down the wall instead of dropping, and never climb back up
        if($height < -self::LEVEL_GAP){
            $this->setClimbing(false);
            if(!$this->onGround && !$this->inLiquid && $this->leapTicks === 0 && $this->isWallAround()){
                $this->jumping = false;
                $this->fallDistance = 0;
                $this->motionY = -self::CLIMB_SPEED;
                return true;
            }
            return parent::checkJump($dx, $dz);
        }

        // keep hold of the wall even if the step is zero for a moment
        $wx = $dx;
        $wz = $dz;
        if($this->climbing && abs($wx) + abs($wz) < 0.001){
            $wx = $this->climbDX;
            $wz = $this->climbDZ;
        }
        if($this->climbCooldown <= 0 && !$this->inLiquid && $this->stayTime <= 0 && $this->isWallAhead($wx, $wz)){
            if($this->climbing){
                $this->climbStall = $this->y <= $this->climbY + 0.01 ? $this->climbStall + 1 : 0;
            }
            if($this->climbStall < self::CLIMB_STALL){
                $this->setClimbing(true);
                $this->climbDX = $wx;
                $this->climbDZ = $wz;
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

    private function isWallAround() : bool{
        return $this->isWallAhead(1, 0) || $this->isWallAhead(-1, 0) || $this->isWallAhead(0, 1) || $this->isWallAhead(0, -1);
    }

    /** true if no solid block is in the layer $y under a body centred on $x, $z */
    private function isClear($x, $y, $z) : bool{
        $half = $this->width / 2;
        for($i = Math::floorFloat($x - $half); $i <= Math::floorFloat($x + $half); $i++){
            for($k = Math::floorFloat($z - $half); $k <= Math::floorFloat($z + $half); $k++){
                if($this->level->getBlock(new Vector3($i, $y, $k))->isSolid()){
                    return false;
                }
            }
        }
        return true;
    }

    /** the spot past an edge that gives the shortest way down to the target, or null */
    private function findLedge(Creature $target){
        $best = null;
        $near = PHP_INT_MAX;
        $body = Math::floorFloat($this->y + 0.1);
        $floor = Math::floorFloat($this->y - 0.1);
        for($turn = 0; $turn < 16; $turn++){
            $nx = cos($turn * M_PI / 8);
            $nz = sin($turn * M_PI / 8);
            for($d = 0.25; $d <= 6; $d += 0.25){
                $x = $this->x + $nx * $d;
                $z = $this->z + $nz * $d;
                if(!$this->isClear($x, $body, $z)){
                    break; // a wall is in the way
                }
                if($this->isClear($x, $floor, $z)){
                    $cost = $d + sqrt(($target->x - $x) ** 2 + ($target->z - $z) ** 2);
                    if($cost < $near){
                        $near = $cost;
                        $best = new Vector3($x + $nx * 0.3, $this->y, $z + $nz * 0.3);
                    }
                    break;
                }
            }
        }
        return $best;
    }

    /** a leap keeps its take-off direction until landing */
    protected function limitStep($dx, $dz, $tickDiff) : array{
        if($this->leapTicks > 0){
            return [$this->leapX * $tickDiff, $this->leapZ * $tickDiff];
        }
        // target below while standing on something: head for an edge, even one behind
        if($this->onGround && !$this->inLiquid && $this->targetHeight() < -self::LEVEL_GAP){
            if(--$this->ledgeDelay <= 0){
                $this->ledgeDelay = 10;
                $this->ledge = $this->findLedge($this->baseTarget);
            }
            if($this->ledge !== null){
                $x = $this->ledge->x - $this->x;
                $z = $this->ledge->z - $this->z;
                $length = sqrt($x * $x + $z * $z);
                if($length > 0.05){
                    $step = min($length, self::CHASE_STEP * $tickDiff);
                    return [$x / $length * $step, $z / $length * $step];
                }
                $this->ledgeDelay = 0;
            }
        }else{
            $this->ledge = null;
            $this->ledgeDelay = 0;
        }
        // the parent splits speed by |x| + |z|, which is up to 29% slower on diagonals: even it out
        $length = sqrt($dx * $dx + $dz * $dz);
        if($length > 0){
            $scale = (abs($dx) + abs($dz)) / $length;
            return [$dx * $scale, $dz * $scale];
        }
        return [$dx, $dz];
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
            // parent returns null while knocked back, so onUpdate() would skip the bite
            if($this->baseTarget instanceof Creature
                && $this->targetOption($this->baseTarget, $this->distanceSquared($this->baseTarget))){
                $this->attackEntity($this->baseTarget);
            }
            return $target;
        }

        if($target instanceof Creature){
            // a leap stops moving forward once in reach, instead of flying past the target
            if($this->leapTicks > 0 && $this->inReach($target, 0.4)){
                $this->leapX = $this->leapZ = 0;
            }

            $x = $this->x - $target->x;
            $z = $this->z - $target->z;
            $flat = $x * $x + $z * $z;
            $overlap = ($this->width + $target->width) / 2;

            if($this->y >= $target->y + $target->height * 0.6 && $this->y <= $target->y + $target->height + 0.3 && $flat < $overlap * $overlap){
                // on top of the target's head: slide off so it can fight from the ground
                $angle = $flat > 0.01 ? atan2($z, $x) : deg2rad(mt_rand(0, 359));
                $this->move(cos($angle) * self::CHASE_STEP * $tickDiff, 0, sin($angle) * self::CHASE_STEP * $tickDiff);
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
        // melee has its own cooldown: leapCooldown, jumping and onGround are deliberately not checked
        if($this->attackDelay >= self::ATTACK_COOLDOWN && !($this->isFriendly() && $player instanceof Player) && $this->canBite($player)){
            $this->attackDelay = 0;

            $ev = new EntityDamageByEntityEvent($this, $player, EntityDamageEvent::CAUSE_ENTITY_ATTACK, $this->getDamage());
            $this->playAttackAnimation();
            $player->attack($ev->getFinalDamage(), $ev);
            // no side effects from a bite that was blocked (invulnerability, protection plugins)
            if(!$ev->isCancelled()){
                $this->onBite($player);
            }
        }
    }

    /**
     * Short melee range: at most 0.2 blocks between the bodies, and no biting up a full block.
     * The spider's feet must be less than 0.9 (its vanilla height; 0.5 for cave spiders) below the target's.
     */
    private function canBite(Entity $target) : bool{
        return $this->inReach($target, 0.2) && $target->y - $this->y < min($this->height, 0.9);
    }

    /** extra effect of a bite that landed */
    protected function onBite(Entity $target){
    }

    public function getDrops(){
        return $this->lastDamageCause instanceof EntityDamageByEntityEvent ? [Item::get(Item::STRING, 0, mt_rand(0, 3))] : [];
    }

}
