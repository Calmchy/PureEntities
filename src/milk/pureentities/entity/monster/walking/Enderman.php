<?php

namespace milk\pureentities\entity\monster\walking;

use milk\pureentities\entity\monster\WalkingMonster;
use milk\pureentities\PureEntities;
use pocketmine\block\Block;
use pocketmine\entity\Creature;
use pocketmine\entity\Entity;
use pocketmine\entity\Projectile;
use pocketmine\event\entity\EntityDamageByChildEntityEvent;
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\item\Item;
use pocketmine\level\particle\PortalParticle;
use pocketmine\level\sound\EndermanTeleportSound;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\Math;
use pocketmine\math\Vector3;
use pocketmine\nbt\tag\ByteTag;
use pocketmine\nbt\tag\ShortTag;
use pocketmine\Player;

class Enderman extends WalkingMonster{
    const NETWORK_ID = 38;

    /** how close a flying projectile must be before it is dodged */
    const DODGE_RADIUS = 5;
    /** ticks of flight to look ahead along the projectile's path */
    const DODGE_LOOKAHEAD = 6;
    /** ticks between dodge teleports, so a volley moves it only once */
    const DODGE_COOLDOWN = 8;
    /** teleport reach in blocks, sideways and up or down */
    const TELEPORT_RANGE = 32;
    const TELEPORT_HEIGHT = 16;

    /** how far away a stare counts, and an enemy is still followed */
    const STARE_RANGE = 64;
    /** widest stare angle, as a dot product (0.975 = about 13 degrees) */
    const STARE_DOT = 0.975;
    /** farther away the gaze must be tighter: needed dot = 1 - STARE_TIGHTEN / distance */
    const STARE_TIGHTEN = 0.03;
    /** ticks it stands with its mouth open before charging a player who stared */
    const STARE_FREEZE = 20;
    /** ticks without line of sight before it gives up */
    const FORGET_TICKS = 200;
    /** screaming metadata byte, used when the server has no DATA_FLAG_ANGRY */
    const DATA_SCREAMING = 18;

    /** beyond this many blocks it teleports to its enemy */
    const AMBUSH_DISTANCE = 16;
    /** how far from its enemy a teleport lands, picked at random */
    const NEAR_MIN = 6;
    const NEAR_MAX = 16;
    const AMBUSH_COOLDOWN = 60;
    /** percent chance to jump elsewhere after being hit / after landing a hit */
    const HIT_RUN_TAKEN = 35;
    const HIT_RUN_DEALT = 25;
    const HIT_RUN_COOLDOWN = 40;

    /** walking speed multiplier when calm / when chasing */
    const SPEED_IDLE = 0.7;
    const SPEED_ANGRY = 2.3;
    /** ticks it stands still after a teleport */
    const TELEPORT_PAUSE = 10;
    /** resend the whole mob after a teleport, so the client cannot keep a wrong height */
    const RESPAWN_AFTER_TELEPORT = true;
    /** ticks between two screams */
    const SCREAM_COOLDOWN = 100;
    /** one chance in this many, per tick, to try to take / put down a block */
    const PICKUP_CHANCE = 200;
    const PLACE_CHANCE = 600;
    /** grass, dirt, sand, gravel, flowers, mushrooms, TNT, cactus, clay, pumpkin, melon, mycelium, podzol */
    const CARRYABLE = [2, 3, 12, 13, 37, 38, 39, 40, 46, 81, 82, 86, 103, 110, 243];

    private $stepping = false;
    private $carriedId = 0;
    private $carriedMeta = 0;
    private $screamTime = 0;

    /** @var Creature|null the one that provoked it */
    private $enemy = null;
    private $unseenTime = 0;
    private $ambushTime = 0;
    private $hitRunTime = 0;
    private $stareCheck = 0;

    private $dodgeTime = 0;
    private $wetTime = 0;

    public $width = 0.72;
    public $height = 2.8;

    public function getSpeed() : float{
        return $this->enemy !== null ? self::SPEED_ANGRY : self::SPEED_IDLE;
    }

    public function initEntity(){
        parent::initEntity();

        $this->setDamage([0, 4, 7, 10]);
        // "no AI" stays on (set by the parent): without it the client moves the mob by itself

        $id = isset($this->namedtag->carried) ? (int) $this->namedtag["carried"] : 0;
        $meta = isset($this->namedtag->carriedData) ? (int) $this->namedtag["carriedData"] : 0;
        if(in_array($id, self::CARRYABLE, true)){
            $this->setCarried($id, $meta);
        }
    }

