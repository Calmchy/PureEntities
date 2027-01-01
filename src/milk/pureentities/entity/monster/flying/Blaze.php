<?php

namespace milk\pureentities\entity\monster\flying;

use milk\pureentities\entity\monster\FlyingMonster;
use milk\pureentities\entity\monster\walking\IronGolem;
use milk\pureentities\entity\monster\walking\SnowGolem;
use milk\pureentities\entity\projectile\Aim;
use milk\pureentities\entity\projectile\SmallFireBall;
use milk\pureentities\PureEntities;
use pocketmine\block\Block;
use pocketmine\entity\Creature;
use pocketmine\entity\Entity;
use pocketmine\entity\ProjectileSource;
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\event\entity\ProjectileLaunchEvent;
use pocketmine\item\Item;
use pocketmine\level\Location;
use pocketmine\level\sound\FizzSound;
use pocketmine\level\sound\LaunchSound;
use pocketmine\math\Math;
use pocketmine\math\Vector3;
use pocketmine\Player;

class Blaze extends FlyingMonster implements ProjectileSource{
    const NETWORK_ID = 43;

    // attack timing of the original game, in ticks
    const CHARGE_TIME = 60;
    const SHOT_GAP = 6;
    const SHOTS = 3;
    const COOLDOWN = 100;

    const FOLLOW_RANGE = 48;
    const SHOOT_RANGE = 16;
    const EYE = 1.5;

    // Blaze dimensions (vanilla 0.14.x: width=0.6, length=0.6, height=1.8)
    public $width = 0.6;
    public $length = 0.6;
    public $height = 1.8;
    public $gravity = 0.04;

    /** 0 = resting, 1 = charging, 2+ = firing */
    private $phase = 0;
    private $heightOffset = 0.5;
    private $heightTime = 0;
    private $wetTime = 0;

    public function initEntity(){
        parent::initEntity();

        $this->fireProof = true;
        $this->setDamage([0, 0, 0, 0]); // no melee: it only shoots fireballs
        $this->attackDelay = self::COOLDOWN; // ready to charge straight away
    }

    public function entityBaseTick($tickDiff = 1, $EnchantL = 0){
        $hasUpdate = parent::entityBaseTick($tickDiff, $EnchantL);

        // water hurts a blaze: 1 damage every half second while any part of it is in a pool, lake or sea
        $this->wetTime -= $tickDiff;
        if($this->wetTime <= 0 && $this->isAlive() && $this->isTouchingWater()){
            $this->wetTime = 10;
            $ev = new EntityDamageEvent($this, EntityDamageEvent::CAUSE_DROWNING, 1);
            $this->attack($ev->getFinalDamage(), $ev);
            $this->level->addSound(new FizzSound($this));
            $hasUpdate = true;
        }
        return $hasUpdate;
    }

    private function isTouchingWater() : bool{
        $half = $this->width / 2;
        foreach([0.05, $this->height / 2, $this->height - 0.1] as $up){
            foreach([[0, 0], [-$half, -$half], [-$half, $half], [$half, -$half], [$half, $half]] as $side){
                $id = $this->level->getBlockIdAt(
                    Math::floorFloat($this->x + $side[0]),
                    Math::floorFloat($this->y + $up),
                    Math::floorFloat($this->z + $side[1])
                );
                if($id === Block::WATER || $id === Block::STILL_WATER){
                    return true;
                }
            }
        }
        return false;
    }

    public function getName(){
        return "Blaze";
    }

    public function targetOption(Creature $creature, float $distance) : bool{
        if(!$creature->isAlive() || $creature->closed || $distance > self::FOLLOW_RANGE ** 2){
            return false;
        }
        if($creature instanceof Player){
            return $creature->isSurvival() && $creature->spawned;
        }
        return $creature instanceof IronGolem || $creature instanceof SnowGolem;
    }

    protected function checkTarget(){
        $target = $this->baseTarget;
        if($target instanceof Creature && $this->targetOption($target, $this->distanceSquared($target))){
            return;
        }

        $best = null;
        $near = PHP_INT_MAX;
        foreach($this->getLevel()->getEntities() as $creature){
            if($creature === $this || !($creature instanceof Creature)){
                continue;
            }
            $distance = $this->distanceSquared($creature);
            if($distance < $near && $this->targetOption($creature, $distance) && $this->canSee($creature)){
                $near = $distance;
                $best = $creature;
            }
        }

        if($best !== null){
            $this->baseTarget = $best;
            return;
        }

        if($target instanceof Creature){
            $this->baseTarget = null;
            $this->stopCharging();
        }

        // wander around
        if($this->moveTime <= 0 || !($this->baseTarget instanceof Vector3)){
            $this->moveTime = mt_rand(100, 300);
            $this->baseTarget = $this->add(mt_rand(-8, 8), 0, mt_rand(-8, 8));
        }
    }

    private function stopCharging(){
        $this->phase = 0;
        $this->attackDelay = 0;
        $this->setDataFlag(self::DATA_FLAGS, self::DATA_FLAG_ONFIRE, false);
    }

