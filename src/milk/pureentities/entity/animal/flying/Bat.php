<?php

namespace milk\pureentities\entity\animal\flying;

use milk\pureentities\entity\animal\FlyingAnimal;
use pocketmine\entity\Creature;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\math\Math;
use pocketmine\math\Vector3;
use pocketmine\nbt\tag\IntTag;

/** flutters around near where it appeared and hangs under ceilings */
class Bat extends FlyingAnimal{
    const NETWORK_ID = 19;

    /** metadata index and type byte: 1 = hanging upside down */
    const DATA_RESTING = 16;

    /** top speeds in blocks per tick */
    const SPEED_HORIZONTAL = 0.2;
    const SPEED_VERTICAL = 0.15;
    /** share of the way to the wanted velocity covered each tick */
    const STEERING = 0.1;
    /** a player this close (blocks) wakes a hanging bat */
    const WAKE_RADIUS = 4;
    /** 1 in this many per tick: take off on its own */
    const WAKE_CHANCE = 400;
    /** 1 in this many per tick: hang from a ceiling it is touching */
    const ROOST_CHANCE = 20;
    /** upward speed while getting out of water */
    const WATER_ESCAPE = 0.2;
    /** how far below and above its home height it may wander */
    const RANGE_DOWN = 4;
    const RANGE_UP = 6;

    // Bat dimensions (vanilla 0.14.x: width=0.5, length=0.5, height=0.9)
    public $width = 0.5;
    public $length = 0.5;
    public $height = 0.9;

    private $hanging = false;
    private $hangingSent = false;
    private $homeY = null;
    private $roostDelay = 0;
    private $spawnChecked = false;
    /** @var Vector3|null */
    private $flightPoint = null;

    public function getName(){
        return "Bat";
    }

    public function initEntity(){
        $this->setMaxHealth(6);
        parent::initEntity();

        $this->homeY = isset($this->namedtag->HomeY) ? (int) $this->namedtag["HomeY"] : Math::floorFloat($this->y);
        $this->setDataProperty(self::DATA_RESTING, self::DATA_TYPE_BYTE, 0);
    }

    public function saveNBT(){
        parent::saveNBT();
        $this->namedtag->HomeY = new IntTag("HomeY", $this->homeY);
    }

    public function targetOption(Creature $creature, float $distance) : bool{
        return false;
    }

    public function getDrops(){
        return [];
    }

    public function isHanging() : bool{
        return $this->hanging;
    }

    public function attack($damage, EntityDamageEvent $source){
        if($source->getCause() === EntityDamageEvent::CAUSE_FALL){
            return;
        }
        parent::attack($damage, $source);
        if(!$source->isCancelled()){
            $this->takeOff();
        }
    }

    protected function onPositionChanged(){
        $this->fallDistance = 0;
    }

    public function updateMove($tickDiff){
        if(!$this->isMovement()){
            return null;
        }

        if($this->isKnockback()){
            $this->move($this->motionX * $tickDiff, $this->motionY * $tickDiff, $this->motionZ * $tickDiff);
            $this->updateMovement();
            return null;
        }

        // a bat that appears right under a ceiling starts out hanging
        if(!$this->spawnChecked){
            $this->spawnChecked = true;
            $ceiling = $this->ceilingY(1.0);
            if($ceiling !== null && !$this->isPlayerNear()){
                $this->hang($ceiling);
            }
        }

        if($this->hanging){
            if($this->ceilingY(0.1) === null || $this->isInWater() || $this->isPlayerNear() || mt_rand(1, self::WAKE_CHANCE) <= $tickDiff){
                $this->takeOff();
            }else{
                $this->motionX = $this->motionY = $this->motionZ = 0;
                $this->updateMovement();
                return null;
            }
        }

        $this->roostDelay -= $tickDiff;
        $wet = $this->isInWater();

        if($this->flightPoint === null || $this->distanceSquared($this->flightPoint) < 2 || mt_rand(1, 30) === 1){
            $this->flightPoint = $this->pickFlightPoint();
        }
        $to = $this->flightPoint;
        $x = $to->x - $this->x;
        $y = $to->y - $this->y;
        $z = $to->z - $this->z;
        $flat = sqrt($x * $x + $z * $z);
        $wantX = $flat > 0.3 ? $x / $flat * self::SPEED_HORIZONTAL : 0;
        $wantZ = $flat > 0.3 ? $z / $flat * self::SPEED_HORIZONTAL : 0;
        $wantY = max(-1, min(1, $y)) * self::SPEED_VERTICAL;

        // a little noise makes the flight look like fluttering
        $this->motionX += ($wantX - $this->motionX) * self::STEERING + mt_rand(-10, 10) / 1000;
        $this->motionZ += ($wantZ - $this->motionZ) * self::STEERING + mt_rand(-10, 10) / 1000;
        $this->motionY += ($wantY - $this->motionY) * self::STEERING + mt_rand(-10, 10) / 1000;

        if($wet){
            $this->motionX *= 0.8;
            $this->motionZ *= 0.8;
            $this->motionY = self::WATER_ESCAPE;
        }

        $wantedX = $this->x + $this->motionX * $tickDiff;
        $wantedY = $this->y + $this->motionY * $tickDiff;
        $wantedZ = $this->z + $this->motionZ * $tickDiff;
        $this->move($this->motionX * $tickDiff, $this->motionY * $tickDiff, $this->motionZ * $tickDiff);

        $hitSide = abs($this->x - $wantedX) > 0.001 || abs($this->z - $wantedZ) > 0.001;
        $hitCeiling = $this->y < $wantedY - 0.001;
        $hitFloor = $this->y > $wantedY + 0.001;

        if(!$wet && $this->roostDelay <= 0 && mt_rand(1, $hitCeiling ? 3 : self::ROOST_CHANCE) === 1){
            $ceiling = $this->ceilingY(0.2);
            if($ceiling !== null && !$this->isPlayerNear()){
                $this->hang($ceiling);
                $this->updateMovement();
                return null;
            }
        }

        if($hitSide || $hitCeiling || $hitFloor){
            $this->flightPoint = null;
            // bounce off, so it does not stay pressed into a corner
            if($hitSide){
                $this->motionX *= -0.5;
                $this->motionZ *= -0.5;
            }
            if($hitCeiling){
                $this->motionY = -0.05;
            }elseif($hitFloor){
                $this->motionY = 0.1;
            }
        }

        $horizontal = sqrt($this->motionX ** 2 + $this->motionZ ** 2);
        if($horizontal > 0.01){
            $this->yaw = rad2deg(atan2(-$this->motionX, $this->motionZ));
        }
        $this->pitch = rad2deg(-atan2($this->motionY, max($horizontal, 0.1)));
        $this->updateMovement();
        return null;
    }

