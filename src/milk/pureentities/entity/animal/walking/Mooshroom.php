<?php

namespace milk\pureentities\entity\animal\walking;

use milk\pureentities\entity\animal\WalkingAnimal;
use pocketmine\item\Item;
use pocketmine\Player;
use pocketmine\event\entity\EntityDamageByEntityEvent;

class Mooshroom extends WalkingAnimal{
    const NETWORK_ID = 16;

    public $width = 1.45;
    public $height = 1.12;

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

    public function onInteract(Player $player, Item $item) : bool{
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