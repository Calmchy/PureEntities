<?php

namespace milk\pureentities\entity\monster\walking;

use milk\pureentities\entity\monster\WalkingMonster;
use pocketmine\entity\Entity;
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\item\Item;
use pocketmine\math\Vector3;
use pocketmine\entity\Creature;
use pocketmine\Player;

class IronGolem extends WalkingMonster{
    const NETWORK_ID = 20;

    // Iron Golem dimensions (vanilla: ~1.4 wide, 2.7-2.9 tall)
    public $width = 1.4;
    public $length = 1.4;
    public $height = 2.7;

    /** Owner UUID for player-created golems (stored in NBT) */
    private $owner = null;

    public function getSpeed() : float{
        // Speed boost when chasing hostile mobs
        if($this->baseTarget instanceof \milk\pureentities\entity\monster\Monster && !$this->baseTarget->isFriendly()){
            return 1.0; // faster when attacking
        }
        return 0.6;
    }

    public function initEntity(){
        $this->setMaxHealth(100);
        parent::initEntity();

        $this->setFriendly(true);
        $this->setDamage([0, 21, 21, 21]);
        $this->setMinDamage([0, 7, 7, 7]);

        // Load owner from NBT
        if(isset($this->namedtag->Owner)){
            $this->owner = (string) $this->namedtag["Owner"];
        }
    }

    public function saveNBT(){
        parent::saveNBT();
        if($this->owner !== null){
            $this->namedtag->Owner = new \pocketmine\nbt\tag\StringTag("Owner", $this->owner);
        }
    }

    /** Set the owner (player who created this golem) */
    public function setOwner(Player $player){
        $this->owner = $player->getName();
    }

    /** Check if this golem was created by the given player */
    public function isOwnedBy(Player $player) : bool{
        return $this->owner !== null && strcasecmp($this->owner, $player->getName()) === 0;
    }

    public function attack($damage, EntityDamageEvent $source){
        if($this->attackTime > 0) return;

        if($source->isCancelled()){
            return;
        }

        $cause = $source->getCause();
        $damager = $source instanceof EntityDamageByEntityEvent ? $source->getDamager() : null;

        // Iron Golems are immune to knockback from entity attacks and projectiles
        // BUT they still take damage
        if($damager !== null && ($cause === EntityDamageEvent::CAUSE_ENTITY_ATTACK || $cause === EntityDamageEvent::CAUSE_PROJECTILE)){
            // Creative players can still damage, but golem won't retaliate
            $isCreative = $damager instanceof Player && $damager->isCreative();

            // Apply damage FIRST (parent checks attackTime at start, so must call before setting it)
            parent::attack($damage, $source);

            // Set attackTime AFTER damage is applied (for retarget cooldown)
            $this->attackTime = 10;

            // Retarget logic:
            // - Natural golems (no owner): retarget to any attacker (except creative)
            // - Player-created golems: retarget to attackers EXCEPT their owner (and creative)
            $shouldRetarget = true;
            if($damager instanceof Player){
                if($this->isOwnedBy($damager)){
                    $shouldRetarget = false; // Owner can damage but golem won't retaliate
                }
                if($damager->isCreative()){
                    $shouldRetarget = false; // Creative players don't trigger retaliation
                }
            }

            if($shouldRetarget){
                $this->baseTarget = $damager;
                $this->moveTime = 100;
                $this->stayTime = 0;
            }
            return;
        }

        // Apply normal knockback for other damage types (fall, fire, etc.)
        parent::attack($damage, $source);

        if($damager !== null){
            $this->knockbackTime = $this->attackTime;
            $this->stayTime = 0;
            $this->moveTime = 0;

            $motion = (new Vector3($this->x - $damager->x, $this->y - $damager->y, $this->z - $damager->z))->normalize();
            $this->motionX = $motion->x * 0.19;
            $this->motionZ = $motion->z * 0.19;
            $this->motionY = 0.6;
        }
    }

    protected function floats() : bool{
        return false;
    }

    protected function avoidsWater() : bool{
        return true;
    }

    public function getName(){
        return "IronGolem";
    }

    public function attackEntity(Entity $target){
        // Don't attack dead targets (fixes animation stuck after target dies)
        if(!$target->isAlive()){
            return;
        }
        // Don't attack creative players
        if($target instanceof Player && $target->isCreative()){
            return;
        }
        // Don't attack our owner
        if($target instanceof Player && $this->isOwnedBy($target)){
            return;
        }
        if($this->attackDelay > 10 && $this->inReach($target, 1.0)){
            $this->attackDelay = 0;

            $ev = new EntityDamageByEntityEvent($this, $target, EntityDamageEvent::CAUSE_ENTITY_ATTACK, $this->getDamage());
            $this->playAttackAnimation();
            $target->attack($ev->getFinalDamage(), $ev);
            $target->setMotion(new Vector3(0, 0.7, 0));
        }
    }

    public function targetOption(Creature $creature, float $distance) : bool{
        // Player-created golems are friendly to everyone (including players)
        if($this->owner !== null){
            return false;
        }

        // Naturally spawned golems: only target players who attacked them first
        // (handled in attack() via retarget logic)
        // They target hostile mobs (not creepers, not tamed wolves, not friendly)
        if($creature instanceof \milk\pureentities\entity\monster\walking\Creeper){
            return false;
        }
        if($creature instanceof Player){
            // Naturally spawned golems don't target players unless attacked first
            return false;
        }
        // Target hostile monsters, but NOT tamed wolves (they're allied)
        if($creature instanceof \milk\pureentities\entity\monster\walking\Wolf && $creature->isTamed()){
            return false;
        }
        return $creature instanceof \milk\pureentities\entity\monster\Monster && !$creature->isFriendly() && $creature->isAlive() && $distance <= 100;
    }

    public function getDrops(){
        if($this->lastDamageCause instanceof EntityDamageByEntityEvent){
            $drops = [];
            // 3-5 iron ingots
            $drops[] = Item::get(Item::IRON_INGOT, 0, mt_rand(3, 5));
            // 0-2 poppies (red flowers)
            if(mt_rand(0, 1) === 0){
                $drops[] = Item::get(Item::RED_FLOWER, 0, mt_rand(0, 2));
            }
            return $drops;
        }
        return [];
    }

}
