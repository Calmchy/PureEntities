<?php

namespace milk\pureentities\entity\monster\jumping;

use milk\pureentities\entity\monster\JumpingMonster;
use milk\pureentities\PureEntities;
use pocketmine\entity\Creature;
use pocketmine\entity\Entity;
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\item\Item;
use pocketmine\level\Location;
use pocketmine\math\Math;
use pocketmine\math\Vector3;
use pocketmine\nbt\tag\IntTag;
use pocketmine\Player;

/** hops instead of walking; comes in sizes 1, 2 and 4 and splits when it dies */
class Slime extends JumpingMonster{
    const NETWORK_ID = 37;
    /** size metadata byte, used when the server has no DATA_SLIME_SIZE */
    const DATA_SIZE = 16;
    const SIZES = [1, 2, 4];
    /** width and height per point of size */
    const BOX = 0.51;

    /** ticks on the ground between hops: idle and chasing (min, max) */
    const IDLE_DELAY = [10, 30];
    const CHASE_DELAY = [3, 10];
    /** ticks before an idle slime turns somewhere else */
    const TURN_DELAY = [40, 100];
    /** upward speed of a hop; 0.42 clears a 1 block ledge */
    const HOP_UP = 0.42;
    /** forward speed in the air, blocks per tick */
    const HOP_IDLE = 0.14;
    const HOP_CHASE = 0.24;
    const GRAVITY = 0.08;
    const MAX_FALL = 0.6;
    /** water: push up per tick, fastest rise or sink, hop out at the surface */
    const BUOYANCY = 0.04;
    const WATER_MAX = 0.12;
    const WATER_HOP = 0.3;
    const SPLIT_MIN = 2;
    const SPLIT_MAX = 4;
    /** ticks after death before the children appear */
    const SPLIT_AFTER = 15;
    const FOLLOW_RANGE = 16;
    /** smallest size that hurts on contact */
    const MIN_ATTACK_SIZE = 2;

    public $width = 1.02;
    public $length = 1.02;
    public $height = 1.02;

    private $size = 2;
    private $jumpDelay = 10;
    private $turnDelay = 0;
    private $airborne = false;
    private $hasSplit = false;

    /** ANIMATION TEST BUILD: each new slime or magma cube takes the next mode, 1 to 4 */
    private static $nextMode = 0;
    private $animMode = 1;

    public function getName(){
        return "Slime";
    }

    public function initEntity(){
        $saved = isset($this->namedtag->Size) ? (int) $this->namedtag["Size"] : 0;
        parent::initEntity();

        $this->animMode = self::$nextMode++ % 4 + 1;
        if($this->animMode === 2 || $this->animMode === 4){
            $this->setDataProperty(self::DATA_NO_AI, self::DATA_TYPE_BYTE, 0);
        }

        if(in_array($saved, self::SIZES, true)){
            $health = $this->getHealth();
            $this->setSize($saved);
            $this->setHealth(min($health, $this->getMaxHealth()));
        }else{
            // spawn egg, spawner or command: any of the three sizes
            $this->setSize(self::SIZES[mt_rand(0, 2)]);
        }
    }

    public function saveNBT(){
        parent::saveNBT();
        $this->namedtag->Size = new IntTag("Size", $this->size);
    }

    public function getSize() : int{
        return $this->size;
    }

    /** sets the size, with the hitbox, health and damage that go with it */
    public function setSize(int $size){
        $this->size = $size;
        $this->width = $this->length = $this->height = self::BOX * $size;
        $this->eyeHeight = $this->height * 0.625;
        $half = $this->width / 2;
        $this->boundingBox->setBounds($this->x - $half, $this->y, $this->z - $half,
            $this->x + $half, $this->y + $this->height, $this->z + $half);

        $this->setMaxHealth($size * $size);
        $this->setHealth($size * $size);
        $this->setDamage($this->getDamageTable($size));

        $key = Entity::class . "::DATA_SLIME_SIZE";
        $this->setDataProperty(defined($key) ? constant($key) : self::DATA_SIZE, self::DATA_TYPE_BYTE, $size);
    }

    /** contact damage by difficulty: peaceful, easy, normal, hard */
    protected function getDamageTable(int $size) : array{
        return $size === 1 ? [0, 0, 0, 0] : ($size === 2 ? [0, 2, 2, 3] : [0, 3, 4, 6]);
    }

