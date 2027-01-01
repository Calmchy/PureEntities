<?php

namespace milk\pureentities\entity\monster\walking;

use milk\pureentities\entity\monster\WalkingMonster;
use milk\pureentities\entity\animal\walking\Ocelot;
use pocketmine\entity\Creature;
use pocketmine\entity\Entity;
use pocketmine\entity\Explosive;
use pocketmine\event\entity\ExplosionPrimeEvent;
use pocketmine\level\Explosion;
use pocketmine\level\particle\HugeExplodeParticle;
use pocketmine\level\particle\LargeExplodeParticle;
use pocketmine\level\sound\ExplodeSound;
use pocketmine\level\sound\TNTPrimeSound;
use pocketmine\math\Vector2;
use pocketmine\math\Vector3;
use pocketmine\nbt\tag\ByteTag;
use pocketmine\Player;
use pocketmine\nbt\tag\IntTag;
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\item\Item;

class Creeper extends WalkingMonster implements Explosive{
    const NETWORK_ID = 33;
    // creeper metadata ids, same as pocketmine\entity\Creeper in Genisys 0.14
    const DATA_SWELL_DIRECTION = 16;
    const DATA_SWELL = 17;
    const DATA_SWELL_OLD = 18;
    const DATA_POWERED = 19;

    /** squared distance to the target at which the fuse lights (3 blocks) */
    const IGNITE_DISTANCE = 9;
    /** squared distance at which a lit fuse starts to die down (7 blocks) */
    const CANCEL_DISTANCE = 49;
    /** ticks from lighting to the explosion */
    const FUSE_TIME = 30;

    public $width = 0.6;
    public $length = 0.6;
    public $height = 1.8;

    private $bombTime = 0;
    /** true while the fuse counts up */
    private $swelling = false;
    /** lit with flint and steel: cannot be defused */
    private $ignited = false;

    public function getSpeed() : float{
        return 0.9;
    }

    public function initEntity(){
        parent::initEntity();

        // $this->namedtag["x"] reads the value; $this->namedtag->x is the tag object, which is always true
        if(isset($this->namedtag->IsPowered)){
            $this->setDataProperty(self::DATA_POWERED, self::DATA_TYPE_BYTE, $this->namedtag["IsPowered"] ? 1 : 0);
        }elseif(isset($this->namedtag->powered)){
            $this->setDataProperty(self::DATA_POWERED, self::DATA_TYPE_BYTE, $this->namedtag["powered"] ? 1 : 0);
        }

        if(isset($this->namedtag->Ignited)){
            $this->ignited = (bool) $this->namedtag["Ignited"];
        }
        if(isset($this->namedtag->BombTime)){
            $this->bombTime = (int) $this->namedtag["BombTime"];
        }
    }

    public function isPowered(){
        return $this->getDataProperty(self::DATA_POWERED) == 1;
    }

    public function setPowered($value = true){
        $this->namedtag->powered = new ByteTag("powered", $value ? 1 : 0);
        $this->setDataProperty(self::DATA_POWERED, self::DATA_TYPE_BYTE, $value ? 1 : 0);
    }

    public function saveNBT(){
        parent::saveNBT();
        $this->namedtag->BombTime = new IntTag("BombTime", $this->bombTime);
        $this->namedtag->Ignited = new ByteTag("Ignited", $this->ignited ? 1 : 0);
    }

    public function getName(){
        return "Creeper";
    }

    // as in Minecraft, creepers only go after players (not villagers or NPCs)
    public function targetOption(\pocketmine\entity\Creature $creature, float $distance) : bool{
        return $creature instanceof \pocketmine\Player && parent::targetOption($creature, $distance);
    }

    private function findCat(){
        foreach($this->level->getEntities() as $entity){
            if($entity instanceof Ocelot && $entity->isAlive() && !$entity->closed && $this->distanceSquared($entity) <= 36){
                return $entity;
            }
        }
        return null;
    }

    // creepers run from ocelots and cats
    protected function checkTarget(){
        $cat = $this->findCat();
        if($cat !== null){
            $this->moveTime = 20;
            $this->baseTarget = $this->escapePoint($cat);
            return;
        }
        parent::checkTarget();
    }