    public function saveNBT(){
        parent::saveNBT();
        $this->namedtag->carried = new ShortTag("carried", $this->carriedId);
        $this->namedtag->carriedData = new ByteTag("carriedData", $this->carriedMeta);
    }

    public function getName(){
        return "Enderman";
    }

    /** every projectile is refused: no damage and no knockback */
    public function attack($damage, EntityDamageEvent $source){
        if($source->getCause() === EntityDamageEvent::CAUSE_PROJECTILE
            || ($source instanceof EntityDamageByChildEntityEvent && $source->getChild() instanceof Projectile)){
            $source->setCancelled();
            if($this->isAlive()){
                $this->dodge();
            }
            return;
        }
        $before = $this->getHealth();
        parent::attack($damage, $source);
        if($source->isCancelled() || !($source instanceof EntityDamageByEntityEvent) || $this->getHealth() >= $before || !$this->isAlive()){
            return;
        }
        $damager = $source->getDamager();
        if($damager instanceof Creature && $damager !== $this && $this->isFair($damager)){
            $this->provoke($damager);
            $this->hitAndRun(self::HIT_RUN_TAKEN);
        }
    }

    // neutral: nobody is a target just for being near
    public function targetOption(Creature $creature, float $distance) : bool{
        return $creature === $this->enemy && $this->isFair($creature) && $distance <= self::STARE_RANGE ** 2;
    }

    protected function checkTarget(){
        if($this->isKnockback()){
            return;
        }
        if($this->enemy !== null){
            $this->baseTarget = $this->enemy;
            return;
        }
        if($this->baseTarget instanceof Creature){
            $this->baseTarget = null;
            $this->moveTime = 0;
        }
        parent::checkTarget();
    }

    public function isAngry() : bool{
        return $this->enemy !== null;
    }

    /** alive, still here, and not in creative or spectator */
    private function isFair(Creature $creature) : bool{
        if($creature->closed || !$creature->isAlive() || $creature->getLevel() !== $this->level){
            return false;
        }
        return !($creature instanceof Player) || ($creature->spawned && $creature->isSurvival());
    }

    private function provoke(Creature $enemy){
        if($this->enemy === null){
            $this->ambushTime = self::AMBUSH_COOLDOWN / 2;
            $this->setAngry(true);
            $this->scream();
        }
        $this->enemy = $enemy;
        $this->baseTarget = $enemy;
        $this->unseenTime = 0;
    }

    private function calm(){
        $this->enemy = null;
        $this->baseTarget = null;
        $this->moveTime = 0;
        $this->stayTime = 0;
        $this->motionX = $this->motionZ = 0;
        $this->setAngry(false);
    }

    private function setAngry(bool $angry){
        $flag = Entity::class . "::DATA_FLAG_ANGRY";
        if(defined($flag)){
            $this->setDataFlag(self::DATA_FLAGS, constant($flag), $angry);
        }else{
            $this->setDataProperty(self::DATA_SCREAMING, self::DATA_TYPE_BYTE, $angry ? 1 : 0);
        }
    }

    /** the only enderman sound used by this server is the teleport one */
    private function scream(){
        if($this->screamTime > 0){
            return;
        }
        $this->screamTime = self::SCREAM_COOLDOWN;
        $this->level->addSound(new EndermanTeleportSound(new Vector3($this->x, $this->y + 2.5, $this->z)));
    }

    /** chase at the same speed in every direction */
    public function getSpeedBoost() : float{
        if($this->enemy === null){
            return 1.0;
        }
        $x = $this->enemy->x - $this->x;
        $z = $this->enemy->z - $this->z;
        $length = sqrt($x * $x + $z * $z);
        return $length > 0 ? (abs($x) + abs($z)) / $length : 1.0;
    }