    protected function getHopVelocity() : float{
        return static::HOP_UP;
    }

    /** [push up per tick, fastest rise or sink, hop velocity at the surface] */
    protected function getLiquidPhysics() : array{
        return [static::BUOYANCY, static::WATER_MAX, static::WATER_HOP];
    }

    public function targetOption(Creature $creature, float $distance) : bool{
        return $creature instanceof Player && !$creature->closed && $creature->isAlive()
            && $creature->spawned && $creature->isSurvival() && $distance <= self::FOLLOW_RANGE ** 2;
    }

    protected function checkTarget(){
        if($this->baseTarget instanceof Creature && $this->baseTarget->getLevel() === $this->level
            && $this->targetOption($this->baseTarget, $this->distanceSquared($this->baseTarget))){
            return;
        }
        $this->baseTarget = null;
        $near = PHP_INT_MAX;
        foreach($this->level->getEntities() as $entity){
            if(!($entity instanceof Player)){
                continue;
            }
            $distance = $this->distanceSquared($entity);
            if($distance < $near && $this->targetOption($entity, $distance)){
                $near = $distance;
                $this->baseTarget = $entity;
            }
        }
    }

    private function isLiquidAt($y) : bool{
        $id = $this->level->getBlockIdAt(Math::floorFloat($this->x), Math::floorFloat($y), Math::floorFloat($this->z));
        return $id >= 8 && $id <= 11;
    }

    private function face(){
        if($this->baseTarget instanceof Creature){
            $this->yaw = -atan2($this->baseTarget->x - $this->x, $this->baseTarget->z - $this->z) * 180 / M_PI;
        }
    }

    private function pushForward(float $speed){
        $this->motionX = -sin(deg2rad($this->yaw)) * $speed;
        $this->motionZ = cos(deg2rad($this->yaw)) * $speed;
    }

    public function updateMove($tickDiff){
        if(!$this->isMovement()){
            return null;
        }

        $label = "test " . $this->animMode;
        if($this->getNameTag() !== $label){
            $this->setNameTag($label);
            $this->setNameTagVisible(true);
        }

        if($this->isKnockback()){
            $this->move($this->motionX * $tickDiff, $this->motionY, $this->motionZ * $tickDiff);
            $this->motionY = max($this->motionY - 0.2 * $tickDiff, -self::MAX_FALL);
            $this->airborne = true;
            $this->updateMovement();
            return null;
        }

        $this->checkTarget();
        $chasing = $this->baseTarget instanceof Creature;
        $speed = $chasing ? self::HOP_CHASE : self::HOP_IDLE;
        $this->turnDelay -= $tickDiff;
        if(!$chasing && $this->turnDelay <= 0){
            $this->turnDelay = mt_rand(self::TURN_DELAY[0], self::TURN_DELAY[1]);
            $this->yaw = mt_rand(0, 359);
        }

        if($this->isLiquidAt($this->y + 0.05)){
            // swim at the surface
            $this->face();
            $this->fallDistance = 0;
            $this->airborne = false;
            list($buoyancy, $max, $hop) = $this->getLiquidPhysics();
            if($this->isLiquidAt($this->y + $this->height * 0.5)){
                $this->motionY = min($max, $this->motionY + $buoyancy);
            }else{
                $this->jumpDelay -= $tickDiff;
                if($this->jumpDelay <= 0){
                    $this->jumpDelay = mt_rand(static::CHASE_DELAY[0], static::CHASE_DELAY[1]);
                    $this->motionY = $hop;
                }else{
                    $this->motionY = max(-$max, $this->motionY - $buoyancy / 2);
                }
            }
            $this->pushForward($speed * 0.5);
        }elseif($this->onGround && $this->motionY <= 0){
            if($this->airborne){
                $this->airborne = false;
                $delay = $chasing ? static::CHASE_DELAY : static::IDLE_DELAY;
                $this->jumpDelay = mt_rand($delay[0], $delay[1]);
                $this->landEffect();
                $this->sendMotion(0, 0, 0);
            }
            $this->face();
            $this->jumpDelay -= $tickDiff;
            if($this->jumpDelay <= 0){
                $this->airborne = true;
                $this->motionY = $this->getHopVelocity();
                $this->pushForward($speed);
                $this->sendMotion($this->motionX, $this->motionY, $this->motionZ);
            }else{
                $this->motionX = $this->motionZ = 0;
                $this->motionY = -self::GRAVITY;
            }
        }else{
            // in the air: no second hop; keep pushing so a ledge is cleared
            if($this->airborne){
                $this->pushForward($speed);
            }
            $this->motionY = max($this->motionY - self::GRAVITY * $tickDiff, -self::MAX_FALL);
        }

        $this->move($this->motionX * $tickDiff, $this->motionY * $tickDiff, $this->motionZ * $tickDiff);
        $this->updateMovement();
        return $this->baseTarget;
    }