    public function isFuseLit() : bool{
        return $this->ignited || $this->bombTime > 0;
    }

    public function onInteract(Player $player, Item $item) : bool{
        if($item->getId() !== Item::FLINT_STEEL || $this->ignited){
            return false;
        }
        $this->ignited = true;
        if($player->isSurvival()){
            $item->setDamage($item->getDamage() + 1);
            if($item->getDamage() >= 65){
                $item = Item::get(Item::AIR, 0, 0);
            }
            $player->getInventory()->setItemInHand($item);
        }
        return true;
    }

    /** true if the fuse should count up this tick */
    private function shouldSwell() : bool{
        if($this->ignited){
            return true;
        }
        $target = $this->baseTarget;
        if(!($target instanceof Creature) || $target->closed){
            return false;
        }
        $distance = $this->distanceSquared($target);
        if($this->swelling ? $distance >= self::CANCEL_DISTANCE : $distance > self::IGNITE_DISTANCE){
            return false;
        }
        // Swell for players (normal targeting) OR for retaliating against Snow/Iron Golems
        $isValidTarget = $this->targetOption($target, $distance);
        if(!$isValidTarget){
            // Check if we're retaliating against a golem that attacked us
            $isRetaliating = ($target instanceof \milk\pureentities\entity\monster\walking\SnowGolem || $target instanceof \milk\pureentities\entity\monster\walking\IronGolem);
            if(!$isRetaliating){
                return false;
            }
        }
        return $this->canSee($target) && $this->findCat() === null;
    }

    /** counts the fuse up or down; returns false once the creeper has exploded */
    private function updateFuse($tickDiff) : bool{
        $swelling = $this->shouldSwell();
        if($swelling && !$this->swelling){
            $this->level->addSound(new TNTPrimeSound($this));
        }
        $this->swelling = $swelling;

        $old = $this->bombTime;
        $this->bombTime = $swelling ? $old + $tickDiff : max(0, $old - $tickDiff);

        // DISABLED: Swell metadata (DATA_SWELL, DATA_SWELL_OLD, DATA_SWELL_DIRECTION) crashes 0.14.x client
        // The fuse still works internally - creeper will explode after FUSE_TIME ticks
        // $this->setDataProperty(self::DATA_SWELL_DIRECTION, self::DATA_TYPE_BYTE, $swelling ? 1 : -1);
        // $this->setDataProperty(self::DATA_SWELL_OLD, self::DATA_TYPE_INT, $old);
        // $this->setDataProperty(self::DATA_SWELL, self::DATA_TYPE_INT, $this->bombTime);

        if($this->bombTime >= self::FUSE_TIME){
            $this->explode();
            if($this->closed){
                return false;
            }
            // a plugin cancelled the explosion
            $this->bombTime = 0;
            $this->swelling = $this->ignited = false;
        }
        return true;
    }

    /** central blast, minimal particles for 0.14.x compatibility */
    private function blastEffect(){
        $center = new Vector3($this->x, $this->y + 0.9, $this->z);
        // Single basic explosion particle - 0.14.x only supports basic particles
        $this->level->addParticle(new \pocketmine\level\particle\ExplodeParticle($center));
        $this->level->addSound(new ExplodeSound($center));
    }

    public function explode(){
        $this->server->getPluginManager()->callEvent($ev = new ExplosionPrimeEvent($this, $this->isPowered() ? 5.6 : 2.8, true));

        if(!$ev->isCancelled()){
            $explosion = new Explosion($this, $ev->getForce(), $this);
            // water shields the blocks, entities are still hurt
            if($ev->isBlockBreaking() && !$this->isWaterAt($this->y + 0.05)){
                $explosion->explodeA();
            }
            if($explosion->explodeB()){
                $this->blastEffect();
            }
            $this->close();
        }
    }

