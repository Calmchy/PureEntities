<?php

namespace milk\pureentities\entity\animal\walking;

use milk\pureentities\entity\animal\WalkingAnimal;
use pocketmine\item\Item;
use pocketmine\Player;
use pocketmine\event\entity\EntityDamageByEntityEvent;

class Cow extends WalkingAnimal{
    const NETWORK_ID = 11;

    // Cow dimensions (vanilla 0.14.x: width=0.9, length=0.9, height=1.4)
    public $width = 0.9;
    public $length = 0.9;
    public $height = 1.4;
    public $eyeHeight = 1.2;

    public function getName(){
        return "Cow";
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
        return $this->milk($player, $item) || parent::onInteract($player, $item);
    }

    public function getDrops(){
        if($this->isBaby()){
            return [];
        }
        if($this->lastDamageCause instanceof EntityDamageByEntityEvent){
            switch(mt_rand(0, 1)){
                case 0:
                    return [Item::get(Item::RAW_BEEF, 0, 1)];
                case 1:
                    return [Item::get(Item::LEATHER, 0, 1)];
            }
        }
        return [];
    }
}