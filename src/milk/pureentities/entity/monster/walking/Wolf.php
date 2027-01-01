<?php

namespace milk\pureentities\entity\monster\walking;

use milk\pureentities\entity\Breedable;
use milk\pureentities\entity\animal\walking\Sheep;
use milk\pureentities\entity\Pet;
use milk\pureentities\entity\monster\WalkingMonster;
use pocketmine\entity\Creature;
use pocketmine\entity\Entity;
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\event\entity\EntityRegainHealthEvent;
use pocketmine\item\Item;
use pocketmine\level\particle\SplashParticle;
use pocketmine\level\particle\WaterDripParticle;
use pocketmine\network\protocol\EntityEventPacket;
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
    /** red eyes: true while attacking something */
    private $fighting = false;
    /** ticks until a wild wolf is hungry again */
    private $huntDelay = 0;

    /** ticks out of the water before a wet wolf starts shaking */
    const SHAKE_DELAY = 20;
    /** ticks the shake lasts */
    const SHAKE_LENGTH = 40;

    private $wet = false;
    private $dryDelay = 0;
    private $shakeTime = 0;
    private $rainCheck = 0;
    private $inRain = false;

    // Wolf dimensions (vanilla 0.14.x: width=0.6, length=0.6, height=1.8)
    public $width = 0.6;
    public $length = 0.6;
    public $height = 1.8;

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
        return !$this->isTamed() && ($this->fighting || $this->isAngry());
    }

    public function setAngry(int $val){
        $this->angry = $val;
        $this->updatePetFlags();
    }

    public function isShaking() : bool{
        return $this->shakeTime > 0;
    }

    /** soak in water or rain, then shake dry once out of it */
    private function wetTick($tickDiff){
        $this->rainCheck -= $tickDiff;
        if($this->rainCheck <= 0){
            $this->rainCheck = 10;
            $this->inRain = $this->isRainedOn();
        }

        if($this->inWater() || $this->inRain){
            $this->wet = true;
            $this->shakeTime = 0;
            $this->dryDelay = self::SHAKE_DELAY;
            if(mt_rand(1, 4) === 1){
                $this->level->addParticle(new WaterDripParticle($this->add(
                    mt_rand(-3, 3) / 10, $this->height, mt_rand(-3, 3) / 10
                )));
            }
            return;
        }

        if($this->shakeTime > 0){
            $this->shakeTime -= $tickDiff;
            for($i = 0; $i < 6; $i++){
                $this->level->addParticle(new SplashParticle($this->add(
                    mt_rand(-6, 6) / 10, $this->height * mt_rand(5, 12) / 10, mt_rand(-6, 6) / 10
                )));
            }
            return;
        }

        // wait until it stands on the ground and is not busy fighting
        if($this->wet && $this->onGround && !$this->fighting){
            $this->dryDelay -= $tickDiff;
            if($this->dryDelay <= 0){
                $this->startShake();
            }
        }
    }

    /** the client plays the shake animation itself */
    public function startShake(){
        $this->wet = false;
        $this->shakeTime = self::SHAKE_LENGTH;
        $this->sendEntityEvent(EntityEventPacket::SHAKE_WET);
    }

    private function isRainedOn() : bool{
        if(!method_exists($this->level, "getWeather")){
            return false;
        }
        $weather = $this->level->getWeather();
        return ($weather->isRainy() || $weather->isRainyThunder()) && $this->seesSky();
    }

    /** a packmate was hurt: go after whoever did it */
    public function joinPack(Creature $enemy){
        if($this->isTamed() || $this->isBaby() || !$this->isAlive() || $enemy === $this){
            return;
        }
        if($enemy instanceof Player && !$enemy->isSurvival()){
            return;
        }
        $this->enemy = $enemy;
        $this->moveTime = 0;
        $this->setAngry(1000);
    }

    /** the fight is over */
    private function calmDown(){
        $this->enemy = null;
        $this->goal = $this->baseTarget = null;
        $this->moveTime = 0;
        $this->setAngry(0);
    }

    protected function onTamed(){
        $this->enemy = null;
        $this->fighting = false;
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
            return;
        }

        $attacker = $source->getDamager();
        if(!($attacker instanceof Creature)){
            return;
        }
        // this wolf and every wild wolf within 16 blocks
        foreach($this->level->getEntities() as $entity){
            if($entity instanceof Wolf && $this->distanceSquared($entity) <= 256){
                $entity->joinPack($attacker);
            }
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
        if($this->isBaby() || !$creature->isAlive() || $creature->closed){
            return false;
        }
        if($creature === $this->enemy){
            return $distance <= 1024 && (!($creature instanceof Player) || $creature->isSurvival());
        }
        // wild wolves hunt sheep when hungry
        return $creature instanceof Sheep && $this->enemy === null && $this->huntDelay <= 0 && $distance <= 100;
    }

    protected function isPrey(Creature $creature) : bool{
        return $creature instanceof Skeleton || $creature === $this->enemy || ($creature instanceof Sheep && !$this->isTamed());
    }

    protected function getStopDistance(){
        if($this->goal !== null && $this->goal !== $this->enemy && $this->baseTarget === $this->goal){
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
        if($this->enemy !== null){
            if($this->enemy->getLevel() === $this->level && $this->targetOption($this->enemy, $this->distanceSquared($this->enemy))){
                return $this->enemy;
            }
            $this->calmDown(); // it died, got away or changed game mode
        }elseif($this->isAngry()){
            $this->setAngry(0); // nobody left to be angry at, e.g. after a restart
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
        // stand still while shaking, unless hit or back in the water
        if($this->isShaking() && !$this->isKnockback() && !$this->inWater()){
            $this->sitMove($tickDiff);
            return null;
        }
        $target = parent::updateMove($tickDiff);

        $fighting = !$this->isTamed() && $target instanceof Creature && $this->targetOption($target, $this->distanceSquared($target));
        if($fighting !== $this->fighting){
            $this->fighting = $fighting;
            $this->updatePetFlags();
        }
        return $target;
    }

    protected function despawnsInPeaceful() : bool{
        return false;
    }

    public function entityBaseTick($tickDiff = 1, $EnchantL = 0){
        $hasUpdate = parent::entityBaseTick($tickDiff, $EnchantL);
        $this->breedTick($tickDiff);
        $this->wetTick($tickDiff);
        if($this->huntDelay > 0){
            $this->huntDelay -= $tickDiff;
        }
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

            // eat the sheep: heal, then leave the flock alone for a minute
            if($player instanceof Sheep && !$player->isAlive()){
                $this->huntDelay = 1200;
                $this->heal(4, new EntityRegainHealthEvent($this, 4, EntityRegainHealthEvent::CAUSE_EATING));
            }
        }
    }

    public function getDrops(){
        return [];
    }

}
