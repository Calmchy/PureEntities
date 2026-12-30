<?php

namespace milk\pureentities\entity;

use pocketmine\block\Liquid;
use pocketmine\item\Item;
use pocketmine\level\Position;
use pocketmine\math\Math;
use pocketmine\math\Vector3;
use pocketmine\nbt\tag\ByteTag;
use pocketmine\nbt\tag\StringTag;
use pocketmine\network\protocol\EntityEventPacket;
use pocketmine\event\entity\EntityRegainHealthEvent;
use pocketmine\Player;

/** taming, sitting and following the owner; use together with Breedable */
trait Pet{

    private $ownerName = "";
    private $sitting = false;

    public function isTamed() : bool{
        return $this->ownerName !== "";
    }

    public function getOwnerName() : string{
        return $this->ownerName;
    }

    public function isOwner(Player $player) : bool{
        return strtolower($player->getName()) === $this->ownerName;
    }

    /** @return Player|null the owner, if online and in this world */
    public function getOwnerPlayer(){
        if(!$this->isTamed()){
            return null;
        }
        $player = $this->server->getPlayerExact($this->ownerName);
        return $player !== null && $player->spawned && $player->isAlive() && $player->getLevel() === $this->level ? $player : null;
    }

    public function isSitting() : bool{
        return $this->sitting;
    }

    public function setSitting(bool $value){
        $this->sitting = $value;
        $this->baseTarget = null;
        $this->moveTime = 0;
        $this->motionX = $this->motionZ = 0;
        $this->updatePetFlags();
    }

    protected function initPet(){
        if(isset($this->namedtag->Owner)){
            $this->ownerName = (string) $this->namedtag["Owner"];
        }
        if(isset($this->namedtag->Sitting)){
            $this->sitting = (bool) $this->namedtag["Sitting"];
        }
    }

    protected function savePet(){
        $this->namedtag->Owner = new StringTag("Owner", $this->ownerName);
        $this->namedtag->Sitting = new ByteTag("Sitting", $this->sitting ? 1 : 0);
    }

    /** metadata 16: 1 sitting, 2 angry, 4 tamed. The owner name stays on the server: sending it as metadata 17 is suspected of crashing 0.14 clients */
    protected function updatePetFlags(){
        $flags = ($this->sitting ? 1 : 0) | ($this->isAngryPet() ? 2 : 0) | ($this->isTamed() ? 4 : 0);
        $this->setDataProperty(16, self::DATA_TYPE_BYTE, $flags);
        if($this->isTamed()){
            // visible marker: whose pet this is and what it is doing
            $this->setNameTag($this->ownerName . "'s " . $this->getName() . ($this->sitting ? " [sitting]" : " [following]"));
            $this->setNameTagVisible(true);
        }
    }

    protected function isAngryPet() : bool{
        return false;
    }

    public function tame(Player $player){
        $this->ownerName = strtolower($player->getName());
        $this->onTamed();
        $this->setSitting(true);
    }

    protected function onTamed(){

    }

    /** one in three chance, hearts on success and smoke on failure */
    protected function tryTame(Player $player){
        self::consumeHeld($player);
        if(mt_rand(1, 3) === 1){
            $this->tame($player);
            $this->sendEntityEvent(EntityEventPacket::TAME_SUCCESS);
        }else{
            $this->sendEntityEvent(EntityEventPacket::TAME_FAIL);
        }
    }

    /** healing, breeding and sit/stand for a tamed pet */
    protected function interactTamed(Player $player, Item $item) : bool{
        if($this->isBreedFood($item) && $this->getHealth() < $this->getMaxHealth()){
            $this->heal(4, new EntityRegainHealthEvent($this, 4, EntityRegainHealthEvent::CAUSE_EATING));
            self::consumeHeld($player);
            $this->sendEntityEvent(EntityEventPacket::TAME_SUCCESS);
            return true;
        }
        if($this->feedForBreeding($player, $item)){
            return true;
        }
        if($this->isOwner($player)){
            $this->setSitting(!$this->sitting);
            return true;
        }
        return false;
    }

    /** teleport next to an owner who got too far away */
    protected function catchUp(Player $owner) : bool{
        if($this->distanceSquared($owner) <= 144){
            return false;
        }
        $x = Math::floorFloat($owner->x);
        $y = Math::floorFloat($owner->y);
        $z = Math::floorFloat($owner->z);
        $ground = $this->level->getBlock(new Vector3($x, $y - 1, $z));
        if(!$ground->isSolid() || $this->level->getBlock(new Vector3($x, $y, $z)) instanceof Liquid){
            return false; // the owner is flying, falling or swimming
        }
        $this->teleport(new Position($owner->x, $y, $owner->z, $this->level));
        $this->baseTarget = null;
        $this->moveTime = 0;
        return true;
    }

    /** a sitting pet only falls */
    protected function sitMove($tickDiff){
        $this->motionX = $this->motionZ = 0;
        $this->motionY = $this->onGround ? -$this->gravity : $this->motionY - $this->gravity;
        $this->move(0, $this->motionY * $tickDiff, 0);
        $this->updateMovement();
    }

    protected function shouldStaySitting() : bool{
        return $this->sitting && !$this->isKnockback() && !$this->isWaterAt($this->y + 0.05);
    }

}
