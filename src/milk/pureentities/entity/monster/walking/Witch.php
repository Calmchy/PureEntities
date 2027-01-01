<?php

namespace milk\pureentities\entity\monster\walking;

use milk\pureentities\entity\monster\WalkingMonster;
use milk\pureentities\entity\projectile\Aim;
use milk\pureentities\entity\projectile\WitchPotion;
use pocketmine\entity\Creature;
use pocketmine\entity\Effect;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\event\entity\EntityRegainHealthEvent;
use pocketmine\network\protocol\MobEquipmentPacket;
use pocketmine\Player;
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

    // Witch dimensions (vanilla 0.14.x: not in protocol - kept for reference)
    public $width = 0.6;
    public $length = 0.6;
    public $height = 1.8;
    public $eyeHeight = 1.62;

    /** potion being drunk, or null */
    private $drinking = null;
    private $drinkTime = 0;
    /** ticks of swiftness left; kept here because mobs cannot take speed effects */
    private $swiftTime = 0;

    public function initEntity(){
        $this->setMaxHealth(26);
        parent::initEntity();

        if(!isset($this->namedtag->MaxSet)){
            $this->setHealth(26);
        }
    }

    public function saveNBT(){
        parent::saveNBT();
        $this->namedtag->MaxSet = new ShortTag("MaxSet", 1);
    }

    public function getSpeed() : float{
        return ($this->swiftTime > 0 ? 1.2 : 1) * ($this->drinking !== null ? 0.75 : 1);
    }

    public function isDrinking() : bool{
        return $this->drinking !== null;
    }

    public function attack($damage, EntityDamageEvent $source){
        // witches shrug off most magic damage
        if($source->getCause() === EntityDamageEvent::CAUSE_MAGIC){
            $source->setDamage($source->getDamage() * 0.15);
            $damage *= 0.15;
        }
        parent::attack($damage, $source);
    }

    /** which potion the original game's witch would drink this tick */
    private function wantedDrink(){
        $cause = $this->lastDamageCause === null ? null : $this->lastDamageCause->getCause();
        $burning = $this->isOnFire() || $cause === EntityDamageEvent::CAUSE_LAVA;
        if(mt_rand(1, 100) <= 15 && $this->isInsideOfWater() && !$this->hasEffect(Effect::WATER_BREATHING)){
            return Potion::WATER_BREATHING;
        }
        if(mt_rand(1, 100) <= 15 && $burning && !$this->hasEffect(Effect::FIRE_RESISTANCE)){
            return Potion::FIRE_RESISTANCE;
        }
        if(mt_rand(1, 100) <= 5 && $this->getHealth() < $this->getMaxHealth()){
            return Potion::HEALING;
        }
        $target = $this->baseTarget;
        if($target instanceof Creature && $this->swiftTime <= 0 && mt_rand(1, 100) <= 50 && $this->distanceSquared($target) > 121){
            return Potion::SWIFTNESS;
        }
        return null;
    }

    private function sendHeld(Player $player, Item $item){
        $pk = new MobEquipmentPacket();
        $pk->eid = $this->getId();
        $pk->item = $item;
        $pk->slot = 0;
        $pk->selectedSlot = 0;
        $player->dataPacket($pk);
    }

    private function showHeld(Item $item){
        foreach($this->getViewers() as $player){
            $this->sendHeld($player, $item);
        }
    }

    public function spawnTo(Player $player){
        parent::spawnTo($player);
        if($this->drinking !== null && isset($this->hasSpawned[$player->getLoaderId()])){
            $this->sendHeld($player, Item::get(Item::POTION, $this->drinking, 1));
        }
    }

    private function finishDrink(){
        switch($this->drinking){
            case Potion::HEALING:
                $this->heal(4, new EntityRegainHealthEvent($this, 4, EntityRegainHealthEvent::CAUSE_MAGIC));
                break;
            case Potion::FIRE_RESISTANCE:
                $this->addEffect(Effect::getEffect(Effect::FIRE_RESISTANCE)->setDuration(3600));
                $this->extinguish();
                break;
            case Potion::WATER_BREATHING:
                $this->addEffect(Effect::getEffect(Effect::WATER_BREATHING)->setDuration(3600));
                break;
            case Potion::SWIFTNESS:
                $this->swiftTime = 3600;
                break;
        }
        $this->drinking = null;
        $this->showHeld(Item::get(Item::AIR, 0, 0));
    }

    public function entityBaseTick($tickDiff = 1, $EnchantL = 0){
        $hasUpdate = parent::entityBaseTick($tickDiff, $EnchantL);
        if(!$this->isAlive()){
            return $hasUpdate;
        }
        if($this->swiftTime > 0){
            $this->swiftTime -= $tickDiff;
        }
        if($this->drinking !== null){
            $this->drinkTime -= $tickDiff;
            if($this->drinkTime <= 0){
                $this->finishDrink();
            }
        }elseif(($potion = $this->wantedDrink()) !== null){
            $this->drinking = $potion;
            $this->drinkTime = 32;
            $this->showHeld(Item::get(Item::POTION, $potion, 1));
        }
        return $hasUpdate;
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
        if($this->drinking !== null || $this->attackDelay < 60 || $this->distanceSquared($player) > 100 || !$this->canSee($player)){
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
