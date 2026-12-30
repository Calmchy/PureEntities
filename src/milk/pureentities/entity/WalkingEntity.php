<?php

namespace milk\pureentities\entity;

use milk\pureentities\entity\animal\Animal;
use milk\pureentities\entity\monster\walking\PigZombie;
use pocketmine\block\Liquid;
use pocketmine\block\Slab;
use pocketmine\block\Stair;
use pocketmine\math\Math;
use pocketmine\math\Vector2;
use pocketmine\math\Vector3;
use pocketmine\entity\Creature;

abstract class WalkingEntity extends BaseEntity{

    protected $jumping = false;

    /** @var Vector3|null */
    private $shore = null;

    /** squared distance at which the mob stops walking towards its target */
    protected function getStopDistance(){
        return 0.7;
    }

    protected function checkTarget(){
        if($this->isKnockback()){
            return;
        }

        $target = $this->baseTarget;
        if(!$target instanceof Creature or !$this->targetOption($target, $this->distanceSquared($target))){
            $near = PHP_INT_MAX;
            foreach ($this->getLevel()->getEntities() as $creature){
                if($creature === $this || !($creature instanceof Creature) || ($creature instanceof Animal && !$this->huntsVillager($creature))){
                    continue;
                }

                if($creature instanceof BaseEntity && $creature->isFriendly() == $this->isFriendly() && !$this->huntsVillager($creature)){
                    continue;
                }

                $distance = $this->distanceSquared($creature);
                if(
                    $distance <= 100
                    && $this instanceof PigZombie && $this->isAngry()
                    && $creature instanceof PigZombie && !$creature->isAngry()
                ){
                    $creature->setAngry(1000);
                }

                if($distance > $near or !$this->targetOption($creature, $distance)){
                    continue;
                }
                $near = $distance;

                $this->moveTime = 0;
                $this->baseTarget = $creature;
            }
        }

        if($this->baseTarget instanceof Creature && $this->baseTarget->isAlive()){
            return;
        }

        // swimming with nothing to chase: head for the closest bank
        if($this->isWaterAt($this->y + 0.05) && ($this->moveTime <= 0 || $this->baseTarget === null || $this->baseTarget !== $this->shore)){
            $this->shore = $this->findShore();
            if($this->shore !== null){
                $this->baseTarget = $this->shore;
                $this->moveTime = 200;
                return;
            }
        }

        if($this->moveTime <= 0 or !($this->baseTarget instanceof Vector3)){
            $x = mt_rand(20, 100);
            $z = mt_rand(20, 100);
            $this->moveTime = mt_rand(300, 1200);
            $this->baseTarget = $this->add(mt_rand(0, 1) ? $x : -$x, 0, mt_rand(0, 1) ? $z : -$z);
        }
    }

    protected function canSwim() : bool{
        return true;
    }

    private function isWaterAt($y) : bool{
        return $this->level->getBlock(new Vector3(Math::floorFloat($this->x), Math::floorFloat($y), Math::floorFloat($this->z))) instanceof Liquid;
    }

    /** true if a mob can climb onto the block at this position */
    private function isLedge($x, $y, $z) : bool{
        return $this->level->getBlock(new Vector3($x, $y, $z))->isSolid()
            && !$this->level->getBlock(new Vector3($x, $y + 1, $z))->isSolid()
            && !$this->level->getBlock(new Vector3($x, $y + 2, $z))->isSolid();
    }

    private function findShore(){
        $x = Math::floorFloat($this->x);
        $y = Math::floorFloat($this->y + 0.05);
        $z = Math::floorFloat($this->z);
        $best = null;
        $near = PHP_INT_MAX;
        for($i = -8; $i <= 8; $i++){
            for($k = -8; $k <= 8; $k++){
                $distance = $i * $i + $k * $k;
                if($distance >= $near){
                    continue;
                }
                for($h = 0; $h <= 1; $h++){
                    if($this->isLedge($x + $i, $y + $h, $z + $k) && !($this->level->getBlock(new Vector3($x + $i, $y + $h + 1, $z + $k)) instanceof Liquid)){
                        $near = $distance;
                        $best = new Vector3($x + $i + 0.5, $y + $h + 1, $z + $k + 0.5);
                        break;
                    }
                }
            }
        }
        return $best;
    }

