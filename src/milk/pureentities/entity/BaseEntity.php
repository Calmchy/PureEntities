<?php

namespace milk\pureentities\entity;

use milk\pureentities\entity\monster\flying\Blaze;
use milk\pureentities\entity\monster\Monster;
use milk\pureentities\entity\animal\walking\Villager;
use milk\pureentities\entity\monster\walking\IronGolem;
use milk\pureentities\entity\monster\walking\SnowGolem;
use milk\pureentities\entity\monster\walking\Zombie;
use milk\pureentities\entity\monster\walking\ZombieVillager;
use pocketmine\entity\Creature;
use pocketmine\entity\Entity;
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\event\Timings;
use pocketmine\item\Item;
use pocketmine\level\Level;
use pocketmine\level\sound\LaunchSound;
use pocketmine\math\Math;
use pocketmine\math\Vector3;
use pocketmine\nbt\tag\ByteTag;
use pocketmine\network\protocol\AddEntityPacket;
use pocketmine\Player;

/**
 * Base class of every mob in this plugin.
 * The server has no mob AI of its own here: movement and attacks are all run by the plugin.
 * Packets sent with $player->dataPacket() are translated by the server for 0.14 clients.
 */
abstract class BaseEntity extends Creature{

    protected $stayTime = 0;
    protected $moveTime = 0;

    /** @var Vector3|Entity */
    protected $baseTarget = null;

    private $knockbackTime = 0;
    private $movement = true;
    private $friendly = false;
    private $wallcheck = true;

    public function __destruct(){}

    public abstract function updateMove($tickDiff);

    public function getSaveId(){
        $class = new \ReflectionClass(get_class($this));
        return $class->getShortName();
    }

    public function isMovement() : bool{
        return $this->movement;
    }

    public function isFriendly() : bool{
        return $this->friendly;
    }

    public function isKnockback() : bool{
        return $this->knockbackTime > 0;
    }

    /** drop what is left of a hit's knockback */
    protected function clearKnockback(){
        $this->knockbackTime = 0;
    }

    public function isWallCheck() : bool{
        return $this->wallcheck;
    }

    public function setMovement(bool $value){
        $this->movement = $value;
    }

    public function setFriendly(bool $bool){
        $this->friendly = $bool;
    }

    public function setWallCheck(bool $value){
        $this->wallcheck = $value;
    }

    public function getSpeed() : float{
        return 1;
    }

    /** a player right-clicked this mob; return true if something happened */
    public function onInteract(Player $player, Item $item) : bool{
        return false;
    }

    public function initEntity(){
        parent::initEntity();

        if(isset($this->namedtag->Movement)){
            $this->setMovement($this->namedtag["Movement"]);
        }

        if(isset($this->namedtag->WallCheck)){
            $this->setWallCheck($this->namedtag["WallCheck"]);
        }
        // DATA_NO_AI defaults to 0 in parent; we HAVE custom AI, so don't set to 1
    }

    public function saveNBT(){
        parent::saveNBT();
        $this->namedtag->Movement = new ByteTag("Movement", $this->isMovement());
        $this->namedtag->WallCheck = new ByteTag("WallCheck", $this->isWallCheck());
    }

    public function spawnTo(Player $player){
        if(
            !isset($this->hasSpawned[$player->getLoaderId()])
            && isset($player->usedChunks[Level::chunkHash($this->chunk->getX(), $this->chunk->getZ())])
        ){
            $pk = new AddEntityPacket();
            $pk->eid = $this->getID();
            $pk->type = static::NETWORK_ID;
            $pk->x = $this->x;
            $pk->y = $this->y;
            $pk->z = $this->z;
            $pk->speedX = 0;
            $pk->speedY = 0;
            $pk->speedZ = 0;
            $pk->yaw = $this->yaw;
            $pk->pitch = $this->pitch;
            $pk->metadata = $this->dataProperties;
            $player->dataPacket($pk);

            $this->hasSpawned[$player->getLoaderId()] = $player;
        }
    }

    /**
     * The sound the server itself plays when a player releases a bow or throws something.
     * Sent from head height to everyone who has this part of the world loaded.
     */
    public function playShootSound(){
        $this->level->addSound(new LaunchSound(new Vector3($this->x, $this->y + $this->height * 0.85, $this->z)));
    }

    public function playAttackAnimation(){
        foreach($this->getViewers() as $player){
            $pk = new \pocketmine\network\protocol\EntityEventPacket();
            $pk->eid = $this->getId();
            $pk->event = 4;
            $player->dataPacket($pk);
        }
    }

    public function updateMovement(){
        if(
            $this->lastX !== $this->x
            || $this->lastY !== $this->y
            || $this->lastZ !== $this->z
            || $this->lastYaw !== $this->yaw
            || $this->lastPitch !== $this->pitch
        ){
            $this->lastX = $this->x;
            $this->lastY = $this->y;
            $this->lastZ = $this->z;
            $this->lastYaw = $this->yaw;
            $this->lastPitch = $this->pitch;
        }
        $this->level->addEntityMovement($this->chunk->getX(), $this->chunk->getZ(), $this->id, $this->x, $this->y, $this->z, $this->yaw, $this->pitch);
    }

    public function isInsideOfSolid(){
        $block = $this->level->getBlock($this->temporalVector->setComponents(Math::floorFloat($this->x), Math::floorFloat($this->y + $this->height - 0.18), Math::floorFloat($this->z)));
        $bb = $block->getBoundingBox();
        return $bb !== null and $block->isSolid() and !$block->isTransparent() and $bb->intersectsWith($this->getBoundingBox());
    }

