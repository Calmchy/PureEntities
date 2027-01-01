<?php

namespace milk\pureentities\entity\animal\walking;

use milk\pureentities\entity\animal\WalkingAnimal;
use milk\pureentities\entity\monster\walking\Zombie;
use milk\pureentities\entity\monster\walking\ZombieVillager;
use pocketmine\block\Liquid;
use pocketmine\entity\Creature;
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\math\Math;
use pocketmine\math\Vector3;
use pocketmine\Player;

class Villager extends WalkingAnimal{
    const NETWORK_ID = 15;

    // Villager dimensions (vanilla 0.14.x: width=0.6, length=0.6, height=1.9)
    public $width = 0.6;
    public $length = 0.6;
    public $height = 1.9;
    public $eyeHeight = 1.62;

    /** player being watched while standing */
    private $gaze = null;
    private $lookYaw = 0;

    /** what it is running from */
    private $threat = null;
    private $panicTime = 0;
    private $repathTime = 0;

    public function getName(){
        return "Villager";
    }

    public function initEntity(){
        $this->setMaxHealth(20);
        parent::initEntity();
    }

    // villagers never attack
    public function targetOption(Creature $creature, float $distance) : bool{
        return false;
    }

    public function getSpeed() : float{
        return $this->panicTime > 0 ? 1.2 : 0.6;
    }

    public function attack($damage, EntityDamageEvent $source){
        parent::attack($damage, $source);

        if(!$source->isCancelled() && $source instanceof EntityDamageByEntityEvent){
            $this->threat = $source->getDamager();
            $this->panicTime = 100;
            $this->repathTime = 0;
        }
    }

    public function entityBaseTick($tickDiff = 1, $EnchantL = 0){
        $hasUpdate = parent::entityBaseTick($tickDiff, $EnchantL);

        $this->repathTime -= $tickDiff;
        if($this->panicTime > 0){
            $this->panicTime -= $tickDiff;
            if($this->panicTime <= 0){
                // calm down: stop running and choose something else to do
                $this->threat = null;
                $this->moveTime = 0;
            }
        }
        return $hasUpdate;
    }

    private function findZombie(){
        $best = null;
        $near = 64; // 8 blocks
        foreach($this->level->getEntities() as $entity){
            if(($entity instanceof Zombie || $entity instanceof ZombieVillager) && $entity->isAlive() && !$entity->closed){
                $distance = $this->distanceSquared($entity);
                if($distance <= $near){
                    $near = $distance;
                    $best = $entity;
                }
            }
        }
        return $best;
    }

    protected function checkTarget(){
        if($this->isKnockback()){
            return;
        }

        if($this->repathTime <= 0){
            $zombie = $this->findZombie();
            if($zombie !== null){
                $this->threat = $zombie;
                $this->panicTime = max($this->panicTime, 40);
            }
        }

        if($this->panicTime > 0 && $this->threat !== null){
            if($this->repathTime <= 0){
                $this->repathTime = 10;
                $this->stayTime = 0;
                $this->moveTime = 40;
                $this->baseTarget = $this->escapePoint($this->threat);
            }
            return;
        }

        if($this->repathTime <= 0){
            $this->repathTime = 10;
        }

        // the normal water handling (swim to a bank) still applies
        if($this->level->getBlock(new Vector3(Math::floorFloat($this->x), Math::floorFloat($this->y + 0.05), Math::floorFloat($this->z))) instanceof Liquid){
            parent::checkTarget();
            return;
        }

        if($this->stayTime > 0){
            return;
        }

        if($this->moveTime <= 0 || !($this->baseTarget instanceof Vector3)){
            $this->idle();
        }
    }

    /** pick the next peaceful thing to do: stroll, look around, watch a player or just stand */
    private function idle(){
        $choice = mt_rand(1, 100);
        if($choice <= 45){
            $angle = mt_rand(0, 359) * M_PI / 180;
            if($this->isOpen(cos($angle), sin($angle))){
                $length = mt_rand(3, 8);
                $this->moveTime = mt_rand(60, 120);
                $this->baseTarget = new Vector3($this->x + cos($angle) * $length, $this->y, $this->z + sin($angle) * $length);
                return;
            }
        }

        // stand still for a moment
        $this->motionX = 0;
        $this->motionZ = 0;
        $this->stayTime = $this->moveTime = mt_rand(30, 80);
        $this->baseTarget = new Vector3($this->x, $this->y, $this->z);
        // updateMove() turns a mob towards a new target, so the gaze is applied after it
        $this->gaze = null;
        if($choice <= 70){
            foreach($this->level->getEntities() as $entity){
                if($entity instanceof Player && $this->distanceSquared($entity) <= 36){
                    $this->gaze = $entity;
                    break;
                }
            }
        }
        $this->lookYaw = $choice > 85 ? $this->yaw : mt_rand(0, 359);
    }

    public function updateMove($tickDiff){
        $target = parent::updateMove($tickDiff);

        if($this->stayTime > 0 && $this->panicTime <= 0){
            if($this->gaze !== null && !$this->gaze->closed){
                $x = $this->gaze->x - $this->x;
                $z = $this->gaze->z - $this->z;
                $this->yaw = rad2deg(atan2(-$x, $z));
                $this->pitch = rad2deg(-atan2($this->gaze->y - $this->y, sqrt($x * $x + $z * $z)));
            }else{
                $this->yaw = $this->lookYaw;
                $this->pitch = 0;
            }
            $this->updateMovement();
        }
        return $target;
    }

    // villagers are not bred by feeding
    public function onInteract(Player $player, \pocketmine\item\Item $item) : bool{
        return false;
    }

    public function getDrops(){
        return [];
    }

}