    public function updateMove($tickDiff){
        if(!$this->isMovement()){
            return null;
        }

        if($this->isKnockback()){
            $this->motionY = min($this->motionY, 0.3) - 0.04 * $tickDiff;
            $this->move($this->motionX * $tickDiff, $this->motionY * $tickDiff, $this->motionZ * $tickDiff);
            $this->updateMovement();
            return null;
        }

        $this->checkTarget();
        $target = $this->baseTarget;

        $x = $target->x - $this->x;
        $y = $target->y - $this->y;
        $z = $target->z - $this->z;
        $flat = sqrt($x * $x + $z * $z);

        $fighting = $target instanceof Creature;
        // only move closer when out of range or out of sight, never while charging or firing
        $move = $flat > 0.5;
        if($fighting){
            $move = $this->phase === 0 && ($flat > self::SHOOT_RANGE || (!$this->canSee($target) && $flat > 0.9));
        }
        if($move){
            $speed = $fighting ? 0.12 : 0.06;
            $this->motionX = $speed * $x / $flat;
            $this->motionZ = $speed * $z / $flat;
        }else{
            $this->motionX = 0;
            $this->motionZ = 0;
            if(!$fighting){
                $this->moveTime = 0;
            }
        }

        // hover a little above the target and otherwise sink slowly
        $this->heightTime -= $tickDiff;
        if($this->heightTime <= 0){
            $this->heightTime = 100;
            $this->heightOffset = max(0, min(3, 0.5 + Aim::gaussian()));
        }
        if($fighting && $this->y + self::EYE < $target->y + $target->height * 0.9 + $this->heightOffset){
            $this->motionY += (0.3 - $this->motionY) * 0.3;
        }else{
            $this->motionY = ($this->motionY - 0.08) * ($fighting ? 0.6 : 0.4);
        }

        if($flat > 0.01){
            $this->yaw = rad2deg(atan2(-$x, $z));
        }
        $this->pitch = $fighting ? rad2deg(-atan2($y + $target->height * 0.5 - self::EYE, $flat)) : 0;

        $dx = $this->motionX * $tickDiff;
        $dz = $this->motionZ * $tickDiff;
        $wantX = $this->x + $dx;
        $wantZ = $this->z + $dz;
        $this->move($dx, $this->motionY * $tickDiff, $dz);

        // a wall in the way: fly up and over it
        if(($dx != 0 || $dz != 0) && (abs($wantX - $this->x) > 0.001 || abs($wantZ - $this->z) > 0.001)){
            $this->motionY = 0.25;
            if(!$fighting){
                $this->moveTime -= 30 * $tickDiff;
            }
        }
        if($this->onGround && $this->motionY < 0){
            $this->motionY = 0;
        }

        $this->updateMovement();
        return $this->baseTarget;
    }

    public function attackEntity(Entity $player){
        if(!($player instanceof Creature) || !$player->isAlive()){
            return;
        }

        // ranged: light up, fire a volley of three, cool down
        if($this->phase === 0){
            if($this->attackDelay >= self::COOLDOWN && $this->canSee($player)){
                $this->phase = 1;
                $this->attackDelay = 0;
                $this->setDataFlag(self::DATA_FLAGS, self::DATA_FLAG_ONFIRE, true);
            }
        }elseif($this->attackDelay >= ($this->phase === 1 ? self::CHARGE_TIME : self::SHOT_GAP)){
            $this->attackDelay = 0;
            if($this->canSee($player)){
                $this->shoot($player);
            }
            if(++$this->phase > self::SHOTS){
                $this->stopCharging();
            }
        }
    }

    private function shoot(Entity $target){
        $from = new Vector3($this->x, $this->y + self::EYE, $this->z);
        // the original scatters shots more the farther away the target is
        $scatter = sqrt($this->distance($target)) * 0.25;
        $dx = $target->x - $from->x + Aim::gaussian() * $scatter;
        $dy = $target->y + $target->height * 0.5 - $from->y;
        $dz = $target->z - $from->z + Aim::gaussian() * $scatter;
        $length = sqrt($dx * $dx + $dy * $dy + $dz * $dz) ?: 1;
        $motion = new Vector3($dx / $length * 0.9, $dy / $length * 0.9, $dz / $length * 0.9);

        // start in front of the blaze, but never beyond a target standing right against it
        $ahead = min(0.7, $this->distance($target) * 0.3);
        $pos = new Location(
            $from->x + $motion->x * $ahead,
            $from->y + $motion->y * $ahead,
            $from->z + $motion->z * $ahead,
            rad2deg(atan2(-$dx, $dz)),
            rad2deg(-atan2($dy, sqrt($dx * $dx + $dz * $dz))),
            $this->level
        );
        $fireball = PureEntities::create("SmallFireBall", $pos, $this);
        if(!($fireball instanceof SmallFireBall)){
            return;
        }
        $fireball->setMotion($motion);

        $this->server->getPluginManager()->callEvent($launch = new ProjectileLaunchEvent($fireball));
        if($launch->isCancelled()){
            $fireball->kill();
        }else{
            $fireball->spawnToAll();
            $this->level->addSound(new LaunchSound($this), $this->getViewers());
        }
    }

    public function getDrops(){
        if($this->lastDamageCause instanceof EntityDamageByEntityEvent){
            return [Item::get(Item::GLOWSTONE_DUST, 0, mt_rand(0, 2))];
        }
        return [];
    }

}
