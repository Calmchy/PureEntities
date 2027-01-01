<?php

namespace milk\pureentities\entity\monster\walking;

use milk\pureentities\entity\monster\WalkingMonster;
use milk\pureentities\entity\projectile\Aim;
use pocketmine\entity\Entity;
use pocketmine\math\Vector3;
use pocketmine\entity\Projectile;
use pocketmine\entity\ProjectileSource;
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\event\entity\ProjectileLaunchEvent;
use pocketmine\item\Item;
use pocketmine\block\Block;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\math\Math;
use pocketmine\nbt\tag\ByteTag;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\DoubleTag;
use pocketmine\nbt\tag\ListTag;
use pocketmine\nbt\tag\FloatTag;
use pocketmine\Player;
use pocketmine\entity\Creature;

class SnowGolem extends WalkingMonster implements ProjectileSource{
    const NETWORK_ID = 21;
    /** metadata byte whose 0x10 bit means "sheared", as for sheep */
    const DATA_SHEARED = 16;

    // Snow Golem dimensions (vanilla 0.14.x: width=0.7, length=0.7, height=1.9)
    public $width = 0.7;
    public $length = 0.7;
    public $height = 1.9;

    private $meltTime = 0;
    private $sheared = false;

    // a little slower than other mobs, as in the original game (0.2 against 0.25)
    public function getSpeed() : float{
        return 0.8;
    }

    public function isSheared() : bool{
        return $this->sheared;
    }

    private function setSheared(bool $value){
        $this->sheared = $value;
        $this->setDataProperty(self::DATA_SHEARED, self::DATA_TYPE_BYTE, $value ? 0x10 : 0);
    }

    public function onInteract(Player $player, Item $item) : bool{
        if($item->getId() !== Item::SHEARS || $this->sheared){
            return false;
        }
        $this->setSheared(true);
        $this->level->dropItem($this->add(0, 1.5, 0), Item::get(Item::PUMPKIN, 0, 1));
        if(!$player->isCreative()){
            $item->setDamage($item->getDamage() + 1);
            $player->getInventory()->setItemInHand($item->getDamage() >= 238 ? Item::get(Item::AIR, 0, 0) : $item);
        }
        return true;
    }

    public function saveNBT(){
        parent::saveNBT();
        $this->namedtag->Sheared = new ByteTag("Sheared", $this->sheared ? 1 : 0);
    }

    public function entityBaseTick($tickDiff = 1, $EnchantL = 0){
        $hasUpdate = parent::entityBaseTick($tickDiff, $EnchantL);

        $this->meltTime += $tickDiff;
        if($this->meltTime >= 10 && $this->isAlive()){
            $this->meltTime = 0;
            $cause = $this->getMeltCause();
            if($cause !== null){
                $this->attack(1, new EntityDamageEvent($this, $cause, 1));
                $hasUpdate = true;
            }
        }
        return $hasUpdate;
    }

    /** @return int|null damage cause while in water, rain or a hot biome */
    private function getMeltCause(){
        $x = Math::floorFloat($this->x);
        $y = Math::floorFloat($this->y + 0.05);
        $z = Math::floorFloat($this->z);

        $block = $this->level->getBlockIdAt($x, $y, $z);
        if($block === Block::WATER || $block === Block::STILL_WATER){
            return EntityDamageEvent::CAUSE_DROWNING;
        }

        // desert, hell, savanna and mesa biomes
        if(in_array($this->level->getBiomeId($x, $z), [2, 8, 17, 35, 36, 37, 38, 39])){
            return EntityDamageEvent::CAUSE_FIRE_TICK;
        }

        // rain, only if the server has weather and nothing is overhead
        if(method_exists($this->level, "getWeather")){
            $weather = $this->level->getWeather();
            if($weather->isRainy() || $weather->isRainyThunder()){
                for($above = $y + 2; $above < 128; $above++){
                    if($this->level->getBlockIdAt($x, $above, $z) !== Block::AIR){
                        return null;
                    }
                }
                return EntityDamageEvent::CAUSE_DROWNING;
            }
        }
        return null;
    }

    public function initEntity(){
        $this->setMaxHealth(4);
        parent::initEntity();
        $this->setSheared(isset($this->namedtag->Sheared) && $this->namedtag["Sheared"]);

        $this->setFriendly(true);
    }

    protected function getStopDistance(){
        return 36;
    }

    protected function floats() : bool{
        return false;
    }

    protected function avoidsWater() : bool{
        return true;
    }

    public function getName(){
        return "SnowGolem";
    }

    public function targetOption(Creature $creature, float $distance) : bool{
        // golems only fight hostile mobs, never players, villagers or animals
        return $creature instanceof \milk\pureentities\entity\monster\Monster && !($creature instanceof Wolf) && !$creature->isFriendly() && $creature->isAlive() && $distance <= 100;
    }

    public function attackEntity(Entity $player){
        if($this->attackDelay > 20 && mt_rand(1, 32) < 4 && $this->distanceSquared($player) <= 100 && $this->canSee($player)){
            $this->attackDelay = 0;

            $f = 1.2;
            $spread = 0.02;
            $from = new Vector3($this->x, $this->y + 1.5, $this->z);
            // aim at the middle of the body, allowing for how far the snowball falls on the way
            $to = new Vector3($player->x, $player->y + $player->height * 0.55, $player->z);
            $motion = Aim::solve($from, $to, $f, 0.03, $spread);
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

            /** @var Projectile $snowball */
            $snowball = Entity::createEntity("Snowball", $this->chunk, $nbt, $this);
            $this->server->getPluginManager()->callEvent($launch = new ProjectileLaunchEvent($snowball));
            if($launch->isCancelled()){
                $snowball->kill();
            }else{
                $snowball->spawnToAll();
                $this->playShootSound();
            }
        }
    }

    public function getDrops(){
        // 0-15 snowballs however it died (killed, melted or burned)
        $count = mt_rand(0, 15);
        return $count > 0 ? [Item::get(Item::SNOWBALL, 0, $count)] : [];
    }

}