    public function attack($damage, EntityDamageEvent $source){
        if($this->attackTime > 0) return;

        parent::attack($damage, $source);

        if($source->isCancelled() || !($source instanceof EntityDamageByEntityEvent)){
            return;
        }

        $this->knockbackTime = $this->attackTime;
        $this->stayTime = 0;
        $this->moveTime = 0;

        $damager = $source->getDamager();
        $motion = (new Vector3($this->x - $damager->x, $this->y - $damager->y, $this->z - $damager->z))->normalize();
        $this->motionX = $motion->x * 0.19;
        $this->motionZ = $motion->z * 0.19;
        if(($this instanceof FlyingEntity) && !($this instanceof Blaze)){
            $this->motionY = $motion->y * 0.19;
        }else{
            $this->motionY = 0.6;
        }
    }

    public function knockBack(Entity $attacker, $damage, $x, $z, $base = 0.4){

    }

    public function entityBaseTick($tickDiff = 1, $EnchantL = 0){
        Timings::$timerEntityBaseTick->startTiming();

        $hasUpdate = Entity::entityBaseTick($tickDiff);

        if($this->isInsideOfSolid()){
            $hasUpdate = true;
            $ev = new EntityDamageEvent($this, EntityDamageEvent::CAUSE_SUFFOCATION, 1);
            $this->attack($ev->getFinalDamage(), $ev);
        }

        if($this->moveTime > 0){
            $this->moveTime -= $tickDiff;
        }

        if($this->attackTime > 0){
            $this->attackTime -= $tickDiff;
        }

        if($this->knockbackTime > 0){
            $this->knockbackTime -= $tickDiff;
        }

        Timings::$timerEntityBaseTick->startTiming();
        return $hasUpdate;
    }

    public function move($dx, $dy, $dz) : bool{
        Timings::$entityMoveTimer->startTiming();

        $movX = $dx;
        $movY = $dy;
        $movZ = $dz;

        $list = $this->level->getCollisionCubes($this, $this->level->getTickRate() > 1 ? $this->boundingBox->getOffsetBoundingBox($dx, $dy, $dz) : $this->boundingBox->addCoord($dx, $dy, $dz));
        if($this->isWallCheck()){
            foreach($list as $bb){
                $dx = $bb->calculateXOffset($this->boundingBox, $dx);
            }
            $this->boundingBox->offset($dx, 0, 0);

            foreach($list as $bb){
                $dz = $bb->calculateZOffset($this->boundingBox, $dz);
            }
            $this->boundingBox->offset(0, 0, $dz);
        }
        foreach($list as $bb){
            $dy = $bb->calculateYOffset($this->boundingBox, $dy);
        }
        $this->boundingBox->offset(0, $dy, 0);

        $this->setComponents($this->x + $dx, $this->y + $dy, $this->z + $dz);
        $this->checkChunks();

        $this->checkGroundState($movX, $movY, $movZ, $dx, $dy, $dz);
        $this->onPositionChanged();
        $this->updateFallState($dy, $this->onGround);

        Timings::$entityMoveTimer->stopTiming();
        return true;
    }

    /** called by move() at the new position, before fall damage is worked out */
    protected function onPositionChanged(){
    }

    /** hostile mobs go after players and golems; only zombies also go after villagers */
    public function canCollideWith(Entity $entity) : bool{
        return !($entity instanceof BaseEntity) && parent::canCollideWith($entity);
    }

    /** creatures this mob hunts even though the usual target filter would skip them */
    protected function isPrey(Creature $creature) : bool{
        return $this->huntsVillager($creature);
    }

    /** true if no solid block is between this mob's head and the target's body */
    public function canSee(Entity $target) : bool{
        $from = new Vector3($this->x, $this->y + $this->height * 0.85, $this->z);
        $dx = $target->x - $from->x;
        $dy = $target->y + $target->height * 0.6 - $from->y;
        $dz = $target->z - $from->z;
        $steps = (int) ceil(sqrt($dx * $dx + $dy * $dy + $dz * $dz) * 4);
        for($i = 1; $i < $steps; $i++){
            $block = $this->level->getBlock(new Vector3(
                Math::floorFloat($from->x + $dx * $i / $steps),
                Math::floorFloat($from->y + $dy * $i / $steps),
                Math::floorFloat($from->z + $dz * $i / $steps)
            ));
            if($block->isSolid() && !$block->isTransparent()){
                return false;
            }
        }
        return true;
    }

    /** true if the target's body is within $reach blocks of this mob's body */
    public function inReach(Entity $target, float $reach) : bool{
        $range = ($this->width + $target->width) / 2 + $reach;
        return ($this->x - $target->x) ** 2 + ($this->z - $target->z) ** 2 <= $range ** 2
            && $target->y <= $this->y + $this->height + $reach
            && $this->y <= $target->y + $target->height + $reach;
    }

    public function targetOption(Creature $creature, float $distance) : bool{
        if(!($this instanceof Monster) || !$creature->isAlive() || $creature->closed || $distance > 81){
            return false;
        }
        if($creature instanceof Player){
            return $creature->isSurvival() && $creature->spawned;
        }
        return $creature instanceof IronGolem || $creature instanceof SnowGolem || $this->huntsVillager($creature);
    }

    protected function huntsVillager(Creature $creature) : bool{
        return $creature instanceof Villager && ($this instanceof Zombie || $this instanceof ZombieVillager);
    }

}
