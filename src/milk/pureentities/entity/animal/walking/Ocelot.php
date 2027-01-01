<?php

namespace milk\pureentities\entity\animal\walking;

use milk\pureentities\entity\animal\WalkingAnimal;
use milk\pureentities\entity\Pet;
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\item\Item;
use pocketmine\nbt\tag\ByteTag;
use pocketmine\Player;

/**
 * Wild: shy of players, can be tempted with raw fish, stalks and pounces on chickens.
 * Tamed: becomes a cat that follows, sits and breeds. Never takes fall damage.
 */
class Ocelot extends WalkingAnimal{
    use Pet;

    const NETWORK_ID = 22;

    // Ocelot/Cat dimensions (vanilla 0.14.x: width=0.6, length=0.6, height=0.7)
    public $width = 0.6;
    public $length = 0.6;
    public $height = 0.7;

    private $catType = 0;
    private $pace = 1.0;
    private $biteDelay = 0;

    public function getName(){
        return "Ocelot";
    }

    public function getSpeed() : float{
        return $this->pace;
    }

    public function initEntity(){
        parent::initEntity();

        $this->initPet();
        $this->limitHealth(10);
        $this->setCatType(isset($this->namedtag->CatType) ? (int) $this->namedtag["CatType"] : 0);
        $this->updatePetFlags();
    }

    public function saveNBT(){
        parent::saveNBT();
        $this->savePet();
        $this->namedtag->CatType = new ByteTag("CatType", $this->catType);
    }

    public function getCatType() : int{
        return $this->catType;
    }

    /** 0 wild, 1 tuxedo, 2 tabby, 3 siamese */
    public function setCatType(int $type){
        $this->catType = $type;
        $this->setDataProperty(18, self::DATA_TYPE_BYTE, $type);
    }

    protected function onTamed(){
        $this->setCatType(mt_rand(1, 3));
    }

    public function getBreedFoods() : array{
        return [Item::RAW_FISH];
    }

    public function isBreedFood(Item $item) : bool{
        // raw fish and salmon, not clownfish or pufferfish
        return $item->getId() === Item::RAW_FISH && $item->getDamage() <= 1;
    }

    public function canBreed() : bool{
        return $this->isTamed();
    }

    public function onInteract(Player $player, Item $item) : bool{
        if($this->isTamed()){
            return $this->interactTamed($player, $item);
        }
        if($this->isBreedFood($item)){
            $this->tryTame($player);
            return true;
        }
        return false;
    }

    protected function prepareBaby($baby, $mate){
        parent::prepareBaby($baby, $mate);
        $owner = $this->getOwnerPlayer();
        if($owner !== null){
            $baby->tame($owner);
            $baby->setSitting(false);
        }
        $baby->setCatType(mt_rand(0, 1) ? $this->catType : $mate->getCatType());
    }

    public function attack($damage, EntityDamageEvent $source){
        if($source->getCause() === EntityDamageEvent::CAUSE_FALL){
            return;
        }
        parent::attack($damage, $source);
        if(!$source->isCancelled() && $this->isSitting()){
            $this->setSitting(false);
        }
    }

    private function nearestEntity(float $range, callable $filter){
        $best = null;
        $near = $range * $range;
        foreach($this->level->getEntities() as $entity){
            if($entity !== $this && !$entity->closed && $entity->isAlive() && $this->distanceSquared($entity) <= $near && $filter($entity)){
                $near = $this->distanceSquared($entity);
                $best = $entity;
            }
        }
        return $best;
    }

    protected function findGoal(){
        $mate = $this->findMate();
        if($mate !== null){
            $this->pace = 1.0;
            return $mate;
        }
        $tempter = $this->findTempter(10);
        if($tempter !== null && ($this->isTamed() || !$tempter->isSprinting())){
            $this->pace = 0.6; // creeps closer
            return $tempter;
        }
        if($this->isTamed()){
            $this->pace = 1.2;
            $owner = $this->getOwnerPlayer();
            if($owner !== null && !$this->catchUp($owner) && $this->distanceSquared($owner) > 16){
                return $owner;
            }
            return $this->findParent();
        }
        $chicken = $this->nearestEntity(10, function($e){
            return $e instanceof Chicken;
        });
        if($chicken !== null){
            // stalks a little faster than a chicken walks, then rushes
            $this->pace = $this->distanceSquared($chicken) > 9 ? 0.9 : 1.4;
            return $chicken;
        }
        $this->pace = 1.0;
        return $this->findParent();
    }

    /** the player a wild ocelot has to get away from, if any */
    private function findThreat(){
        if($this->isTamed()){
            return null;
        }
        return $this->nearestEntity(10, function($e){
            return $e instanceof Player && $e->spawned && !$e->isSpectator()
                && ($e->isSprinting() || !$this->isBreedFood($e->getInventory()->getItemInHand()));
        });
    }

    protected function getStopDistance(){
        if($this->goal instanceof Player){
            return $this->isTamed() ? 6 : 4;
        }
        return 0.7;
    }

    protected function checkTarget(){
        if($this->isKnockback()){
            return;
        }
        $threat = $this->findThreat();
        if($threat !== null){
            $this->goal = null;
            $this->pace = 1.6;
            if($this->moveTime <= 0 || $this->baseTarget === null || $this->baseTarget instanceof Player){
                $this->baseTarget = $this->escapePoint($threat);
                $this->moveTime = 10;
                $this->stayTime = 0;
            }
            return;
        }
        parent::checkTarget();
    }

    public function updateMove($tickDiff){
        if($this->shouldStaySitting()){
            $this->sitMove($tickDiff);
            return null;
        }
        $target = parent::updateMove($tickDiff);

        $this->biteDelay -= $tickDiff;
        if($this->goal instanceof Chicken && $this->goal->isAlive() && !$this->goal->closed){
            $distance = $this->distanceSquared($this->goal);
            if($this->onGround && !$this->jumping && $distance > 2 && $distance <= 9){
                $this->jumping = true; // pounce
                $this->motionY = 0.45;
            }
            if($this->biteDelay <= 0 && $this->inReach($this->goal, 0.5)){
                $this->biteDelay = 20;
                $ev = new EntityDamageByEntityEvent($this, $this->goal, EntityDamageEvent::CAUSE_ENTITY_ATTACK, 3);
                $this->playAttackAnimation();
                $this->goal->attack($ev->getFinalDamage(), $ev);
            }
        }
        return $target;
    }

    public function getDrops(){
        return [];
    }

}
