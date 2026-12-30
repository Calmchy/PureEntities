<?php

namespace milk\pureentities\entity\monster;

use milk\pureentities\entity\monster\walking\Enderman;
use milk\pureentities\entity\WalkingEntity;
use pocketmine\block\Block;
use pocketmine\block\Water;
use pocketmine\entity\Effect;
use pocketmine\entity\Entity;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\event\Timings;
use pocketmine\level\Level;
use pocketmine\math\Math;
use pocketmine\math\Vector3;
use pocketmine\Player;
use pocketmine\Server;

abstract class WalkingMonster extends WalkingEntity implements Monster{

    protected $attackDelay = 0;

    private $minDamage = [0, 0, 0, 0];
    private $maxDamage = [0, 0, 0, 0];

    public abstract function attackEntity(Entity $player);

    public function getDamage(int $difficulty = null) : float{
        return mt_rand($this->getMinDamage($difficulty), $this->getMaxDamage($difficulty));
    }

    public function getMinDamage(int $difficulty = null) : float{
        if($difficulty === null or !is_numeric($difficulty) || $difficulty > 3 || $difficulty < 0){
            $difficulty = Server::getInstance()->getDifficulty();
        }
        return $this->minDamage[$difficulty];
    }

    public function getMaxDamage(int $difficulty = null) : float{
        if($difficulty === null or !is_numeric($difficulty) || $difficulty > 3 || $difficulty < 0){
            $difficulty = Server::getInstance()->getDifficulty();
        }
        return $this->maxDamage[$difficulty];
    }

    /**
     * @param float|float[] $damage
     * @param int $difficulty
     */
    public function setDamage($damage, int $difficulty = null){
        if(is_array($damage)){
            for($i = 0; $i < 4; $i++){
                $this->minDamage[$i] = $damage[$i];
                $this->maxDamage[$i] = $damage[$i];
            }
            return;
        }elseif($difficulty === null){
            $difficulty = Server::getInstance()->getDifficulty();
        }

        if($difficulty >= 1 && $difficulty <= 3){
            $this->minDamage[$difficulty] = $damage[$difficulty];
            $this->maxDamage[$difficulty] = $damage[$difficulty];
        }
    }

    public function setMinDamage($damage, int $difficulty = null){
        if(is_array($damage)){
            for($i = 0; $i < 4; $i++){
                $this->minDamage[$i] = min($damage[$i], $this->getMaxDamage($i));
            }
            return;
        }elseif($difficulty === null){
            $difficulty = Server::getInstance()->getDifficulty();
        }

        if($difficulty >= 1 && $difficulty <= 3){
            $this->minDamage[$difficulty] = min((float) $damage, $this->getMaxDamage($difficulty));
        }
    }

    public function setMaxDamage($damage, int $difficulty = null){
        if(is_array($damage)){
            for($i = 0; $i < 4; $i++){
                $this->maxDamage[$i] = max((int) $damage[$i], $this->getMaxDamage($i));
            }
            return;
        }elseif($difficulty === null){
            $difficulty = Server::getInstance()->getDifficulty();
        }

        if($difficulty >= 1 && $difficulty <= 3){
            $this->maxDamage[$difficulty] = max((int) $damage, $this->getMaxDamage($difficulty));
        }
    }

    private $sunCheck = 0;

    /** true between sunrise and sunset in a dry overworld, as in the original game */
    protected function isSunUp() : bool{
        if($this->level->getName() === "nether"){
            return false;
        }
        if(method_exists($this->level, "getWeather")){
            $weather = $this->level->getWeather();
            if($weather->isRainy() || $weather->isRainyThunder()){
                return false;
            }
        }
        $time = $this->level->getTime() % Level::TIME_FULL;
        return $time < 12500 || $time > 23450;
    }

    protected function inWater() : bool{
        $id = $this->level->getBlockIdAt(Math::floorFloat($this->x), Math::floorFloat($this->y + 0.05), Math::floorFloat($this->z));
        return $id === Block::WATER || $id === Block::STILL_WATER;
    }

