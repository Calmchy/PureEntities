<?php

namespace milk\pureentities\entity\monster\walking;

use milk\pureentities\entity\Breedable;
use milk\pureentities\entity\Pet;
use milk\pureentities\entity\monster\WalkingMonster;
use pocketmine\entity\Creature;
use pocketmine\entity\Entity;
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\item\Item;
use pocketmine\nbt\tag\IntTag;
use pocketmine\Player;

class Wolf extends WalkingMonster{
    use Breedable;
    use Pet;

    const NETWORK_ID = 14;

    private $angry = 0;
    /** what a tamed wolf is fighting for its owner */
    private $enemy = null;
    /** mate, food, parent or owner being walked towards */
    private $goal = null;

    public $width = 0.72;
    public $height = 0.9;

    public function getSpeed() : float{
        return 1.2;
    }

    public function initEntity(){
        parent::initEntity();

        if(isset($this->namedtag->Angry)){
            $this->angry = (int) $this->namedtag["Angry"];
        }

        $this->initPet();
        $this->initBreeding();
        $this->applyStats();
        $this->fireProof = true;
        $this->updatePetFlags();
    }

    private function applyStats(){
        $max = $this->isTamed() ? 20 : 8;
        $this->setMaxHealth($max);
        if($this->getHealth() > $max){
            $this->setHealth($max);
        }
        $this->setDamage($this->isTamed() ? [4, 4, 4, 6] : [0, 3, 4, 6]);
    }

    public function saveNBT(){
        parent::saveNBT();
        $this->namedtag->Angry = new IntTag("Angry", $this->angry);
        $this->savePet();
        $this->saveBreeding();
    }

    public function getName(){
        return "Wolf";
    }

    public function isAngry() : bool{
        return $this->angry > 0;
    }

    protected function isAngryPet() : bool{
        return $this->isAngry();
    }

    public function setAngry(int $val){
        $this->angry = $val;
        $this->updatePetFlags();
    }

    protected function onTamed(){
        $this->angry = 0;
        $this->applyStats();
        $this->setHealth(20);
    }

    public function getBreedFoods() : array{
        return [
            Item::RAW_BEEF, Item::STEAK, Item::RAW_PORKCHOP, Item::COOKED_PORKCHOP,
            Item::RAW_CHICKEN, Item::COOKED_CHICKEN, Item::RAW_RABBIT, Item::COOKED_RABBIT, Item::ROTTEN_FLESH
        ];
    }

    public function canBreed() : bool{
        return $this->isTamed();
    }

    public function onInteract(Player $player, Item $item) : bool{
        if($this->isTamed()){
            return $this->interactTamed($player, $item);
        }
        if($item->getId() === Item::BONE && !$this->isAngry()){
            $this->tryTame($player);
            return true;
        }
        return false;
    }

    protected function prepareBaby($baby, $mate){
        $owner = $this->getOwnerPlayer();
        if($owner !== null){
            $baby->tame($owner);
            $baby->setSitting(false);
        }else{
            $baby->setHealth($baby->getMaxHealth());
        }
    }

    /** the owner was attacked, or attacked something */
    public function setEnemy(Creature $enemy){
        if($this->isSitting() || $this->isBaby() || $enemy === $this || $enemy instanceof Creeper){
            return;
        }
        if($enemy instanceof Player && $this->isOwner($enemy)){
            return;
        }
        if($enemy instanceof Wolf && $enemy->isTamed() && $enemy->getOwnerName() === $this->getOwnerName()){
            return;
        }
        $this->enemy = $enemy;
        $this->moveTime = 0;
    }

    public function attack($damage, EntityDamageEvent $source){
        parent::attack($damage, $source);

        if($source->isCancelled() || !($source instanceof EntityDamageByEntityEvent)){
            return;
        }
        if($this->isTamed()){
            if($this->isSitting()){
                $this->setSitting(false);
            }
        }else{
            $this->setAngry(1000);
        }
    }

    public function targetOption(Creature $creature, float $distance) : bool{
        if($creature instanceof IronGolem || $creature instanceof SnowGolem){
            return false;
        }
        if($creature instanceof Skeleton){
            // wolves hunt skeletons on sight, calm or angry, up to 16 blocks away
            return $creature->isAlive() && !$creature->closed && $distance <= 256;
        }
        if($this->isTamed()){
            return $creature === $this->enemy && $creature->isAlive() && !$creature->closed && $distance <= 1024;
        }
        return $this->isAngry() && parent::targetOption($creature, $distance);
    }

    protected function isPrey(Creature $creature) : bool{
        return $creature instanceof Skeleton || $creature === $this->enemy;
    }

    protected function getStopDistance(){
        if($this->goal !== null && $this->baseTarget === $this->goal){
            return $this->goal instanceof Player ? 6 : 0.7;
        }
        return 0.7;
    }

    private function findGoal(){
        if($this->isTamed()){
            if($this->enemy !== null){
                if($this->enemy->closed || !$this->enemy->isAlive() || $this->enemy->getLevel() !== $this->level){
                    $this->enemy = null;
                }else{
                    return $this->enemy;
                }
            }
            $goal = $this->findMate() ?? $this->findTempter();
            if($goal !== null){
                return $goal;
            }
            $owner = $this->getOwnerPlayer();
            if($owner !== null && !$this->catchUp($owner) && $this->distanceSquared($owner) > 16){
                return $owner;
            }
            return $this->findParent();
        }
        if($this->isAngry()){
            return null;
        }
        // a wild wolf watches whoever holds a bone
        foreach($this->level->getPlayers() as $player){
            if($player->spawned && $player->getInventory()->getItemInHand()->getId() === Item::BONE && $this->distanceSquared($player) <= 64){
                return $player;
            }
        }
        return $this->findParent();
    }

    protected function checkTarget(){
        if($this->isKnockback()){
            return;
        }
        $goal = $this->findGoal();
        if($goal !== null){
            $this->goal = $this->baseTarget = $goal;
            $this->moveTime = 100;
            return;
        }
        if($this->goal !== null){
            $this->goal = $this->baseTarget = null;
            $this->moveTime = 0;
        }
        parent::checkTarget();
    }

    public function updateMove($tickDiff){
        if($this->shouldStaySitting()){
            $this->sitMove($tickDiff);
            return null;
        }
        return parent::updateMove($tickDiff);
    }

    protected function despawnsInPeaceful() : bool{
        return false;
    }

    public function entityBaseTick($tickDiff = 1, $EnchantL = 0){
        $hasUpdate = parent::entityBaseTick($tickDiff, $EnchantL);
        $this->breedTick($tickDiff);
        return $hasUpdate;
    }

    public function attackEntity(Entity $player){
        // the same target can also be a mate or the owner being followed
        if($player instanceof Creature && $this->targetOption($player, $this->distanceSquared($player))
            && $this->attackDelay > 10 && $this->inReach($player, 0.6)){
            $this->attackDelay = 0;

            $ev = new EntityDamageByEntityEvent($this, $player, EntityDamageEvent::CAUSE_ENTITY_ATTACK, $this->getDamage());
            $this->playAttackAnimation();
            $player->attack($ev->getFinalDamage(), $ev);
        }
    }

    public function getDrops(){
        return [];
    }

}