    /**
     * Steps straight up onto a block instead of jumping: a jump rises 1.5 blocks,
     * which looks like bouncing on a mob this tall.
     */
    protected function checkJump($dx, $dz){
        if($this->inLiquid){
            return parent::checkJump($dx, $dz);
        }
        if($this->stepping){
            // now above the edge: walk onto it and settle
            $this->stepping = false;
            $this->motionY = -0.08;
            return false;
        }
        $length = sqrt($dx * $dx + $dz * $dz);
        if(!$this->onGround || $this->stayTime > 0 || $length <= 0){
            return false;
        }
        $nx = $dx / $length;
        $nz = $dz / $length;
        $half = $this->width / 2;
        $ahead = $half + $length + 0.05;
        $y = Math::floorFloat($this->y + 0.05);
        $top = $this->y;
        // the middle and both shoulders, so a corner is not missed
        foreach([-$half, 0, $half] as $side){
            $x = Math::floorFloat($this->x + $nx * $ahead - $nz * $side);
            $z = Math::floorFloat($this->z + $nz * $ahead + $nx * $side);
            $block = $this->level->getBlock(new Vector3($x, $y, $z));
            $box = $block->isSolid() ? $block->getBoundingBox() : null;
            if($box !== null){
                $top = max($top, $box->maxY);
            }
        }
        $rise = $top - $this->y;
        if($rise < 0.05 || $rise > 1.05){
            return false;
        }
        // the whole body must fit up there, or it would try again and again
        foreach([-$half, 0, $half] as $side){
            $x = Math::floorFloat($this->x + $nx * $ahead - $nz * $side);
            $z = Math::floorFloat($this->z + $nz * $ahead + $nx * $side);
            for($h = Math::floorFloat($top + 0.01); $h <= Math::floorFloat($top + $this->height); $h++){
                if($this->level->getBlock(new Vector3($x, $h, $z))->isSolid()){
                    return false;
                }
            }
        }
        $this->stepping = true;
        $this->motionY = $rise + 0.01;
        return true;
    }

    /** true if the player's crosshair is on the enderman's head */
    private function isStaredAtBy(Player $player) : bool{
        if(!$this->isFair($player) || $player->getInventory()->getHelmet()->getId() === Block::PUMPKIN){
            return false;
        }
        $x = $this->x - $player->x;
        $y = ($this->y + $this->height - 0.3) - ($player->y + $player->getEyeHeight());
        $z = $this->z - $player->z;
        $distance = sqrt($x * $x + $y * $y + $z * $z);
        if($distance <= 0 || $distance > self::STARE_RANGE){
            return false;
        }
        $look = $player->getDirectionVector();
        $dot = ($x * $look->x + $y * $look->y + $z * $look->z) / $distance;
        return $dot >= max(self::STARE_DOT, 1 - self::STARE_TIGHTEN / $distance) && $this->canSee($player);
    }

    private function checkStare(){
        foreach($this->level->getEntities() as $entity){
            if($entity instanceof Player && $this->isStaredAtBy($entity)){
                $this->provoke($entity);
                $this->stayTime = self::STARE_FREEZE;
                $this->yaw = rad2deg(atan2($this->x - $entity->x, $entity->z - $this->z));
                return;
            }
        }
    }

    private function updateAnger($tickDiff){
        $this->ambushTime -= $tickDiff;
        $this->hitRunTime -= $tickDiff;
        $this->stareCheck -= $tickDiff;

        if($this->enemy === null){
            if($this->stareCheck <= 0){
                $this->stareCheck = 5;
                $this->checkStare();
            }
            return;
        }
        $seen = $this->isFair($this->enemy) && $this->canSee($this->enemy);
        $this->unseenTime = $seen ? 0 : $this->unseenTime + $tickDiff;
        if(!$this->isFair($this->enemy) || $this->distanceSquared($this->enemy) > self::STARE_RANGE ** 2 || $this->unseenTime >= self::FORGET_TICKS){
            $this->calm();
            return;
        }
        // too far, out of sight or walking into something: appear somewhere around the enemy
        if($this->ambushTime <= 0 && $this->stayTime <= 0
            && (!$seen || ($this->isCollidedHorizontally && !$this->stepping) || $this->distanceSquared($this->enemy) > self::AMBUSH_DISTANCE ** 2)){
            $this->ambushTime = self::AMBUSH_COOLDOWN;
            $this->teleportNear($this->enemy, self::NEAR_MIN, self::NEAR_MAX, false);
        }
    }

    private function hitAndRun(int $chance){
        if($this->hitRunTime <= 0 && mt_rand(1, 100) <= $chance && $this->teleportNear($this->enemy, self::NEAR_MIN, self::NEAR_MAX, false)){
            $this->hitRunTime = self::HIT_RUN_COOLDOWN;
            $this->stayTime = 0;
        }
    }

