<?php

namespace milk\pureentities\entity;

use milk\pureentities\PureEntities;
use pocketmine\item\Item;
use pocketmine\nbt\tag\IntTag;
use pocketmine\network\protocol\EntityEventPacket;
use pocketmine\Player;

/** love mode, babies and following food, as in the original game */
trait Breedable{

    protected $loveTime = 0;
    protected $breedCooldown = 0;
    /** ticks left as a baby */
    protected $growTime = 0;
    private $matingTime = 0;
    private $smallSize = false;

    /** @return int[] item ids this mob follows and breeds with */
    public function getBreedFoods() : array{
        return [];
    }

    public function isBreedFood(Item $item) : bool{
        return in_array($item->getId(), $this->getBreedFoods());
    }

    public function canBreed() : bool{
        return true;
    }

    public function isBaby() : bool{
        return $this->growTime > 0;
    }

    public function isInLove() : bool{
        return $this->loveTime > 0;
    }

    public function setBaby(bool $value, int $ticks = 24000){
        $this->growTime = $value ? $ticks : 0;
        $this->updateBabyState();
    }

    private function updateBabyState(){
        $baby = $this->growTime > 0;
        $this->setDataFlag(14, 0, $baby); // ageable flags, baby bit
        if($baby !== $this->smallSize){
            $this->smallSize = $baby;
            $scale = $baby ? 0.5 : 2;
            $this->width *= $scale;
            $this->height *= $scale;
            $this->eyeHeight *= $scale;
            $half = $this->width / 2;
            $this->boundingBox->setBounds($this->x - $half, $this->y, $this->z - $half, $this->x + $half, $this->y + $this->height, $this->z + $half);
        }
    }

    protected function initBreeding(){
        if(isset($this->namedtag->InLove)){
            $this->loveTime = (int) $this->namedtag["InLove"];
        }
        if(isset($this->namedtag->BreedCooldown)){
            $this->breedCooldown = (int) $this->namedtag["BreedCooldown"];
        }
        if(isset($this->namedtag->GrowTime)){
            $this->growTime = (int) $this->namedtag["GrowTime"];
        }
        $this->updateBabyState();
    }

    protected function saveBreeding(){
        $this->namedtag->InLove = new IntTag("InLove", $this->loveTime);
        $this->namedtag->BreedCooldown = new IntTag("BreedCooldown", $this->breedCooldown);
        $this->namedtag->GrowTime = new IntTag("GrowTime", $this->growTime);
    }

    /** hearts (7) or smoke (6) above the mob */
    public function sendEntityEvent(int $event){
        foreach($this->getViewers() as $player){
            $pk = new EntityEventPacket();
            $pk->eid = $this->getId();
            $pk->event = $event;
            $player->dataPacket($pk);
        }
    }

    public static function consumeHeld(Player $player){
        if($player->isCreative()){
            return;
        }
        $item = $player->getInventory()->getItemInHand();
        $item->setCount($item->getCount() - 1);
        $player->getInventory()->setItemInHand($item->getCount() > 0 ? $item : Item::get(Item::AIR, 0, 0));
    }

    /** @return bool true if the food was used */
    protected function feedForBreeding(Player $player, Item $item) : bool{
        if(!$this->isBreedFood($item)){
            return false;
        }
        if($this->isBaby()){
            // each feeding takes a tenth off the remaining time
            $this->growTime = max(1, (int) ($this->growTime * 0.9));
        }elseif($this->canBreed() && $this->loveTime <= 0 && $this->breedCooldown <= 0){
            $this->loveTime = 600;
            $this->sendEntityEvent(7);
        }else{
            return false;
        }
        self::consumeHeld($player);
        return true;
    }

    protected function breedTick($tickDiff){
        if($this->growTime > 0){
            $this->growTime = max(0, $this->growTime - $tickDiff);
            if($this->growTime === 0){
                $this->updateBabyState();
            }
        }
        if($this->breedCooldown > 0){
            $this->breedCooldown = max(0, $this->breedCooldown - $tickDiff);
        }
        if($this->loveTime <= 0){
            $this->matingTime = 0;
            return;
        }
        $this->loveTime = max(0, $this->loveTime - $tickDiff);
        if($this->loveTime % 20 < $tickDiff){
            $this->sendEntityEvent(7);
        }

        $mate = $this->findMate();
        if($mate === null || $this->distanceSquared($mate) > ($this->width + 1.2) ** 2){
            $this->matingTime = 0;
            return;
        }
        $this->matingTime += $tickDiff;
        if($this->matingTime >= 50){
            $this->breedWith($mate);
        }
    }

    private function breedWith($mate){
        foreach([$this, $mate] as $parent){
            $parent->loveTime = 0;
            $parent->matingTime = 0;
            $parent->breedCooldown = 6000;
        }
        $baby = PureEntities::create($this->getSaveId(), $this->getPosition());
        if($baby === null){
            return;
        }
        $baby->setBaby(true);
        $this->prepareBaby($baby, $mate);
        $baby->spawnToAll();
        $this->level->spawnXPOrb($this, mt_rand(1, 7));
    }

    /** lets a mob pass colour, owner and so on to its young */
    protected function prepareBaby($baby, $mate){
        $baby->setHealth($baby->getMaxHealth());
    }

    private function findNearest(float $range, callable $filter){
        $best = null;
        $near = $range * $range;
        foreach($this->level->getEntities() as $entity){
            if($entity === $this || $entity->closed || !$entity->isAlive()){
                continue;
            }
            $distance = $this->distanceSquared($entity);
            if($distance <= $near && $filter($entity)){
                $near = $distance;
                $best = $entity;
            }
        }
        return $best;
    }

    protected function findMate(){
        if(!$this->isInLove()){
            return null;
        }
        return $this->findNearest(8, function($e){
            return get_class($e) === get_class($this) && $e->isInLove() && !$e->isBaby();
        });
    }

    /** a nearby player holding this mob's food */
    protected function findTempter(float $range = 8){
        return $this->findNearest($range, function($e){
            return $e instanceof Player && $e->spawned && !$e->isSpectator() && $this->isBreedFood($e->getInventory()->getItemInHand());
        });
    }

    protected function findParent(){
        if(!$this->isBaby()){
            return null;
        }
        return $this->findNearest(16, function($e){
            return get_class($e) === get_class($this) && !$e->isBaby();
        });
    }

}
