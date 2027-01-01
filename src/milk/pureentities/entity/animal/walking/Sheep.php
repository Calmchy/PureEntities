<?php

namespace milk\pureentities\entity\animal\walking;

use milk\pureentities\entity\animal\WalkingAnimal;
use pocketmine\entity\Colorable;
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\item\Item;
use pocketmine\math\Math;
use pocketmine\math\Vector3;
use pocketmine\nbt\tag\ByteTag;
use pocketmine\Player;

class Sheep extends WalkingAnimal implements Colorable{
    const NETWORK_ID = 13;

    // Sheep dimensions (vanilla 0.14.x: width=0.9, length=0.9, height=1.4)
    public $width = 0.9;
    public $length = 0.9;
    public $height = 1.4;

    private $color = 0;
    private $sheared = false;
    private $eatTime = 0;

    public function getName(){
        return "Sheep";
    }

    public function initEntity(){
        parent::initEntity();

        $this->limitHealth(8);
        $this->color = isset($this->namedtag->Color) ? (int) $this->namedtag["Color"] : self::naturalColor();
        $this->sheared = isset($this->namedtag->Sheared) && $this->namedtag["Sheared"] > 0;
        $this->updateWool();
    }

    public function saveNBT(){
        parent::saveNBT();
        $this->namedtag->Color = new ByteTag("Color", $this->color);
        $this->namedtag->Sheared = new ByteTag("Sheared", $this->sheared ? 1 : 0);
    }

    /** wool colour odds of naturally spawned sheep */
    private static function naturalColor() : int{
        $roll = mt_rand(1, 1000);
        if($roll <= 50) return 15; // black
        if($roll <= 100) return 7; // gray
        if($roll <= 150) return 8; // light gray
        if($roll <= 180) return 12; // brown
        if($roll <= 182) return 6; // pink
        return 0; // white
    }

    public function getColor() : int{
        return $this->color;
    }

    public function setColor(int $color){
        $this->color = $color & 0x0f;
        $this->updateWool();
    }

    public function isSheared() : bool{
        return $this->sheared;
    }

    public function setSheared(bool $value){
        $this->sheared = $value;
        $this->updateWool();
    }

    /** metadata 16: colour in the low four bits, 0x10 when sheared */
    private function updateWool(){
        $this->setDataProperty(16, self::DATA_TYPE_BYTE, $this->color | ($this->sheared ? 0x10 : 0));
    }

    public function getBreedFoods() : array{
        return [Item::WHEAT];
    }

    public function onInteract(Player $player, Item $item) : bool{
        if($item->getId() !== Item::SHEARS){
            return parent::onInteract($player, $item);
        }
        if($this->sheared || $this->isBaby()){
            return false;
        }
        $this->setSheared(true);
        $this->level->dropItem($this->add(0, 1, 0), Item::get(Item::WOOL, $this->color, mt_rand(1, 3)));
        if(!$player->isCreative()){
            $item->setDamage($item->getDamage() + 1);
            $player->getInventory()->setItemInHand($item->getDamage() >= 238 ? Item::get(Item::AIR, 0, 0) : $item);
        }
        return true;
    }

    protected function prepareBaby($baby, $mate){
        parent::prepareBaby($baby, $mate);
        $baby->setColor(mt_rand(0, 1) ? $this->color : $mate->getColor());
    }

    /** position of the grass this sheep could eat, or null */
    private function findGrass(){
        $pos = new Vector3(Math::floorFloat($this->x), Math::floorFloat($this->y + 0.05), Math::floorFloat($this->z));
        if($this->level->getBlockIdAt($pos->x, $pos->y, $pos->z) === Item::TALL_GRASS){
            return $pos;
        }
        $pos->y = Math::floorFloat($this->y - 0.05);
        return $this->level->getBlockIdAt($pos->x, $pos->y, $pos->z) === Item::GRASS ? $pos : null;
    }

    private function finishEating(){
        $pos = $this->findGrass();
        if($pos === null){
            return;
        }
        $grass = $this->level->getBlockIdAt($pos->x, $pos->y, $pos->z) === Item::GRASS;
        $this->level->setBlock($pos, \pocketmine\block\Block::get($grass ? Item::DIRT : Item::AIR));
        $this->setSheared(false);
        if($this->isBaby()){
            $this->growTime = max(1, $this->growTime - 1200);
        }
    }

    public function entityBaseTick($tickDiff = 1, $EnchantL = 0){
        $hasUpdate = parent::entityBaseTick($tickDiff, $EnchantL);

        if($this->eatTime > 0){
            $this->eatTime -= $tickDiff;
            $this->stayTime = max(0, $this->eatTime);
            if($this->eatTime <= 0){
                $this->finishEating();
            }
        }elseif($this->goal === null && !$this->isKnockback() && mt_rand(1, $this->isBaby() ? 50 : 1000) <= $tickDiff && $this->findGrass() !== null){
            $this->eatTime = $this->stayTime = 40;
            $this->sendEntityEvent(10); // head down to graze
        }
        return $hasUpdate;
    }

    public function getDrops(){
        if(!$this->isBaby() && !$this->sheared && $this->lastDamageCause instanceof EntityDamageByEntityEvent){
            return [Item::get(Item::WOOL, $this->color, 1)];
        }
        return [];
    }

}