    private function isClearLine(Vector3 $from, Vector3 $to) : bool{
        $dx = $to->x - $from->x;
        $dy = $to->y - $from->y;
        $dz = $to->z - $from->z;
        $steps = (int) ceil(sqrt($dx * $dx + $dy * $dy + $dz * $dz) * 4);
        for($i = 1; $i < $steps; $i++){
            $block = $this->level->getBlock(new Vector3(Math::floorFloat($from->x + $dx * $i / $steps),
                Math::floorFloat($from->y + $dy * $i / $steps), Math::floorFloat($from->z + $dz * $i / $steps)));
            if($block->isSolid()){
                return false;
            }
        }
        return true;
    }

    /** teleport $min to $max blocks from the target, within sight of it */
    public function teleportNear(Creature $target, int $min, int $max, bool $behind) : bool{
        $back = null;
        if($behind && $target instanceof Player){
            $look = $target->getDirectionVector();
            $back = atan2(-$look->z, -$look->x);
        }
        for($try = 0; $try < 16; $try++){
            $angle = ($back !== null && $try < 6) ? $back + mt_rand(-60, 60) / 100 : mt_rand(0, 628) / 100;
            $radius = mt_rand($min * 10, $max * 10) / 10;
            $x = Math::floorFloat($target->x + cos($angle) * $radius);
            $z = Math::floorFloat($target->z + sin($angle) * $radius);
            if(!$this->level->isChunkLoaded($x >> 4, $z >> 4)){
                continue;
            }
            $base = Math::floorFloat($target->y + 0.05);
            foreach([0, 1, -1, 2, -2, 3, -3] as $h){
                $y = $base + $h;
                if($y < 1 || $y > 125 || !$this->isSafeSpot($x, $y, $z)
                    || !$this->isClearLine(new Vector3($x + 0.5, $y + 2.5, $z + 0.5), new Vector3($target->x, $target->y + 1.5, $target->z))){
                    continue;
                }
                return $this->teleportSafely($x, $y, $z);
            }
        }
        return false;
    }

    /** $y is the block the feet go into; the floor is the block under it */
    private function teleportSafely($x, $y, $z) : bool{
        // stand on the floor's real surface (a slab is lower than a full block)
        $floor = $this->level->getBlock(new Vector3($x, $y - 1, $z));
        $box = $floor->getBoundingBox();
        $feet = $box === null ? $y : max($y - 0.9375, min($y + 0.5, $box->maxY));

        $this->teleportEffect();
        if(!$this->teleport(new Vector3($x + 0.5, $feet, $z + 0.5))){
            return false; // a plugin refused it
        }
        // a hit's knockback must not carry on at the new place
        $this->clearKnockback();
        $this->motionX = $this->motionY = $this->motionZ = 0;
        $this->fallDistance = 0;
        $this->onGround = true;
        $this->jumping = false;
        $this->stepping = false;
        $this->moveTime = 0;
        $this->stayTime = self::TELEPORT_PAUSE;
        if(self::RESPAWN_AFTER_TELEPORT){
            $this->despawnFromAll();
            $this->spawnToAll();
        }
        $this->teleportEffect();
        if(PureEntities::DEBUG){
            $this->server->getLogger()->info("Enderman teleport: floor id " . $floor->getId() . " at y=" . ($y - 1) . ", feet y=" . $this->y);
        }
        return true;
    }

    public function entityBaseTick($tickDiff = 1, $EnchantL = 0){
        $hasUpdate = parent::entityBaseTick($tickDiff, $EnchantL);
        if(!$this->isAlive()){
            return $hasUpdate;
        }
        $this->dodgeTime -= $tickDiff;
        $this->wetTime -= $tickDiff;
        $this->screamTime -= $tickDiff;

        if($this->isWet()){
            if($this->wetTime <= 0){
                $this->wetTime = 10;
                $ev = new EntityDamageEvent($this, EntityDamageEvent::CAUSE_DROWNING, 2);
                $this->attack($ev->getFinalDamage(), $ev);
                if($this->isAlive()){
                    $this->teleportRandomly();
                }
            }
            return true;
        }

        if($this->dodgeTime <= 0 && $this->hasIncoming()){
            $this->dodge();
        }
        $this->updateAnger($tickDiff);
        if($this->enemy === null && $this->onGround && !$this->isKnockback()){
            $this->handleBlocks();
        }
        return $hasUpdate;
    }

    private function handleBlocks(){
        if($this->carriedId === 0){
            if(mt_rand(1, self::PICKUP_CHANCE) === 1){
                $this->pickUpBlock();
            }
        }elseif(mt_rand(1, self::PLACE_CHANCE) === 1){
            $this->placeBlock();
        }
    }

