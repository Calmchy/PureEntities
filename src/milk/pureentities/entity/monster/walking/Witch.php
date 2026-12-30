<?php

namespace milk\pureentities\entity\monster\walking;

use milk\pureentities\entity\monster\WalkingMonster;
use milk\pureentities\entity\projectile\Aim;
use milk\pureentities\entity\projectile\WitchPotion;
use pocketmine\entity\Effect;
use pocketmine\entity\Entity;
use pocketmine\entity\ProjectileSource;
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\event\entity\ProjectileLaunchEvent;
use pocketmine\item\Item;
use pocketmine\item\Potion;
use pocketmine\math\Vector3;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\DoubleTag;
use pocketmine\nbt\tag\FloatTag;
use pocketmine\nbt\tag\ListTag;
use pocketmine\nbt\tag\ShortTag;

class Witch extends WalkingMonster implements ProjectileSource{
    const NETWORK_ID = 45;

    public $width = 0.6;
    public $height = 1.8;
    public $eyeHeight = 1.62;

    public function initEntity(){
        $this->setMaxHealth(26);
        parent::initEntity();

    }

    public function getName(){
        return "Witch";
    }

    // walk up to 8 blocks away, then throw from there
    protected function getStopDistance(){
        return 64;
    }

    /** the potion the original game's witch would pick */
    private function choosePotion(Entity $target) : int{
        $distance = $this->distance($target);
        if($distance >= 8 && !$target->hasEffect(Effect::SLOWNESS)){
            return Potion::SLOWNESS;
        }
        if($target->getHealth() >= 8 && !$target->hasEffect(Effect::POISON)){
            return Potion::POISON;
        }
        if($distance <= 3 && !$target->hasEffect(Effect::WEAKNESS) && mt_rand(1, 4) === 1){
            return Potion::WEAKNESS;
        }
        return Potion::HARMING;
    }

    public function attackEntity(Entity $player){
        // one throw every 3 seconds, within 10 blocks and in sight
        if($this->attackDelay < 60 || $this->distanceSquared($player) > 100 || !$this->canSee($player)){
            return;
        }
        $this->attackDelay = 0;

        $from = new Vector3($this->x, $this->y + 1.5, $this->z);
        $to = new Vector3($player->x, $player->y + $player->height * 0.35, $player->z);
        $motion = Aim::solve($from, $to, 0.75, 0.05, 0.03);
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
                new FloatTag("", $this->yaw),
                new FloatTag("", $this->pitch)
            ]),
            "PotionId" => new ShortTag("PotionId", $this->choosePotion($player)),
        ]);

        $potion = Entity::createEntity("WitchPotion", $this->chunk, $nbt, $this);
        if(!($potion instanceof WitchPotion)){
            return;
        }

        $this->server->getPluginManager()->callEvent($launch = new ProjectileLaunchEvent($potion));
        if($launch->isCancelled()){
            $potion->close();
        }else{
            $potion->spawnToAll();
            $this->playShootSound();
        }
    }

    public function getDrops(){
        if($this->lastDamageCause instanceof EntityDamageByEntityEvent){
            return [Item::get(Item::REDSTONE_DUST, 0, mt_rand(0, 2)), Item::get(Item::GLASS_BOTTLE, 0, mt_rand(0, 2))];
        }
        return [];
    }

}
