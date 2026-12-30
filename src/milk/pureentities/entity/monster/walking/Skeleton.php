<?php

namespace milk\pureentities\entity\monster\walking;

use milk\pureentities\entity\monster\WalkingMonster;
use milk\pureentities\entity\projectile\Aim;
use pocketmine\block\Block;
use pocketmine\entity\Creature;
use pocketmine\entity\Entity;
use pocketmine\math\Math;
use pocketmine\math\Vector3;
use pocketmine\entity\Projectile;
use pocketmine\entity\ProjectileSource;
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\event\entity\EntityShootBowEvent;
use pocketmine\event\entity\ProjectileLaunchEvent;
use pocketmine\event\Timings;
use pocketmine\item\Bow;
use pocketmine\item\Item;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\DoubleTag;
use pocketmine\nbt\tag\ListTag;
use pocketmine\nbt\tag\FloatTag;
use pocketmine\network\protocol\MobEquipmentPacket;
use pocketmine\Player;

class Skeleton extends WalkingMonster implements ProjectileSource{
    const NETWORK_ID = 34;

    public $width = 0.65;
    public $height = 1.8;
    public $eyeHeight = 1.62;

    const WOLF_NEAR = 8;
    const WOLF_SAFE = 12;
    const WATER_RANGE = 16;

    /** wolf being run away from */
    private $wolf = null;
    /** water block to shelter in during the day */
    private $water = null;
    /** where it is walking when fleeing or sheltering */
    private $retreat = null;
    private $escape = null;
    private $escapeTime = 0;
    private $searchTime = 0;
    private $travelTime = 0;
    /** water it could not walk to */
    private $unreachable = [];

    public function getName(){
        return "Skeleton";
    }

    // squared: stand 6 blocks away and shoot
    protected function getStopDistance(){
        return 36;
    }

    public function getSpeed() : float{
        // a little slower than a wolf, so the wolf can still catch it
        return 1;
    }

    private function isWaterBlock($x, $y, $z) : bool{
        $id = $this->level->getBlockIdAt($x, $y, $z);
        return $id === Block::WATER || $id === Block::STILL_WATER;
    }

    private function findWolf(){
        $range = $this->wolf === null ? self::WOLF_NEAR : self::WOLF_SAFE;
        $best = null;
        $near = $range * $range;
        foreach($this->level->getEntities() as $entity){
            if($entity instanceof Wolf && $entity->isAlive() && !$entity->closed){
                $distance = $this->distanceSquared($entity);
                if($distance <= $near){
                    $near = $distance;
                    $best = $entity;
                }
            }
        }
        return $best;
    }

    /** nearest open water surface around, or null */
    private function findWater(){
        $x = Math::floorFloat($this->x);
        $y = Math::floorFloat($this->y + 0.05);
        $z = Math::floorFloat($this->z);
        $best = null;
        $near = PHP_INT_MAX;
        for($i = -self::WATER_RANGE; $i <= self::WATER_RANGE; $i++){
            for($k = -self::WATER_RANGE; $k <= self::WATER_RANGE; $k++){
                $distance = $i * $i + $k * $k;
                if($distance >= $near || isset($this->unreachable[($x + $i) . ":" . ($z + $k)])){
                    continue;
                }
                for($h = 1; $h >= -4; $h--){
                    if($this->isWaterBlock($x + $i, $y + $h, $z + $k) && $this->level->getBlockIdAt($x + $i, $y + $h + 1, $z + $k) === Block::AIR){
                        $near = $distance;
                        $best = new Vector3($x + $i + 0.5, $y + $h, $z + $k + 0.5);
                        break;
                    }
                }
            }
        }
        return $best;
    }

    protected function checkTarget(){
        if($this->isKnockback()){
            return;
        }

        // 1. wolves: run
        $this->wolf = $this->findWolf();
        if($this->wolf !== null){
            if($this->escapeTime <= 0 || $this->escape === null){
                $this->escapeTime = 10;
                $this->escape = $this->escapePoint($this->wolf);
            }
            $this->stayTime = 0;
            $this->moveTime = 100;
            $this->baseTarget = $this->retreat = clone $this->escape;
            return;
        }
        $this->escape = null;

        // 2. daylight: get into water and stay there
        if($this->isSunUp()){
            if($this->inWater()){
                $this->travelTime = 0;
                $this->water = new Vector3(Math::floorFloat($this->x) + 0.5, Math::floorFloat($this->y + 0.05), Math::floorFloat($this->z) + 0.5);
            }elseif($this->water !== null && !$this->isWaterBlock(Math::floorFloat($this->water->x), (int) $this->water->y, Math::floorFloat($this->water->z))){
                $this->water = null;
            }

            if($this->water === null && $this->searchTime <= 0){
                $this->searchTime = 40;
                $this->travelTime = 0;
                $this->water = $this->findWater();
            }

            if($this->water !== null){
                $this->stayTime = 0;
                $this->moveTime = 100;
                // a new object every tick, so the heading is always up to date
                $this->baseTarget = $this->retreat = clone $this->water;
                return;
            }
        }else{
            $this->water = null;
            $this->unreachable = [];
        }

        if($this->retreat !== null){
            // nothing to run from any more: forget the old destination
            $this->retreat = null;
            $this->baseTarget = null;
            $this->moveTime = 0;
            $this->motionX = 0;
            $this->motionZ = 0;
        }
        parent::checkTarget();
    }

