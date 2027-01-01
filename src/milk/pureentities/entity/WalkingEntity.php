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
use pocketmine\entity\Entity;

/**
 * Ground movement: picks a target, walks to it and jumps 1-block steps.
 * checkJump() returns true while airborne from a jump, so updateMove() does not cancel it.
 */
abstract class WalkingEntity extends BaseEntity{

    /** horizontal movement is multiplied by this in water (lower = more drag) */
    const WATER_DRAG = 0.5;
    /** share of the vertical speed kept each tick in water */
    const WATER_FRICTION = 0.8;
    /** upward push per tick while a floating mob is deep enough (higher = stronger bobbing) */
    const WATER_BUOYANCY = 0.04;
    /** downward pull per tick near the surface, and always for sinking mobs */
    const WATER_GRAVITY = 0.02;
    /** fastest a mob rises or sinks in water, in blocks per tick */
    const WATER_MAX_SPEED = 0.1;

    protected $jumping = false;

    /** true if the feet were in liquid after the last move() */
    protected $inLiquid = false;

    /** true when jumping to clear a low ceiling (1-block high gap) - pauses horizontal movement */
    protected $ceilingJump = false;
    /** ticks remaining for ceiling jump (taller entities need more time to clear 1-block steps) */
    protected $ceilingJumpTicks = 0;
    /** true if checkJump detected a ceiling blocking the path (but no step to jump onto) */
    protected $ceilingBlocked = false;

    /** @var Vector3|null */
    private $shore = null;

    /** squared distance at which the mob stops walking towards its target */
    protected function getStopDistance(){
        return 0.7;
    }

    /** squared distance to the current target at which to stop */
    protected function getStopRange(){
        // a bank is walked right onto; stopping short of it would leave the mob in the water
        if($this->baseTarget === $this->shore){
            return 0.01;
        }
        return $this->baseTarget instanceof Creature ? $this->getStopDistance() : 0.7;
    }

