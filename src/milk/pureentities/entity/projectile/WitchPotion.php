<?php

namespace milk\pureentities\entity\projectile;

use milk\pureentities\entity\monster\walking\IronGolem;
use milk\pureentities\entity\monster\walking\SnowGolem;
use pocketmine\entity\Effect;
use pocketmine\entity\Projectile;
use pocketmine\entity\ThrownPotion;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\item\Potion;
use pocketmine\level\particle\SpellParticle;
use pocketmine\level\sound\SplashSound;
use pocketmine\math\Vector3;
use pocketmine\Player;

/** a witch's splash potion: weaker the farther you are from where it breaks */
class WitchPotion extends ThrownPotion{
    // spawned on clients with ThrownPotion's id by the parent class
    const NETWORK_ID = -1;

    const RADIUS = 4;

    protected $gravity = 0.05;

    private $splashed = false;

    public function kill(){
        // the server can call this twice for one potion
        if($this->splashed){
            return;
        }
        $this->splashed = true;

        $color = Potion::getColor($this->getPotionId());
        $this->level->addParticle(new SpellParticle($this, $color[0], $color[1], $color[2]));
        $this->level->addSound(new SplashSound($this));

        foreach($this->level->getEntities() as $entity){
            if($entity instanceof Player){
                if(!$entity->isSurvival() || !$entity->spawned){
                    continue;
                }
            }elseif(!($entity instanceof IronGolem || $entity instanceof SnowGolem)){
                continue;
            }
            if(!$entity->isAlive()){
                continue;
            }

            // distance from the break point to the nearest part of the body
            $half = $entity->width / 2;
            $nearest = new Vector3(
                max($entity->x - $half, min($this->x, $entity->x + $half)),
                max($entity->y, min($this->y, $entity->y + $entity->height)),
                max($entity->z - $half, min($this->z, $entity->z + $half))
            );
            $strength = 1 - $this->distance($nearest) / self::RADIUS;
            if($strength > 0){
                $this->applyTo($entity, $strength);
            }
        }

        // skip ThrownPotion::kill(), which would also give the effect to every nearby viewer
        Projectile::kill();
    }

    private function applyTo($entity, $strength){
        switch($this->getPotionId()){
            case Potion::HARMING:
                $damage = max(1, (int) round(6 * $strength));
                $ev = new EntityDamageEvent($entity, EntityDamageEvent::CAUSE_MAGIC, $damage);
                $entity->attack($ev->getFinalDamage(), $ev);
                return;
            case Potion::POISON:
                $id = Effect::POISON;
                $seconds = 45;
                break;
            case Potion::SLOWNESS:
                // the server crashes when a speed changing effect is put on a mob
                if(!($entity instanceof Player)){
                    return;
                }
                $id = Effect::SLOWNESS;
                $seconds = 90;
                break;
            case Potion::WEAKNESS:
                $id = Effect::WEAKNESS;
                $seconds = 90;
                break;
            default:
                return;
        }
        $ticks = (int) ($seconds * 20 * $strength);
        if($ticks >= 20){
            $entity->addEffect(Effect::getEffect($id)->setDuration($ticks));
        }
    }

}