    /** float with the head above water and hop onto a bank in the way */
    private function swim($dx, $dz) : bool{
        $length = sqrt($dx * $dx + $dz * $dz);
        if($length > 0){
            $ahead = $this->width / 2 + 0.3;
            $x = Math::floorFloat($this->x + $dx / $length * $ahead);
            $z = Math::floorFloat($this->z + $dz / $length * $ahead);
            $y = Math::floorFloat($this->y + 0.05);
            if($this->isLedge($x, $y, $z) || $this->isLedge($x, $y + 1, $z)){
                $this->jumping = true;
                $this->motionY = 0.45;
                return true;
            }
        }
        $probe = max(0.1, min(0.4, $this->eyeHeight - 0.2));
        $this->motionY = $this->isWaterAt($this->y + $probe) ? 0.1 : -0.02;
        return true;
    }

    /**
     * @param int $dx
     * @param int $dz
     *
     * @return bool
     */
    protected function checkJump($dx, $dz){
        if($this->canSwim() && $this->isWaterAt($this->y + 0.05) && !($this->jumping && $this->motionY > 0)){
            $this->jumping = false;
            return $this->swim($dx, $dz);
        }

        if($this->jumping){
            if($this->onGround && $this->motionY <= 0){
                $this->jumping = false;
            }else{
                $this->motionY -= 0.08;
                return true;
            }
        }
        if(!$this->onGround){
            return false;
        }

        if($this->stayTime > 0){
            return false;
        }

        $length = sqrt($dx * $dx + $dz * $dz);
        if($length > 0){
            $ahead = $this->width / 2 + 0.3;
            $x = Math::floorFloat($this->x + $dx / $length * $ahead);
            $y = Math::floorFloat($this->y + 0.05);
            $z = Math::floorFloat($this->z + $dz / $length * $ahead);
            // a solid block at foot level with two free blocks above it
            if($this->level->getBlock(new Vector3($x, $y, $z))->isSolid()
                && !$this->level->getBlock(new Vector3($x, $y + 1, $z))->isSolid()
                && !$this->level->getBlock(new Vector3($x, $y + 2, $z))->isSolid()){
                $this->jumping = true;
                $this->motionY = 0.45;
                return true;
            }
        }

        $block = $this->level->getBlock($this->add($dx, 0, $dz));
        if($block instanceof Slab || $block instanceof Stair){
            $this->motionY = 0.5;
            return true;
        }
        return false;
    }

    /**
     * @param int $tickDiff
     *
     * @return null|Vector3
     */
    public function updateMove($tickDiff){
        if(!$this->isMovement()){
            return null;
        }

        if($this->isKnockback()){
            $this->move($this->motionX * $tickDiff, $this->motionY, $this->motionZ * $tickDiff);
            $this->motionY -= 0.2 * $tickDiff;
            $this->updateMovement();
            return null;
        }
        
        $before = $this->baseTarget;
        $this->checkTarget();
        if($this->baseTarget instanceof Creature or $before !== $this->baseTarget){
            $x = $this->baseTarget->x - $this->x;
            $y = $this->baseTarget->y - $this->y;
            $z = $this->baseTarget->z - $this->z;

            $diff = abs($x) + abs($z) ?: 1;
            if($x ** 2 + $z ** 2 < ($this->baseTarget instanceof Creature ? $this->getStopDistance() : 0.7)){
                $this->motionX = 0;
                $this->motionZ = 0;
            }else{
                $this->motionX = $this->getSpeed() * 0.15 * ($x / $diff);
                $this->motionZ = $this->getSpeed() * 0.15 * ($z / $diff);
            }
            $this->yaw = -atan2($x / $diff, $z / $diff) * 180 / M_PI;
            $this->pitch = $y == 0 ? 0 : rad2deg(-atan2($y, sqrt($x ** 2 + $z ** 2)));
        }

        $dx = $this->motionX * $tickDiff;
        $dz = $this->motionZ * $tickDiff;
        $isJump = $this->checkJump($dx, $dz);
        if($this->stayTime > 0){
            $this->stayTime -= $tickDiff;
            $this->move(0, $this->motionY * $tickDiff, 0);
        }else{
            $be = new Vector2($this->x + $dx, $this->z + $dz);
            $this->move($dx, $this->motionY * $tickDiff, $dz);
            $af = new Vector2($this->x, $this->z);

            if(($be->x != $af->x || $be->y != $af->y) && !$isJump){
                $this->moveTime -= 90 * $tickDiff;
            }
        }

        if(!$isJump){
            if($this->onGround){
                $this->motionY = 0;
            }elseif($this->motionY > -$this->gravity * 4){
                $this->motionY = -$this->gravity * 4;
            }else{
                $this->motionY -= $this->gravity;
            }
        }
        $this->updateMovement();
        return $this->baseTarget;
    }

}