    /** nothing is sent while a hanging bat stays put, so it does not shake */
    public function updateMovement(){
        if($this->hanging){
            if($this->hangingSent){
                return;
            }
            $this->hangingSent = true;
        }
        parent::updateMovement();
    }

    /** the darkest of a few open spots nearby, inside the height range */
    private function pickFlightPoint() : Vector3{
        $low = max(1, $this->homeY - self::RANGE_DOWN);
        $high = min(126, $this->homeY + self::RANGE_UP);
        $best = null;
        $darkest = 100;
        for($i = 0; $i < 6; $i++){
            $x = Math::floorFloat($this->x) + mt_rand(-7, 7);
            $z = Math::floorFloat($this->z) + mt_rand(-7, 7);
            $y = max($low, min($high, Math::floorFloat($this->y) + mt_rand(-2, 4)));
            if($this->level->getBlockIdAt($x, $y, $z) !== 0){
                continue;
            }
            $light = max($this->level->getBlockSkyLightAt($x, $y, $z), $this->level->getBlockLightAt($x, $y, $z));
            if($light < $darkest){
                $darkest = $light;
                $best = new Vector3($x + 0.5, $y, $z + 0.5);
            }
        }
        // boxed in: try straight back towards the middle of the range
        return $best ?? new Vector3($this->x, ($low + $high) / 2, $this->z);
    }

    /** bottom of the lowest solid block within $gap above the head, or null */
    private function ceilingY(float $gap){
        $top = Math::floorFloat($this->y + $this->height + $gap);
        for($y = Math::floorFloat($this->y + $this->height); $y <= $top; $y++){
            $block = $this->level->getBlock(new Vector3(Math::floorFloat($this->x), $y, Math::floorFloat($this->z)));
            if($block->isSolid() && !$block->isTransparent()){
                return $y;
            }
        }
        return null;
    }

    private function isInWater() : bool{
        $id = $this->level->getBlockIdAt(Math::floorFloat($this->x), Math::floorFloat($this->y + 0.1), Math::floorFloat($this->z));
        return $id === 8 || $id === 9;
    }

    private function isPlayerNear() : bool{
        foreach($this->level->getPlayers() as $player){
            if($player->spawned && !$player->isSpectator() && $this->distanceSquared($player) <= self::WAKE_RADIUS ** 2){
                return true;
            }
        }
        return false;
    }

    private function hang($ceiling){
        $this->setPosition(new Vector3($this->x, $ceiling - $this->height, $this->z));
        $this->motionX = $this->motionY = $this->motionZ = 0;
        $this->yaw = mt_rand(0, 359);
        $this->pitch = 0;
        $this->hanging = true;
        $this->hangingSent = false;
        $this->flightPoint = null;
        $this->setDataProperty(self::DATA_RESTING, self::DATA_TYPE_BYTE, 1);
    }

    private function takeOff(){
        if(!$this->hanging){
            return;
        }
        $this->hanging = false;
        $this->roostDelay = 60;
        $this->motionY = -0.1; // drop away from the ceiling first
        $this->setDataProperty(self::DATA_RESTING, self::DATA_TYPE_BYTE, 0);
    }

}