    /** modes 3 and 4 also tell the client the velocity at takeoff and landing */
    private function sendMotion($x, $y, $z){
        if($this->animMode >= 3){
            $this->level->addEntityMotion($this->chunk->getX(), $this->chunk->getZ(), $this->id, $x, $y, $z);
        }
    }

    protected function landEffect(){
        $class = "pocketmine\\level\\particle\\ItemBreakParticle";
        if(!class_exists($class)){
            return;
        }
        $half = $this->width / 2;
        for($i = 0; $i < 4 * $this->size; $i++){
            $pos = new Vector3($this->x + mt_rand(-100, 100) / 100 * $half, $this->y + 0.1,
                $this->z + mt_rand(-100, 100) / 100 * $half);
            $this->level->addParticle(new $class($pos, Item::get(Item::SLIMEBALL)));
        }
    }

    public function attack($damage, EntityDamageEvent $source){
        parent::attack($damage, $source);
        if(!$source->isCancelled() && $source instanceof EntityDamageByEntityEvent && $this->isKnockback()){
            // small ones fly farther, big ones barely move
            $scale = $this->size === 1 ? 1.3 : ($this->size === 2 ? 1.0 : 0.6);
            $this->motionX = max(-0.3, min(0.3, $this->motionX * $scale));
            $this->motionZ = max(-0.3, min(0.3, $this->motionZ * $scale));
            $this->motionY = min($this->motionY, 0.45 * $scale);
        }
    }

    public function attackEntity(Entity $player){
        if($this->size >= static::MIN_ATTACK_SIZE && $this->attackDelay > 20 && $this->inReach($player, 0.2)){
            $this->attackDelay = 0;
            $ev = new EntityDamageByEntityEvent($this, $player, EntityDamageEvent::CAUSE_ENTITY_ATTACK,
                $this->getDamage(), $this->size === 4 ? 0.5 : 0.35);
            $player->attack($ev->getFinalDamage(), $ev);
        }
    }

    public function onUpdate($currentTick){
        if(!$this->hasSplit && !$this->closed && !$this->isAlive() && $this->deadTicks >= self::SPLIT_AFTER){
            $this->hasSplit = true;
            $this->split();
        }
        return parent::onUpdate($currentTick);
    }

    private function split(){
        if($this->size <= 1 || $this->server->getDifficulty() < 1){
            return;
        }
        $count = mt_rand(self::SPLIT_MIN, self::SPLIT_MAX);
        for($i = 0; $i < $count; $i++){
            $angle = 2 * M_PI * $i / $count;
            $child = PureEntities::create($this->getName(), new Location($this->x + cos($angle) * $this->width / 4, $this->y + 0.1,
                $this->z + sin($angle) * $this->width / 4, mt_rand(0, 359), 0, $this->level));
            if($child === null){
                continue;
            }
            $child->setSize(intdiv($this->size, 2));
            if($this->getNameTag() !== ""){
                $child->setNameTag($this->getNameTag());
            }
            $child->fling(cos($angle) * 0.12, sin($angle) * 0.12);
            $child->spawnToAll();
        }
    }

    /** a small outward toss for a newly split child */
    public function fling(float $x, float $z){
        $this->motionX = $x;
        $this->motionZ = $z;
        $this->motionY = 0.3;
        $this->yaw = -atan2($x, $z) * 180 / M_PI;
        $this->airborne = true;
        $this->onGround = false;
        $this->fallDistance = 0;
    }

    public function getDrops(){
        if($this->size === 1 && $this->lastDamageCause instanceof EntityDamageByEntityEvent){
            return [Item::get(Item::SLIMEBALL, 0, mt_rand(0, 2))];
        }
        return [];
    }
}