    private function randomNearby(int $low, int $high) : Vector3{
        return new Vector3(Math::floorFloat($this->x) + mt_rand(-2, 2),
            Math::floorFloat($this->y + 0.05) + mt_rand($low, $high),
            Math::floorFloat($this->z) + mt_rand(-2, 2));
    }

    private function isUsable(Vector3 $pos) : bool{
        return $pos->y >= 1 && $pos->y <= 126 && $this->level->isChunkLoaded($pos->x >> 4, $pos->z >> 4);
    }

    private function pickUpBlock(){
        for($try = 0; $try < 8; $try++){
            $pos = $this->randomNearby(-1, 2);
            if(!$this->isUsable($pos)
                || ($pos->x === Math::floorFloat($this->x) && $pos->z === Math::floorFloat($this->z))){
                continue; // never the column it stands in
            }
            $id = $this->level->getBlockIdAt($pos->x, $pos->y, $pos->z);
            // open air above: nothing is left floating
            if(!in_array($id, self::CARRYABLE, true) || $this->level->getBlockIdAt($pos->x, $pos->y + 1, $pos->z) !== 0){
                continue;
            }
            $block = $this->level->getBlock($pos);
            $meta = $block->getDamage();
            if($this->changeBlock($block, Block::get(0), $pos)){
                $this->setCarried($id, $meta);
            }
            return;
        }
    }

    private function placeBlock(){
        for($try = 0; $try < 8; $try++){
            $pos = $this->randomNearby(-1, 1);
            if(!$this->isUsable($pos) || !$this->canPlaceAt($pos)){
                continue;
            }
            if($this->changeBlock($this->level->getBlock($pos), Block::get($this->carriedId, $this->carriedMeta), $pos)){
                $this->setCarried(0, 0);
            }
            return;
        }
    }

    private function canPlaceAt(Vector3 $pos) : bool{
        if($this->level->getBlockIdAt($pos->x, $pos->y, $pos->z) !== 0){
            return false;
        }
        $below = $this->level->getBlock(new Vector3($pos->x, $pos->y - 1, $pos->z));
        if(!$below->isSolid() || $below->isTransparent()){
            return false;
        }
        $id = $this->carriedId;
        if(($id === 37 || $id === 38) && !in_array($below->getId(), [2, 3, 60, 110, 243], true)){
            return false;
        }
        if($id === 81){
            if($below->getId() !== 12){
                return false;
            }
            foreach([[1, 0], [-1, 0], [0, 1], [0, -1]] as $side){
                if($this->level->getBlockIdAt($pos->x + $side[0], $pos->y, $pos->z + $side[1]) !== 0){
                    return false;
                }
            }
        }
        // not inside itself, a player or another mob
        $space = new AxisAlignedBB($pos->x, $pos->y, $pos->z, $pos->x + 1, $pos->y + 1, $pos->z + 1);
        if($this->boundingBox->intersectsWith($space)){
            return false;
        }
        foreach($this->level->getEntities() as $entity){
            if($entity instanceof Creature && $entity->boundingBox->intersectsWith($space)){
                return false;
            }
        }
        return true;
    }

    /** change a block, unless a plugin cancels it */
    private function changeBlock(Block $from, Block $to, Vector3 $pos) : bool{
        $class = "pocketmine\\event\\entity\\EntityBlockChangeEvent";
        if(class_exists($class)){
            $ev = new $class($this, $from, $to);
            $this->server->getPluginManager()->callEvent($ev);
            if($ev->isCancelled()){
                return false;
            }
            $to = $ev->getTo();
        }
        $this->level->setBlock($pos, $to, true, true);
        return true;
    }

    /** remember the block in its hands and show it to players */
    private function setCarried(int $id, int $meta){
        $this->carriedId = $id;
        $this->carriedMeta = $meta;
        $idKey = Entity::class . "::DATA_ENDERMAN_HELD_ITEM_ID";
        $metaKey = Entity::class . "::DATA_ENDERMAN_HELD_ITEM_DAMAGE";
        $this->setDataProperty(defined($idKey) ? constant($idKey) : 16, self::DATA_TYPE_SHORT, $id);
        $this->setDataProperty(defined($metaKey) ? constant($metaKey) : 17, self::DATA_TYPE_BYTE, $meta);
        $this->sendData($this->getViewers());
    }

    private function dodge(){
        if($this->dodgeTime <= 0 && $this->teleportRandomly()){
            $this->dodgeTime = self::DODGE_COOLDOWN;
        }
    }

