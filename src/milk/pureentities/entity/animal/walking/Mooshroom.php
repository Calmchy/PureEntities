<?php

namespace milk\pureentities\entity\animal\walking;

use milk\pureentities\entity\animal\WalkingAnimal;
use milk\pureentities\PureEntities;
use pocketmine\block\Block;
use pocketmine\level\Location;
use pocketmine\level\particle\HugeExplodeParticle;
use pocketmine\item\Item;
use pocketmine\Player;
use pocketmine\event\entity\EntityDamageByEntityEvent;

class Mooshroom extends WalkingAnimal{
    const NETWORK_ID = 16;

    // same body as a cow (vanilla 0.14.x: width=0.9, length=0.9, height=1.4)
    public $width = 0.9;
    public $length = 0.9;
    public $height = 1.4;
    public $eyeHeight = 1.2;

    public function getName(){
        return "Mooshroom";
    }

    public function initEntity(){
        parent::initEntity();

        $this->limitHealth(10);
    }

    public function getBreedFoods() : array{
        return [Item::WHEAT];
    }

    /** an empty bucket on an adult gives a milk bucket */
    protected function milk(Player $player, Item $item) : bool{
        if($item->getId() !== Item::BUCKET || $item->getDamage() !== 0 || $this->isBaby()){
            return false;
        }
        $this->exchange($player, Item::get(Item::BUCKET, 1, 1));
        return true;
    }

    /** turns one held container into a full one */
    protected function exchange(Player $player, Item $result){
        $inventory = $player->getInventory();
        if($player->isCreative()){
            if(!$inventory->contains($result)){
                $inventory->addItem($result);
            }
        }elseif($inventory->getItemInHand()->getCount() <= 1){
            $inventory->setItemInHand($result);
        }else{
            self::consumeHeld($player);
            if($inventory->canAddItem($result)){
                $inventory->addItem($result);
            }else{
                $player->getLevel()->dropItem($player, $result);
            }
        }
    }

    /** turns an adult into a cow and drops 5 red mushrooms */
    protected function shear(Player $player, Item $item) : bool{
        if($this->closed || !$this->isAlive() || $this->isBaby()){
            return false;
        }
        $level = $this->level;
        $position = new Location($this->x, $this->y, $this->z, $this->yaw, $this->pitch, $level);
        $cow = PureEntities::create("Cow", $position);
        if($cow === null){
            return false; // keep the mooshroom and the shears as they are
        }
        $cow->setHealth($this->getHealth());
        if($this->getNameTag() !== ""){
            $cow->setNameTag($this->getNameTag());
            $cow->setNameTagVisible($this->isNameTagVisible());
        }
        if($this->fireTicks > 0){
            $cow->setOnFire((int) ceil($this->fireTicks / 20));
        }

        // close first: a second tap then finds no mooshroom to shear
        $this->close();
        $cow->spawnToAll();

        $middle = $position->add(0, 0.7, 0);
        $level->addParticle(new HugeExplodeParticle($middle));
        for($i = 0; $i < 5; $i++){
            $level->dropItem($middle, Item::get(Block::RED_MUSHROOM, 0, 1));
        }

        if(!$player->isCreative()){
            $item->setDamage($item->getDamage() + 1);
            $player->getInventory()->setItemInHand($item->getDamage() >= $item->getMaxDurability() ? Item::get(Item::AIR, 0, 0) : $item);
        }
        return true;
    }

    public function onInteract(Player $player, Item $item) : bool{
        if($item->getId() === Item::SHEARS){
            return $this->shear($player, $item);
        }
        if($item->getId() === Item::BOWL && !$this->isBaby()){
            $this->exchange($player, Item::get(Item::MUSHROOM_STEW, 0, 1));
            return true;
        }
        return $this->milk($player, $item) || parent::onInteract($player, $item);
    }

    public function getDrops(){
        if($this->isBaby()){
            return [];
        }
        $drops = [];
        if($this->lastDamageCause instanceof EntityDamageByEntityEvent){
              $drops[] = Item::get(Item::MUSHROOM_STEW, 0, 1);
        }
        return $drops;
    }
}