    protected function checkTarget(){
        if($this->isKnockback()){
            return;
        }

        $target = $this->baseTarget;
        if(!$target instanceof Creature or !$this->targetOption($target, $this->distanceSquared($target))){
            $near = PHP_INT_MAX;
            foreach ($this->getLevel()->getEntities() as $creature){
                if($creature === $this || !($creature instanceof Creature) || ($creature instanceof Animal && !$this->isPrey($creature))){
                    continue;
                }

                if($creature instanceof BaseEntity && $creature->isFriendly() == $this->isFriendly() && !$this->isPrey($creature)){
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

        // a mob that hates water gets out first, even in the middle of a fight
        $escaping = $this->avoidsWater() && $this->isWaterAt($this->y + 0.05);

        if(!$escaping && $this->baseTarget instanceof Creature && $this->baseTarget->isAlive()){
            return;
        }

        // a mob that hates water heads for the closest bank; others just keep wandering
        if($escaping && ($this->moveTime <= 0 || $this->baseTarget === null || $this->baseTarget !== $this->shore)){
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

    public function getSpeedBoost() : float{
        return 1.0;
    }

    /** fastest a mob can fall, in blocks per tick */
    protected function getMaxFallSpeed() : float{
        return 0.6;
    }

    /** vertical speed for the next airborne tick (outside water) */
    protected function fallMotionY($motionY) : float{
        return max($motionY - 0.08, -$this->getMaxFallSpeed());
    }

    /** lets a mob change this tick's horizontal step (rabbits pause between hops) */
    protected function limitStep($dx, $dz, $tickDiff) : array{
        return [$dx, $dz];
    }

    /** false for heavy mobs, which sink and walk along the bottom */
    protected function floats() : bool{
        return true;
    }

    /** true for mobs that never walk into water by themselves */
    protected function avoidsWater() : bool{
        return true;
    }

    /** true if walking this way would put any part of the mob into (or over) water */
    protected function isWaterAhead($dx, $dz) : bool{
        $length = sqrt($dx * $dx + $dz * $dz);
        if($length <= 0){
            return false;
        }
        $nx = $dx / $length;
        $nz = $dz / $length;
        $half = $this->width / 2;
        $ahead = $half + max(0.3, $length);
        foreach([-$half, 0, $half] as $side){
            $x = Math::floorFloat($this->x + $nx * $ahead - $nz * $side);
            $z = Math::floorFloat($this->z + $nz * $ahead + $nx * $side);
            $y = Math::floorFloat($this->y + 0.05);
            // look down a few blocks so it does not drop off a bank either
            for($depth = 0; $depth <= 3; $depth++){
                $block = $this->level->getBlock(new Vector3($x, $y - $depth, $z));
                if($block instanceof Liquid){
                    return true;
                }
                if($block->isSolid()){
                    break;
                }
            }
        }
        return false;
    }

    protected function isWaterAt($y) : bool{
        // ids 8-11 are the liquids; reading the id avoids creating a Block object
        $id = $this->level->getBlockIdAt(Math::floorFloat($this->x), Math::floorFloat($y), Math::floorFloat($this->z));
        return $id >= 8 && $id <= 11;
    }

    protected function onPositionChanged(){
        $this->inLiquid = $this->isWaterAt($this->y + 0.05);
        if($this->inLiquid){
            $this->fallDistance = 0;
        }
    }

    /** vertical speed for the next tick in water */
    protected function waterMotionY() : float{
        $motion = $this->motionY * self::WATER_FRICTION;
        $probe = max(0.1, min(0.4, $this->eyeHeight - 0.2));
        if($this->floats() && $this->isWaterAt($this->y + $probe)){
            $motion += self::WATER_BUOYANCY;
        }else{
            $motion -= self::WATER_GRAVITY;
        }
        return max(-self::WATER_MAX_SPEED, min(self::WATER_MAX_SPEED, $motion));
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

    /** bob at the surface, hopping onto a bank that is in the way */
    private function bob($dx, $dz) : bool{
        $length = sqrt($dx * $dx + $dz * $dz);
        if($length > 0 && $this->stayTime <= 0){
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
        $this->motionY = $this->waterMotionY();
        return true;
    }

    /** a spot away from the threat, turning aside if a wall, water or a drop is in the way */
    protected function escapePoint(Entity $threat) : Vector3{
        $away = atan2($this->z - $threat->z, $this->x - $threat->x);
        foreach([0, 45, -45, 90, -90, 135, -135] as $turn){
            $angle = $away + deg2rad($turn);
            if($this->isOpen(cos($angle), sin($angle))){
                return new Vector3($this->x + cos($angle) * 8, $this->y, $this->z + sin($angle) * 8);
            }
        }
        return new Vector3($this->x + cos($away) * 8, $this->y, $this->z + sin($away) * 8);
    }

    protected function isOpen($nx, $nz) : bool{
        $y = Math::floorFloat($this->y + 0.05);
        for($step = 1; $step <= 3; $step++){
            $x = Math::floorFloat($this->x + $nx * $step);
            $z = Math::floorFloat($this->z + $nz * $step);
            // head height blocked = wall (a single step up can be jumped)
            if($this->level->getBlock(new Vector3($x, $y + 1, $z))->isSolid()){
                return false;
            }
            $ground = false;
            for($depth = 0; $depth <= 3; $depth++){
                $block = $this->level->getBlock(new Vector3($x, $y - $depth, $z));
                if($block instanceof Liquid){
                    return false;
                }
                if($block->isSolid()){
                    $ground = true;
                    break;
                }
            }
            if(!$ground){
                return false;
            }
        }
        return true;
    }

    /**
     * @param int $dx
     * @param int $dz
     *
     * @return bool
     */
    protected function checkJump($dx, $dz){
        if($this->floats() && $this->inLiquid && !($this->jumping && $this->motionY > 0)){
            $this->jumping = false;
            return $this->bob($dx, $dz);
        }

        if($this->jumping){
            if($this->onGround && $this->motionY <= 0){
                $this->jumping = false;
            }else{
                $this->motionY = $this->fallMotionY($this->motionY);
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
            $nx = $dx / $length;
            $nz = $dz / $length;
            $y = Math::floorFloat($this->y + 0.05);
            $headY = Math::floorFloat($this->y + $this->height - 0.1);
            // Use entity's actual head level for ceiling detection
            // This ensures small mobs (chicken, silverfish, rabbit) also detect 1-block gaps properly
            $ceilingY = $headY;

            // Reset ceiling jump flag
            $this->ceilingJump = false;

            // Check if we're ALREADY inside a low space (ceiling at head level)
            // This happens when entity falls into a 1-block gap or spawns in one
            if($this->level->getBlock(new Vector3(Math::floorFloat($this->x), $ceilingY, Math::floorFloat($this->z)))->isSolid()){
                // We're stuck in a low ceiling - try to jump out vertically
                // Need space at headY+1 and headY+2 to stand up
                if(!$this->level->getBlock(new Vector3(Math::floorFloat($this->x), $ceilingY + 1, Math::floorFloat($this->z)))->isSolid()
                    && !$this->level->getBlock(new Vector3(Math::floorFloat($this->x), $ceilingY + 2, Math::floorFloat($this->z)))->isSolid()){
                    $this->jumping = true;
                    $this->ceilingJump = true;
                    $this->motionY = 0.6; // Higher jump to escape
                    $this->ceilingJumpTicks = max(3, (int)($this->height * 2));
                    $this->motionX = 0;
                    $this->motionZ = 0;
                    return true;
                }
            }

            // Check MULTIPLE points along the movement path for diagonal movement
            // This prevents entities from squeezing through 1-block gaps at corners
            $half = $this->width / 2;
            // Check at multiple distances along the path (current, 1/3, 2/3, full ahead)
            $checkDistances = [0, $ahead / 3, 2 * $ahead / 3, $ahead];
            $checkPoints = [];
            foreach($checkDistances as $dist){
                $baseX = $this->x + $nx * $dist;
                $baseZ = $this->z + $nz * $dist;
                $checkPoints[] = [$baseX, $baseZ];                                    // center
                $checkPoints[] = [$baseX - $nz * $half, $baseZ + $nx * $half];       // left
                $checkPoints[] = [$baseX + $nz * $half, $baseZ - $nx * $half];       // right
            }
            // Also check the 4 corners of the destination bounding box
            $destX = $this->x + $dx;
            $destZ = $this->z + $dz;
            $checkPoints[] = [$destX - $half, $destZ - $half]; // bottom-left
            $checkPoints[] = [$destX + $half, $destZ - $half]; // bottom-right
            $checkPoints[] = [$destX - $half, $destZ + $half]; // top-left
            $checkPoints[] = [$destX + $half, $destZ + $half]; // top-right

            // Vertical range to check for ceiling collision (from feet to head)
            $footY = $y;
            $headY = Math::floorFloat($this->y + $this->height - 0.1);

            foreach($checkPoints as $point){
                $x = Math::floorFloat($point[0]);
                $z = Math::floorFloat($point[1]);

                // Check for ceiling collision at ANY Y level from feet to head
                // This catches 1-block gaps that hit the entity's body (not just head)
                $ceilingHit = false;
                $ceilingBlockY = -1;
                for($checkY = $footY; $checkY <= $headY; $checkY++){
                    if($this->level->getBlock(new Vector3($x, $checkY, $z))->isSolid()){
                        $ceilingHit = true;
                        $ceilingBlockY = $checkY;
                        break;
                    }
                }

                if($ceilingHit){
                    // There's a solid block in our vertical path - we can't fit through
                    // Check if there's a block at foot level we can jump onto (1-block step up)
                    $blockAtFeet = $this->level->getBlock(new Vector3($x, $footY, $z));
                    $blockAbove1 = $this->level->getBlock(new Vector3($x, $footY + 1, $z));
                    $blockAbove2 = $this->level->getBlock(new Vector3($x, $footY + 2, $z));

                    if($blockAtFeet->isSolid() && !$blockAbove1->isSolid() && !$blockAbove2->isSolid()){
                        // There's a 1-block step up ahead with 2 blocks clearance - JUMP UP
                        $this->jumping = true;
                        $this->ceilingJump = true;
                        $this->ceilingBlocked = false;
                        // Taller entities need more jump height to clear the step
                        $this->motionY = $this->height > 2.0 ? 0.65 : 0.55;
                        // Taller entities need more ticks to clear the step (height * 2, min 3)
                        $this->ceilingJumpTicks = max(3, (int)($this->height * 2));
                        // Stop horizontal movement while jumping to avoid hitting ceiling
                        return true;
                    }
                    // Ceiling ahead but no step to jump onto - can't pass, stop horizontal movement
                    $this->ceilingBlocked = true;
                    return false;
                }

                // Normal jump: solid block at foot level with 2 blocks clearance above
                if($this->level->getBlock(new Vector3($x, $y, $z))->isSolid()
                    && !$this->level->getBlock(new Vector3($x, $y + 1, $z))->isSolid()
                    && !$this->level->getBlock(new Vector3($x, $y + 2, $z))->isSolid()){
                    $this->jumping = true;
                    $this->motionY = 0.5;
                    return true;
                }
            }
        }

        // No ceiling detected ahead - clear the blocked flag
        $this->ceilingBlocked = false;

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
            $drag = $this->inLiquid ? self::WATER_DRAG : 1;
            $this->move($this->motionX * $drag * $tickDiff, $this->motionY * $drag, $this->motionZ * $drag * $tickDiff);
            $this->motionY = max($this->motionY - 0.2 * $tickDiff, -($this->inLiquid ? self::WATER_MAX_SPEED : $this->getMaxFallSpeed()));
            $this->updateMovement();
            return null;
        }

        $before = $this->baseTarget;
        $this->checkTarget();
        if($this->baseTarget instanceof Creature or $before !== $this->baseTarget or ($this->inLiquid && $this->baseTarget instanceof Vector3)){
            $x = $this->baseTarget->x - $this->x;
            $y = $this->baseTarget->y - $this->y;
            $z = $this->baseTarget->z - $this->z;

            $diff = abs($x) + abs($z) ?: 1;
            if($x ** 2 + $z ** 2 < $this->getStopRange()){
                $this->motionX = 0;
                $this->motionZ = 0;
            }else{
                $this->motionX = $this->getSpeed() * $this->getSpeedBoost() * 0.15 * ($x / $diff);
                $this->motionZ = $this->getSpeed() * $this->getSpeedBoost() * 0.15 * ($z / $diff);
            }
            $this->yaw = -atan2($x / $diff, $z / $diff) * 180 / M_PI;
            $this->pitch = $y == 0 ? 0 : rad2deg(-atan2($y, sqrt($x ** 2 + $z ** 2)));
        }

        $dx = $this->motionX * $tickDiff;
        $dz = $this->motionZ * $tickDiff;
        if($this->avoidsWater() && !$this->inLiquid && $this->isWaterAhead($dx, $dz)){
            // stop at the edge; a wandering mob picks another way on the next tick
            $dx = $dz = $this->motionX = $this->motionZ = 0;
            if(!($this->baseTarget instanceof Creature)){
                $this->moveTime = 0;
            }
        }
        if($this->inLiquid){
            $dx *= self::WATER_DRAG;
            $dz *= self::WATER_DRAG;
        }
        list($dx, $dz) = $this->limitStep($dx, $dz, $tickDiff);
        $isJump = $this->checkJump($dx, $dz);

        // If checkJump detected a ceiling blocking the path (but no step to jump onto),
        // stop horizontal movement to prevent glitching/sinking into blocks
        if($this->ceilingBlocked && !$this->jumping && !$this->inLiquid){
            $dx = $dz = 0;
            $this->motionX = $this->motionZ = 0;
        }

        // Handle ceiling jump: pause horizontal movement while jumping up to clear low ceiling
        if($this->ceilingJump){
            $dx = $dz = 0;
            $this->ceilingJumpTicks--;
            if($this->ceilingJumpTicks <= 0){
                $this->ceilingJump = false;
            }
        }
        if($this->stayTime > 0){
            $this->stayTime -= $tickDiff;
            $this->move(0, $this->motionY * $tickDiff, 0);
        }else{
            $be = new Vector2($this->x + $dx, $this->z + $dz);
            $this->move($dx, $this->motionY * $tickDiff, $dz);
            $af = new Vector2($this->x, $this->z);

            if(($be->x != $af->x || $be->y != $af->y) && (!$isJump || ($this->inLiquid && !$this->jumping))){
                $this->moveTime -= 90 * $tickDiff;
            }
        }

        if(!$isJump){
            if($this->inLiquid){
                $this->motionY = $this->waterMotionY();
            }else{
                // on ground keep a small downward push, otherwise fall faster each tick
                $this->motionY = $this->onGround ? -0.08 : $this->fallMotionY($this->motionY);
            }
        }
        $this->updateMovement();
        return $this->baseTarget;
    }

}
