<?php

namespace milk\pureentities\entity\projectile;

use pocketmine\block\Block;
use pocketmine\math\Math;
use pocketmine\math\Vector3;

/** the blaze's fireball: flies straight, burns what it hits, never explodes */
class SmallFireBall extends FireBall{
    const NETWORK_ID = 94;

    /** set to false to stop blaze fireballs leaving fire on blocks */
    const PLACES_FIRE = true;

    public $width = 0.3125;
    public $height = 0.3125;

    protected $damage = 5;

    protected $drag = 0;
    protected $gravity = 0;

    protected function initEntity(){
        parent::initEntity();

        // a burning projectile sets its victim alight
        $this->setOnFire(60);
    }

    public function onUpdate($currentTick){
        if($this->closed){
            return false;
        }

        // remember the last free spot before the server stops the fireball
        $before = new Vector3(Math::floorFloat($this->x), Math::floorFloat($this->y), Math::floorFloat($this->z));
        $hasUpdate = parent::onUpdate($currentTick);

        if(self::PLACES_FIRE && $this->isCollided && $this->level !== null){
            $x = Math::floorFloat($this->x);
            $y = Math::floorFloat($this->y);
            $z = Math::floorFloat($this->z);
            foreach([new Vector3($x, $y, $z), $before] as $pos){
                if($this->level->getBlockIdAt($pos->x, $pos->y, $pos->z) === Block::AIR
                    && $this->level->getBlock($pos->add(0, -1, 0))->isSolid()){
                    $this->level->setBlock($pos, Block::get(Block::FIRE));
                    break;
                }
            }
        }

        // long range is over: remove it
        if($this->ticksLived > 100 && !$this->closed){
            $this->kill();
        }
        return $hasUpdate;
    }

}
