<?php

namespace milk\pureentities\entity\monster\flying;

use milk\pureentities\entity\monster\FlyingMonster;
use milk\pureentities\entity\projectile\FireBall;
use milk\pureentities\PureEntities;
use pocketmine\entity\Creature;
use pocketmine\entity\Entity;
use pocketmine\entity\ProjectileSource;
use pocketmine\event\entity\ProjectileLaunchEvent;
use pocketmine\level\Location;
use pocketmine\level\sound\GhastShootSound;
use pocketmine\level\sound\GhastSound;
use pocketmine\math\Vector3;
use pocketmine\Player;

class Ghast extends FlyingMonster implements ProjectileSource{
    const NETWORK_ID = 41;

    const RANGE = 64;       // blocks
    const COOLDOWN = 40;    // ticks to wait after a shot (20 = 1 second)
    const CHARGE = 20;      // ticks the mouth is open before firing
    const SPEED = 0.7;      // fireball speed, blocks per tick
    const CHARGE_DATA = 16; // metadata id of the charging face

    // Ghast dimensions (vanilla 0.14.x: width=4, length=4, height=4)
    public $width = 4;
    public $length = 4;
    public $height = 4;

    public function getSpeed() : float{
        return 1.2;
    }

    public function initEntity(){
        parent::initEntity();

        $this->fireProof = true;
        $this->setMaxHealth(10);
        $this->setDamage([0, 0, 0, 0]);
    }

    public function getName(){
        return "Ghast";
    }

    public function targetOption(Creature $creature, float $distance) : bool{
        // $distance is squared
        return $creature instanceof Player
            && $creature->isSurvival()
            && $creature->spawned
            && $creature->isAlive()
            && !$creature->closed
            && $distance <= self::RANGE * self::RANGE;
    }

    const HOVER = 15;       // blocks above the ground
    const MIN_GAP = 16;     // backs away if a player is closer than this
    const MAX_GAP = 40;     // drifts closer if a player is farther than this

    private $driftX = 0;
    private $driftZ = 0;
    private $driftTime = 0;

    public function updateMove($tickDiff){
        if(!$this->isMovement()){
            return null;
        }
        if($this->isKnockback()){
            $this->move($this->motionX * $tickDiff, $this->motionY * $tickDiff, $this->motionZ * $tickDiff);
            $this->updateMovement();
            return null;
        }

        // nearest player it can attack
        $target = null;
        $near = PHP_INT_MAX;
        foreach($this->level->getPlayers() as $player){
            $distance = $this->distanceSquared($player);
            if($distance < $near && $this->targetOption($player, $distance)){
                $near = $distance;
                $target = $player;
            }
        }
        $this->baseTarget = $target;
        if($target === null){
            $this->stopCharging();
        }

        // pick a new random drift direction now and then
        $this->driftTime -= $tickDiff;
        if($this->driftTime <= 0){
            $angle = mt_rand(0, 359) / 180 * M_PI;
            $this->driftX = cos($angle);
            $this->driftZ = sin($angle);
            $this->driftTime = mt_rand(60, 160);
        }
        $dirX = $this->driftX;
        $dirZ = $this->driftZ;

        if($target !== null){
            $x = $target->x - $this->x;
            $z = $target->z - $this->z;
            $flat = sqrt($x * $x + $z * $z) ?: 1;
            if($flat < self::MIN_GAP){
                $dirX = -$x / $flat;
                $dirZ = -$z / $flat;
            }elseif($flat > self::MAX_GAP){
                $dirX = $x / $flat;
                $dirZ = $z / $flat;
            }
        }

        // find the ground under the ghast (works under a Nether roof too)
        $bx = (int) floor($this->x);
        $bz = (int) floor($this->z);
        $ground = (int) floor($this->y);
        $lowest = max(0, $ground - 40);
        while($ground > $lowest && $this->level->getBlockIdAt($bx, $ground - 1, $bz) === 0){
            $ground--;
        }
        $wantedY = min($ground + self::HOVER, 120);

        $this->motionX = $dirX * 0.1;
        $this->motionZ = $dirZ * 0.1;
        $this->motionY = max(-0.15, min(0.2, ($wantedY - $this->y) * 0.05));

        $oldX = $this->x;
        $oldZ = $this->z;
        $this->move($this->motionX * $tickDiff, $this->motionY * $tickDiff, $this->motionZ * $tickDiff);
        if(abs($this->x - $oldX) + abs($this->z - $oldZ) < 0.02){
            $this->driftTime = 0; // blocked: try another direction
        }

        // face the player, or the way it is floating
        $lookX = $target !== null ? $target->x - $this->x : $dirX;
        $lookZ = $target !== null ? $target->z - $this->z : $dirZ;
        $this->yaw = rad2deg(atan2(-$lookX, $lookZ));

        $this->updateMovement();
        return $target;
    }

    public function attackEntity(Entity $player){
        if(!($player instanceof Player) || $this->distance($player) > self::RANGE || !$this->canSee($player)){
            $this->stopCharging();
            return;
        }
        if($this->attackDelay >= self::COOLDOWN + self::CHARGE){
            $this->shoot($player);
            $this->attackDelay = 0;
            $this->setCharging(false);
        }elseif($this->attackDelay >= self::COOLDOWN){
            $this->setCharging(true);
        }
    }

    private $charging = false;

    private function setCharging(bool $charging){
        // warning cry, played once as the charge starts
        if($charging && !$this->charging){
            $this->level->addSound(new GhastSound($this), $this->getViewers());
        }
        $this->charging = $charging;
        $this->setDataProperty(self::CHARGE_DATA, self::DATA_TYPE_BYTE, $charging ? 1 : 0);
    }

    // lost sight of the player: close the mouth and start the charge over
    private function stopCharging(){
        if($this->attackDelay > self::COOLDOWN){
            $this->attackDelay = self::COOLDOWN;
        }
        $this->setCharging(false);
    }

    private function shoot(Player $target){
        $from = new Vector3($this->x, $this->y + 2, $this->z);
        $to = new Vector3($target->x, $target->y + $target->height * 0.5, $target->z);
        $dx = $to->x - $from->x;
        $dy = $to->y - $from->y;
        $dz = $to->z - $from->z;
        $length = sqrt($dx * $dx + $dy * $dy + $dz * $dz) ?: 1;

        // start in front of the ghast, but never past a close target
        $ahead = min(2.2, $length * 0.3);
        $start = new Vector3(
            $from->x + $dx / $length * $ahead,
            $from->y + $dy / $length * $ahead,
            $from->z + $dz / $length * $ahead
        );

        $pos = new Location(
            $start->x,
            $start->y,
            $start->z,
            rad2deg(atan2(-$dx, $dz)),
            rad2deg(-atan2($dy, sqrt($dx * $dx + $dz * $dz))),
            $this->level
        );

        $fireball = PureEntities::create("FireBall", $pos, $this);
        if(!($fireball instanceof FireBall)){
            return;
        }

        $fireball->setExplode(true);
        // straight line at the player: FireBall has no gravity or drag
        $fireball->setMotion(new Vector3(
            $dx / $length * self::SPEED,
            $dy / $length * self::SPEED,
            $dz / $length * self::SPEED
        ));

        $this->server->getPluginManager()->callEvent($launch = new ProjectileLaunchEvent($fireball));
        if($launch->isCancelled()){
            $fireball->kill();
        }else{
            $fireball->spawnToAll();
            $this->level->addSound(new GhastShootSound($this), $this->getViewers());
        }
    }

    public function getDrops(){
        return [];
    }

}