    /** true if nothing above the head blocks the sun (glass lets it through) */
    private function seesSky() : bool{
        $x = Math::floorFloat($this->x);
        $z = Math::floorFloat($this->z);
        $clear = [Block::GLASS, Block::GLASS_PANE, 95, 160]; // 95, 160: stained glass
        for($y = Math::floorFloat($this->y + $this->height); $y < 128; $y++){
            $id = $this->level->getBlockIdAt($x, $y, $z);
            if($id === Block::AIR || in_array($id, $clear)){
                continue;
            }
            $block = $this->level->getBlock(new Vector3($x, $y, $z));
            if($block->isSolid() || in_array($id, [Block::LEAVES, 161, Block::WATER, Block::STILL_WATER])){
                return false;
            }
        }
        return true;
    }

    /** undead mobs call this every tick */
    protected function burnInSunlight($tickDiff){
        if($this->inWater()){
            if($this->isOnFire()){
                $this->extinguish();
            }
            return;
        }
        $this->sunCheck -= $tickDiff;
        if($this->sunCheck > 0){
            return;
        }
        $this->sunCheck = 10;
        // 8 seconds of fire, topped up for as long as it stays in the sun
        if($this->isSunUp() && $this->seesSky() && $this->fireTicks <= 40){
            $this->setOnFire(8);
        }
    }

    protected function despawnsInPeaceful() : bool{
        return true;
    }

    public function onUpdate($currentTick){
        if($this->server->getDifficulty() < 1 && $this->despawnsInPeaceful()){
            $this->close();
            return false;
        }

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
        if($this->isFriendly()){
            if(!($target instanceof Player)){
                if($target instanceof Entity){
                    $this->attackEntity($target);
                }elseif(
                    $target instanceof Vector3
                    &&(($this->x - $target->x) ** 2 + ($this->z - $target->z) ** 2) <= 1
                ){
                    $this->moveTime = 0;
                }
            }
        }else{
            if($target instanceof Entity){
                $this->attackEntity($target);
            }elseif(
                $target instanceof Vector3
                &&(($this->x - $target->x) ** 2 + ($this->z - $target->z) ** 2) <= 1
            ){
                $this->moveTime = 0;
            }
        }
        return true;
    }

    public function entityBaseTick($tickDiff = 1, $EnchantL = 0){
        Timings::$timerEntityBaseTick->startTiming();

        $hasUpdate = parent::entityBaseTick($tickDiff, $EnchantL);

        $this->attackDelay += $tickDiff;
        if($this instanceof Enderman){
            if($this->level->getBlock(new Vector3(Math::floorFloat($this->x), (int) $this->y, Math::floorFloat($this->z))) instanceof Water){
                $ev = new EntityDamageEvent($this, EntityDamageEvent::CAUSE_DROWNING, 2);
                $this->attack($ev->getFinalDamage(), $ev);
                $this->move(mt_rand(-20, 20), mt_rand(-20, 20), mt_rand(-20, 20));
            }
        }else{
            if(!($this instanceof \milk\pureentities\entity\monster\walking\IronGolem) && !$this->hasEffect(Effect::WATER_BREATHING) && $this->isInsideOfWater()){
                $hasUpdate = true;
                $airTicks = $this->getDataProperty(self::DATA_AIR) - $tickDiff;
                if($airTicks <= -20){
                    $airTicks = 0;
                    $ev = new EntityDamageEvent($this, EntityDamageEvent::CAUSE_DROWNING, 2);
                    $this->attack($ev->getFinalDamage(), $ev);
                }
                $this->setDataProperty(self::DATA_AIR, self::DATA_TYPE_SHORT, $airTicks);
            }else{
                $this->setDataProperty(self::DATA_AIR, self::DATA_TYPE_SHORT, 300);
            }
        }

        Timings::$timerEntityBaseTick->stopTiming();
        return $hasUpdate;
    }

}