    protected function getStopRange(){
        return $this->retreat !== null && $this->baseTarget === $this->retreat ? 0.04 : parent::getStopRange();
    }

    /** closest visible target that can be shot from where it is */
    private function findShootTarget(){
        $best = null;
        $near = 100;
        foreach($this->level->getEntities() as $entity){
            if($entity instanceof Creature && $entity !== $this){
                $distance = $this->distanceSquared($entity);
                if($distance <= $near && $this->targetOption($entity, $distance) && $this->canSee($entity)){
                    $near = $distance;
                    $best = $entity;
                }
            }
        }
        return $best;
    }

    public function updateMove($tickDiff){
        $this->escapeTime -= $tickDiff;
        $this->searchTime -= $tickDiff;

        $result = parent::updateMove($tickDiff);

        if($this->wolf !== null || $this->water === null || $this->retreat === null){
            return $result;
        }

        // give up on water it has not reached after 10 seconds (a wall or cliff in the way)
        if(!$this->inWater() && ($this->travelTime += $tickDiff) > 200){
            $this->unreachable[Math::floorFloat($this->water->x) . ":" . Math::floorFloat($this->water->z)] = true;
            $this->water = null;
            $this->searchTime = 0;
            return $result;
        }

        // still shoot from the water, or on the way to it
        $target = $this->findShootTarget();
        if($target === null){
            return $result;
        }
        $x = $target->x - $this->x;
        $z = $target->z - $this->z;
        $this->yaw = rad2deg(atan2(-$x, $z));
        $this->pitch = rad2deg(-atan2($target->y - $this->y, sqrt($x * $x + $z * $z)));
        $this->updateMovement();
        return $target;
    }

    public function attackEntity(Entity $player){
        if($this->attackDelay > 30 && mt_rand(1, 32) < 4 && $this->distanceSquared($player) <= 100 && $this->canSee($player)){
            $this->attackDelay = 0;

            $f = 1.2;
            // same error as the original game: smaller on harder difficulties
            $spread = 0.0075 * (14 - $this->server->getDifficulty() * 4);
            $from = new Vector3($this->x, $this->y + 1.5, $this->z);
            // aim at the middle of the body, allowing for how far the arrow falls on the way
            $to = new Vector3($player->x, $player->y + $player->height * 0.55, $player->z);
            $motion = Aim::solve($from, $to, $f, 0.05, $spread);
            $yaw = atan2(-$motion->x, $motion->z) * 180 / M_PI;
            $pitch = -atan2($motion->y, sqrt($motion->x ** 2 + $motion->z ** 2)) * 180 / M_PI;
            $nbt = new CompoundTag("", [
                "Pos" => new ListTag("Pos", [
                    new DoubleTag("", $from->x),
                    new DoubleTag("", $from->y),
                    new DoubleTag("", $from->z)
                ]),
                "Motion" => new ListTag("Motion", [
                    new DoubleTag("", $motion->x),
                    new DoubleTag("", $motion->y),
                    new DoubleTag("", $motion->z)
                ]),
                "Rotation" => new ListTag("Rotation", [
                    new FloatTag("", $yaw),
                    new FloatTag("", $pitch)
                ]),
            ]);

            /** @var Projectile $arrow */
            $arrow = Entity::createEntity("Arrow", $this->chunk, $nbt, $this);

            $ev = new EntityShootBowEvent($this, Item::get(Item::ARROW, 0, 1), $arrow, $f);
            $this->server->getPluginManager()->callEvent($ev);

            $projectile = $ev->getProjectile();
            if($ev->isCancelled()){
                $projectile->kill();
            }elseif($projectile instanceof Projectile){
                $this->server->getPluginManager()->callEvent($launch = new ProjectileLaunchEvent($projectile));
                if($launch->isCancelled()){
                    $projectile->kill();
                }else{
                    $projectile->spawnToAll();
                    $this->playShootSound();
                }
            }
        }
    }

    public function spawnTo(Player $player){
        parent::spawnTo($player);

        $pk = new MobEquipmentPacket();
        $pk->eid = $this->getId();
        $pk->item = new Bow();
        $pk->slot = 10;
        $pk->selectedSlot = 10;
        $player->dataPacket($pk);
    }

    public function entityBaseTick($tickDiff = 1, $EnchantL = 0){
        Timings::$timerEntityBaseTick->startTiming();

        $hasUpdate = parent::entityBaseTick($tickDiff, $EnchantL);

        $this->burnInSunlight($tickDiff);

        Timings::$timerEntityBaseTick->startTiming();
        return $hasUpdate;
    }

    public function getDrops(){
        if($this->lastDamageCause instanceof EntityDamageByEntityEvent){
            return [
                Item::get(Item::BONE, 0, mt_rand(0, 2)),
                Item::get(Item::ARROW, 0, mt_rand(0, 3)),
            ];
        }
        return [];
    }

}
