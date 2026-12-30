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

/**
 * Taming, sitting and following, shared by wolves and ocelots.
 * The owner is saved in the mob's NBT, so pets survive restarts.
 */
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

    /** spawn it again so the client redraws the pose or face */
    private function respawnForViewers(){
        if(!$this->closed && count($this->getViewers()) > 0){
            $this->despawnFromAll();
            $this->spawnToAll();
        }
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

    /**
     * Send the owner's name to the client (metadata 17, string), the same layout Nukkit 0.14.3 uses.
     * The client probably needs it to show Sit/Stand. It was once suspected of crashing 0.14 clients:
     * if yours crashes near a pet, set this to false. Tapping the pet still toggles sitting.
     */
    private static $SEND_OWNER_NAME = false; // set to false it well crash the client

    /** metadata 16 is a bit field: 1 sitting, 2 angry, 4 tamed */
    protected function updatePetFlags(){
        $flags = ($this->sitting ? 1 : 0) | ($this->isAngryPet() ? 2 : 0) | ($this->isTamed() ? 4 : 0);
        $changed = $this->setDataProperty(16, self::DATA_TYPE_BYTE, $flags);
        if(self::$SEND_OWNER_NAME && $this->isTamed()){
            // the name must match the player's own spelling, and ours is stored in lower case
            $owner = $this->server->getOfflinePlayer($this->ownerName);
            $online = $this->server->getPlayerExact($this->ownerName);
            $this->setDataProperty(17, self::DATA_TYPE_STRING, $online !== null ? $online->getName() : $owner->getName());
        }
        // no floating label over pets; this also clears the one saved on pets tamed before
        if($this->isTamed()){
            $this->setNameTag("");
            $this->setNameTagVisible(false);
        }
        // only once per real change, after all the data above is in place
        if($changed){
            $this->respawnForViewers();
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
