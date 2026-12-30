<?php

namespace milk\pureentities\task;

use milk\pureentities\PureEntities;
use milk\pureentities\entity\BaseEntity;
use milk\pureentities\entity\monster\Monster;
use pocketmine\level\Level;
use pocketmine\level\Position;
use pocketmine\math\Vector3;
use pocketmine\scheduler\PluginTask;

/**
 * Natural spawning, run every 10 seconds (200 ticks) near each online player.
 * Change the limits and mob lists below to tune it. Monsters need night (except in the
 * world named "nether") and difficulty above peaceful.
 */
class AutoSpawnTask extends PluginTask{

    const ANIMAL_LIMIT = 10;   // per player area
    const MONSTER_LIMIT = 8;   // per player area
    const LEVEL_LIMIT = 80;    // per world
    const AREA = 48;
    const DESPAWN = 80;

    private $animals = ["Cow", "Pig", "Sheep", "Chicken"];
    private $monsters = ["Zombie", "Skeleton", "Spider", "Creeper"];
    private $netherMonsters = ["PigZombie", "PigZombie", "PigZombie", "Ghast", "Blaze"];

    /** monsters made by this task, so only these are removed again */
    private $spawned = [];

    public function onRun($currentTick){
        $this->despawnFarMonsters();
        foreach($this->owner->getServer()->getOnlinePlayers() as $player){
            if($player->spawned){
                $this->spawnAround($player->getLevel(), $player);
            }
        }
    }

    public function spawnAround(Level $level, Vector3 $center){
        $animals = 0;
        $monsters = 0;
        $total = 0;
        foreach($level->getEntities() as $entity){
            if(!($entity instanceof BaseEntity)) continue;
            $total++;
            if(abs($entity->x - $center->x) > self::AREA || abs($entity->z - $center->z) > self::AREA) continue;
            if($entity instanceof Monster){
                $monsters++;
            }else{
                $animals++;
            }
        }
        if($total >= self::LEVEL_LIMIT) return;

        $server = $this->owner->getServer();
        $nether = $level->getName() === "nether";
        $time = $level->getTime() % 24000;
        $night = $time > 13000 && $time < 23000;

        if($server->getDifficulty() > 0 && $server->getConfigBoolean("spawn-mobs", true) && ($nether || $night) && $monsters < self::MONSTER_LIMIT){
            $list = $nether ? $this->netherMonsters : $this->monsters;
            $entity = $this->trySpawn($level, $center, $list[array_rand($list)], false);
            if($entity !== null){
                $this->spawned[$entity->getId()] = $entity;
            }
        }
        if(!$nether && $server->getConfigBoolean("spawn-animals", true) && $animals < self::ANIMAL_LIMIT){
            $this->trySpawn($level, $center, $this->animals[array_rand($this->animals)], true);
        }
    }

    private function trySpawn(Level $level, Vector3 $center, $type, $needGrass){
        for($i = 0; $i < 10; $i++){
            $angle = deg2rad(mt_rand(0, 359));
            $distance = mt_rand(14, 32);
            $x = (int) floor($center->x + cos($angle) * $distance);
            $z = (int) floor($center->z + sin($angle) * $distance);
            if(!$level->isChunkLoaded($x >> 4, $z >> 4)) continue;

            $top = min(125, (int) $center->y + 16);
            $bottom = max(1, (int) $center->y - 16);
            for($y = $top; $y >= $bottom; $y--){
                $ground = $level->getBlockIdAt($x, $y, $z);
                if($ground === 0 || $level->getBlockIdAt($x, $y + 1, $z) !== 0 || $level->getBlockIdAt($x, $y + 2, $z) !== 0) continue;
                // no spawning on water or lava, animals only on grass
                if(($ground >= 8 && $ground <= 11) || ($needGrass && $ground !== 2)) break;

                $entity = PureEntities::create($type, new Position($x + 0.5, $y + 1, $z + 0.5, $level));
                if($entity !== null){
                    $entity->spawnToAll();
                }
                return $entity;
            }
        }
        return null;
    }

    private function despawnFarMonsters(){
        foreach($this->spawned as $id => $entity){
            if($entity->closed){
                unset($this->spawned[$id]);
                continue;
            }
            foreach($entity->getLevel()->getPlayers() as $player){
                if($entity->distanceSquared($player) < self::DESPAWN * self::DESPAWN) continue 2;
            }
            $entity->close();
            unset($this->spawned[$id]);
        }
    }

}