    public function onUpdate($currentTick){
        if($this->server->getDifficulty() < 1){
            $this->close();
            return false;
        }

        if(!$this->isAlive()){
            if(++$this->deadTicks >= 23){
                $this->close();
                return false;
            }
            return true;
        }

        $tickDiff = $currentTick - $this->lastUpdate;
        $this->lastUpdate = $currentTick;
        $this->entityBaseTick($tickDiff);

        // the target is frozen while the fuse is lit, so nothing restarts the chase
        if($this->isMovement() && !$this->isFuseLit()){
            $this->checkTarget();
        }

        if(!$this->updateFuse($tickDiff)){
            return false;
        }

        if(!$this->isMovement()){
            return true;
        }

        if($this->isKnockback()){
            $drag = $this->inLiquid ? self::WATER_DRAG : 1;
            $this->move($this->motionX * $drag * $tickDiff, $this->motionY * $drag, $this->motionZ * $drag * $tickDiff);
            $this->motionY -= 0.15 * $tickDiff;
            if($this->inLiquid){
                $this->motionY = max($this->motionY, -self::WATER_MAX_SPEED);
            }
            $this->updateMovement();
            return true;
        }

        $lit = $this->isFuseLit();
        if($lit){
            // stand still and swell; gravity and water bobbing still apply below
            $this->motionX = $this->motionZ = 0;
            // DON'T clear baseTarget - needed for shouldSwell() to continue fuse countdown
            // $this->baseTarget = null;
        }

        $target = $this->baseTarget;
        if($target instanceof Vector3 && !$lit){
            $x = $target->x - $this->x;
            $y = $target->y - $this->y;
            $z = $target->z - $this->z;
            $diff = abs($x) + abs($z) ?: 1;

            if(!($target instanceof Creature) && $x * $x + $z * $z <= 1){
                $this->moveTime = 0;
            }
            $this->motionX = $this->getSpeed() * 0.15 * ($x / $diff);
            $this->motionZ = $this->getSpeed() * 0.15 * ($z / $diff);
            $this->yaw = rad2deg(-atan2($x / $diff, $z / $diff));
            $this->pitch = $y == 0 ? 0 : rad2deg(-atan2($y, sqrt($x * $x + $z * $z)));
        }

        $dx = $this->motionX * $tickDiff;
        $dz = $this->motionZ * $tickDiff;
        if($this->inLiquid){
            $dx *= self::WATER_DRAG;
            $dz *= self::WATER_DRAG;
        }
        $isJump = $this->checkJump($dx, $dz);
        if($this->stayTime > 0){
            $this->stayTime -= $tickDiff;
            $this->move(0, $this->motionY * $tickDiff, 0);
        }else{
            $be = new Vector2($this->x + $dx, $this->z + $dz);
            $this->move($dx, $this->motionY * $tickDiff, $dz);
            $af = new Vector2($this->x, $this->z);

            if(($be->x != $af->x || $be->y != $af->y) && (!$isJump || ($this->inLiquid && !$this->jumping))){
                $this->moveTime -= 90 * $tickDiff;
            }
        }

        if(!$isJump){
            if($this->inLiquid){
                $this->motionY = $this->waterMotionY();
            }else{
                // on ground keep a small downward push, otherwise fall faster each tick
                $this->motionY = $this->onGround ? -0.08 : max($this->motionY - 0.08, -0.6);
            }
        }
        $this->updateMovement();
        return true;
    }

    public function updateMove($tickDiff){
        return null;
    }

    public function attackEntity(Entity $player){

    }

    public function attack($damage, EntityDamageEvent $source){
        parent::attack($damage, $source);

        // Retaliate against Snow Golems and Iron Golems that attack us
        if(!$source->isCancelled() && $source instanceof EntityDamageByEntityEvent){
            $damager = $source->getDamager();
            if(($damager instanceof \milk\pureentities\entity\monster\walking\SnowGolem || $damager instanceof \milk\pureentities\entity\monster\walking\IronGolem) && $damager->isAlive()){
                $this->baseTarget = $damager;
                $this->moveTime = 100;
                $this->stayTime = 0;
            }
        }
    }

    public function getDrops(){
        if($this->lastDamageCause instanceof EntityDamageByEntityEvent){
            $count = mt_rand(0, 2);
            return $count > 0 ? [Item::get(Item::GUNPOWDER, 0, $count)] : [];
        }
        return [];
    }

}