    /** true if a flying projectile is on course to hit */
    private function hasIncoming() : bool{
        $box = $this->boundingBox->grow(0.4, 0.4, 0.4);
        foreach($this->level->getEntities() as $entity){
            if(!($entity instanceof Projectile) || $entity->closed || $entity->hadCollision
                || $entity->shootingEntity === $this
                || $this->distanceSquared($entity) > self::DODGE_RADIUS ** 2){
                continue;
            }
            $x = $entity->motionX;
            $y = $entity->motionY;
            $z = $entity->motionZ;
            if($x * $x + $y * $y + $z * $z < 0.01){
                continue;
            }
            $end = $entity->add($x * self::DODGE_LOOKAHEAD, $y * self::DODGE_LOOKAHEAD, $z * self::DODGE_LOOKAHEAD);
            if($box->calculateIntercept($entity, $end) !== null && $this->canSee($entity)){
                return true;
            }
        }
        return false;
    }

    private function isWaterId($x, $y, $z) : bool{
        $id = $this->level->getBlockIdAt($x, $y, $z);
        return $id === 8 || $id === 9;
    }

    /** standing in water, or out in the rain */
    private function isWet() : bool{
        $x = Math::floorFloat($this->x);
        $y = Math::floorFloat($this->y + 0.05);
        $z = Math::floorFloat($this->z);
        if($this->isWaterId($x, $y, $z) || $this->isWaterId($x, $y + 2, $z)){
            return true;
        }
        if(method_exists($this->level, "getWeather")){
            $weather = $this->level->getWeather();
            return ($weather->isRainy() || $weather->isRainyThunder()) && $this->seesSky();
        }
        return false;
    }

    /** a solid floor with three blocks of dry, open air above it */
    private function isSafeSpot($x, $y, $z) : bool{
        $floor = $this->level->getBlock(new Vector3($x, $y - 1, $z));
        if(!$floor->isSolid() || $floor->getId() === 81){ // not on a cactus
            return false;
        }
        for($h = 0; $h < 3; $h++){
            $id = $this->level->getBlockIdAt($x, $y + $h, $z);
            // water, lava and fire are not solid, so they are refused by id
            if(($id >= 8 && $id <= 11) || $id === 51 || $this->level->getBlock(new Vector3($x, $y + $h, $z))->isSolid()){
                return false;
            }
        }
        return true;
    }

    private function teleportEffect(){
        for($i = 0; $i < 16; $i++){
            $this->level->addParticle(new PortalParticle(new Vector3(
                $this->x + mt_rand(-50, 50) / 100, $this->y + mt_rand(0, 280) / 100, $this->z + mt_rand(-50, 50) / 100)));
        }
        $this->level->addSound(new EndermanTeleportSound(new Vector3($this->x, $this->y, $this->z)));
    }

    public function teleportRandomly() : bool{
        for($try = 0; $try < 32; $try++){
            $dx = mt_rand(-self::TELEPORT_RANGE, self::TELEPORT_RANGE);
            $dz = mt_rand(-self::TELEPORT_RANGE, self::TELEPORT_RANGE);
            if($dx * $dx + $dz * $dz < 64){
                continue; // too short a hop to count as a dodge
            }
            $x = Math::floorFloat($this->x) + $dx;
            $z = Math::floorFloat($this->z) + $dz;
            if(!$this->level->isChunkLoaded($x >> 4, $z >> 4)){
                continue;
            }
            $top = min(125, Math::floorFloat($this->y) + self::TELEPORT_HEIGHT);
            $bottom = max(1, Math::floorFloat($this->y) - self::TELEPORT_HEIGHT);
            for($y = $top; $y >= $bottom; $y--){
                if(!$this->isSafeSpot($x, $y, $z)){
                    continue;
                }
                return $this->teleportSafely($x, $y, $z);
            }
        }
        return false;
    }

    public function attackEntity(Entity $player){
        if($player === $this->enemy && $this->stayTime <= 0 && $this->attackDelay > 20 && $this->inReach($player, 0.6)){
            $this->attackDelay = 0;
            $ev = new EntityDamageByEntityEvent($this, $player, EntityDamageEvent::CAUSE_ENTITY_ATTACK, $this->getDamage());
            $this->playAttackAnimation();
            $player->attack($ev->getFinalDamage(), $ev);
            $this->hitAndRun(self::HIT_RUN_DEALT);
        }
    }

    public function getDrops(){
        if($this->lastDamageCause instanceof EntityDamageByEntityEvent){
            return [Item::get(Item::END_STONE, 0, 1)];
        }
        return [];
    }

}
