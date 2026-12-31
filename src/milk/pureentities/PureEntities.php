<?php

namespace milk\pureentities;

use pocketmine\event\player\PlayerAnimationEvent;
use milk\pureentities\entity\animal\flying\Bat;
use milk\pureentities\entity\animal\walking\Chicken;
use milk\pureentities\entity\animal\walking\Cow;
use milk\pureentities\entity\animal\walking\Mooshroom;
use milk\pureentities\entity\animal\walking\Ocelot;
use milk\pureentities\entity\animal\walking\Pig;
use milk\pureentities\entity\animal\walking\Rabbit;
use milk\pureentities\entity\animal\walking\Sheep;
use milk\pureentities\entity\monster\flying\Blaze;
use milk\pureentities\entity\monster\jumping\MagmaCube;
use milk\pureentities\entity\monster\jumping\Slime;
use milk\pureentities\entity\monster\flying\Ghast;
use milk\pureentities\entity\monster\walking\CaveSpider;
use milk\pureentities\entity\monster\walking\Creeper;
use milk\pureentities\entity\monster\walking\Enderman;
use milk\pureentities\entity\monster\walking\IronGolem;
use milk\pureentities\entity\monster\walking\PigZombie;
use milk\pureentities\entity\monster\walking\Silverfish;
use milk\pureentities\entity\monster\walking\Skeleton;
use milk\pureentities\entity\monster\walking\SnowGolem;
use milk\pureentities\entity\monster\walking\Spider;
use milk\pureentities\entity\monster\walking\Wolf;
use milk\pureentities\entity\monster\walking\Zombie;
use milk\pureentities\entity\monster\walking\ZombieVillager;
use milk\pureentities\entity\monster\walking\Witch;
use milk\pureentities\entity\animal\walking\Villager;
use milk\pureentities\entity\projectile\FireBall;
use milk\pureentities\entity\projectile\SmallFireBall;
use milk\pureentities\entity\projectile\WitchPotion;
use milk\pureentities\tile\Spawner;
use milk\pureentities\entity\BaseEntity;
use pocketmine\block\Air;
use pocketmine\entity\Creature;
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\event\entity\EntityCombustByEntityEvent;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\event\server\DataPacketReceiveEvent;
use pocketmine\network\protocol\InteractPacket;
use pocketmine\Player;
use pocketmine\entity\Entity;
use pocketmine\event\block\BlockBreakEvent;
use pocketmine\event\block\BlockPlaceEvent;
use pocketmine\event\Listener;
use pocketmine\event\player\PlayerInteractEvent;
use pocketmine\item\Item;
use pocketmine\level\Location;
use pocketmine\level\Position;
use pocketmine\math\Vector3;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\DoubleTag;
use pocketmine\nbt\tag\IntTag;
use pocketmine\nbt\tag\ListTag;
use pocketmine\nbt\tag\FloatTag;
use pocketmine\nbt\tag\StringTag;
use pocketmine\plugin\PluginBase;
use pocketmine\tile\Tile;
use pocketmine\utils\TextFormat;
use pocketmine\block\Block;

/**
 * Plugin entry point: registers the mobs, starts auto spawning and handles
 * player interactions (tap a mob to feed, tame, shear or milk it).
 */
class PureEntities extends PluginBase implements Listener{

    public function onLoad(){
        $classes = [
            Bat::class,
            Blaze::class,
            CaveSpider::class,
            Chicken::class,
            Cow::class,
            Creeper::class,
            Enderman::class,
            Ghast::class,
            IronGolem::class,
            MagmaCube::class,
            Mooshroom::class,
            Ocelot::class,
            Pig::class,
            PigZombie::class,
            Rabbit::class,
            Sheep::class,
            Silverfish::class,
            Skeleton::class,
            Slime::class,
            SnowGolem::class,
            Spider::class,
            Wolf::class,
            Zombie::class,
            ZombieVillager::class,
            Villager::class,
            Witch::class,
            FireBall::class,
            SmallFireBall::class
        ];
        foreach($classes as $name){
            Entity::registerEntity($name);
            if(
                $name == IronGolem::class
                || $name == FireBall::class
                || $name == SmallFireBall::class
                || $name == SnowGolem::class
                || $name == ZombieVillager::class
            ){
                continue;
            }
            $item = Item::get(Item::SPAWN_EGG, $name::NETWORK_ID);
            if(!Item::isCreativeItem($item)){
                Item::addCreativeItem($item);
            }
        }

        // no network id of its own, so it does not replace the server's thrown potion
        Entity::registerEntity(WitchPotion::class, true);

        Tile::registerTile(Spawner::class);

        $this->getServer()->getLogger()->info(TextFormat::GOLD . "[PureEntities]All entities were registered");
    }

    public function onEnable(){
        // register again so these replace the server's own AI-less Villager and Witch
        Entity::registerEntity(Villager::class, true);
        Entity::registerEntity(Witch::class, true);
        Entity::registerEntity(Slime::class, true);
        Entity::registerEntity(MagmaCube::class, true);

        $this->getServer()->getPluginManager()->registerEvents($this, $this);
        $this->getServer()->getScheduler()->scheduleRepeatingTask(new \milk\pureentities\task\AutoSpawnTask($this), 200);
        $this->getServer()->getLogger()->info(TextFormat::GOLD . "[PureEntities]Plugin has been enabled");
    }

    public function onDisable(){
        $this->getServer()->getLogger()->info(TextFormat::GOLD . "[PureEntities]Plugin has been disabled");
    }

    public static function create($type, Position $source, ...$args){
        $chunk = $source->getLevel()->getChunk($source->x >> 4, $source->z >> 4, true);
        if(!$chunk->isGenerated()){
            $chunk->setGenerated();
        }
        if(!$chunk->isPopulated()){
            $chunk->setPopulated();
        }

        $nbt = new CompoundTag("", [
            "Pos" => new ListTag("Pos", [
                new DoubleTag("", $source->x),
                new DoubleTag("", $source->y),
                new DoubleTag("", $source->z)
            ]),
            "Motion" => new ListTag("Motion", [
                new DoubleTag("", 0),
                new DoubleTag("", 0),
                new DoubleTag("", 0)
            ]),
            "Rotation" => new ListTag("Rotation", [
                new FloatTag("", $source instanceof Location ? $source->yaw : 0),
                new FloatTag("", $source instanceof Location ? $source->pitch : 0)
            ]),
        ]);
        return Entity::createEntity($type, $chunk, $nbt, ...$args);
    }

    /** set to false to stop logging interactions to the console */
    const DEBUG = true;

    /** @var int[] server tick of each player's last mob interaction */
    private $lastInteract = [];

    /** arm swing: also counts as a hit, even if the game did not target the fireball */
    public function PlayerAnimationEvent(PlayerAnimationEvent $ev){
        $this->deflectFireBall($ev->getPlayer());
    }

    private function deflectFireBall($player, $target = null) : bool{
        if(!$player->spawned || !$player->isAlive() || $player->isSpectator()){
            return false;
        }
        // exact class: blaze fireballs (SmallFireBall) are not returned
        if($target === null || get_class($target) !== FireBall::class){
            $target = null;
            $look = $player->getDirectionVector();
            foreach($player->getLevel()->getEntities() as $entity){
                if(get_class($entity) !== FireBall::class){
                    continue;
                }
                $dx = $entity->x - $player->x;
                $dy = $entity->y - ($player->y + $player->getEyeHeight());
                $dz = $entity->z - $player->z;
                $distance = sqrt($dx * $dx + $dy * $dy + $dz * $dz);
                // how far along the line of sight, and how far off it
                $along = $dx * $look->x + $dy * $look->y + $dz * $look->z;
                $off = sqrt(max(0, $distance * $distance - $along * $along));
                if($distance <= 3 || ($distance <= 8 && $along > 0 && $off <= 2)){
                    $target = $entity;
                    break;
                }
            }
        }
        if($target === null || $target->closed || $target->isOwnedBy($player) || $player->distanceSquared($target) > 100){
            return false;
        }
        $target->deflect($player);
        return true;
    }

    /**
     * right-click on a mob: feed, tame, sit, shear, milk.
     * Accepts the button packet (InteractPacket) and, as a fallback, "use item in air" while looking at a mob.
     * Packets are matched by their fields, so a different packet class name on the server does not matter.
     */
    public function DataPacketReceiveEvent(DataPacketReceiveEvent $ev){
        $packet = $ev->getPacket();

        // hitting or tapping at a ghast fireball sends it back
        $attack = isset($packet->target) && isset($packet->action) && $packet->action === 2;
        $swing = isset($packet->face) && ($packet->face === 255 || $packet->face === -1);
        if(!$ev->isCancelled() && ($attack || $swing)){
            $player = $ev->getPlayer();
            $target = $attack ? $player->getLevel()->getEntity($packet->target) : null;
            if($this->deflectFireBall($player, $target)){
                $ev->setCancelled();
                return;
            }
        }

        $isButton = isset($packet->target) && isset($packet->action);
        $isUse = isset($packet->face) && ($packet->face === 255 || $packet->face === -1);
        if($ev->isCancelled() || (!$isButton && !$isUse)){
            return;
        }
        $player = $ev->getPlayer();
        if(!$player->spawned || !$player->isAlive() || $player->isSpectator()){
            return;
        }
        $item = $player->getInventory()->getItemInHand();
        $this->debug(get_class($packet) . ($isButton ? " action=" . $packet->action . " target=" . $packet->target : " use-in-air") . " item=" . $item->getId() . ":" . $item->getDamage());

        // action 2 is an attack, 3 is leaving a vehicle
        if($isButton && $packet->action === 3){
            return;
        }
        if($isButton && $packet->action === 2){
            // an owner's hit on their own pet counts as a tap (sit / follow), so the pet takes no damage
            $pet = $player->getLevel()->getEntity($packet->target);
            // flint and steel tapped on a creeper lights it instead of hitting it
            $ignite = $pet instanceof Creeper && $item->getId() === Item::FLINT_STEEL;
            // likewise shears on a snow golem that still has its pumpkin
            $shear = $pet instanceof SnowGolem && !$pet->isSheared() && $item->getId() === Item::SHEARS;
            if(!$ignite && !$shear && (!($pet instanceof BaseEntity) || !method_exists($pet, "isTamed") || !$pet->isTamed() || !$pet->isOwner($player))){
                return;
            }
            $ev->setCancelled();
        }
        $name = $player->getName();
        $tick = $this->getServer()->getTick();
        if(isset($this->lastInteract[$name]) && $tick - $this->lastInteract[$name] < 8){
            // the same tap again: stop it from drinking the new milk or using the item twice
            $ev->setCancelled();
            return;
        }
        $entity = $isButton ? $player->getLevel()->getEntity($packet->target) : $this->getLookedAtMob($player);
        if(!($entity instanceof BaseEntity) || $entity->closed || !$entity->isAlive() || $player->distanceSquared($entity) > 64){
            $this->debug("no mob found for this tap");
            return;
        }
        $used = $entity->onInteract($player, $item);
        $this->debug($entity->getName() . ($used ? " used the item" : " ignored the item"));
        if($used){
            $this->lastInteract[$name] = $tick;
            $ev->setCancelled();
            $this->getServer()->getScheduler()->scheduleDelayedTask(new \milk\pureentities\task\InventorySyncTask($this, $player), 2);
        }
    }

    private function getLookedAtMob(Player $player){
        $start = new Vector3($player->x, $player->y + $player->getEyeHeight(), $player->z);
        $end = $start->add($player->getDirectionVector()->multiply(5));
        $best = null;
        $near = PHP_INT_MAX;
        foreach($player->getLevel()->getEntities() as $entity){
            if(!($entity instanceof BaseEntity) || $entity->closed || !$entity->isAlive()){
                continue;
            }
            $hit = $entity->getBoundingBox()->grow(0.3, 0.3, 0.3)->calculateIntercept($start, $end);
            if($hit !== null && $start->distanceSquared($entity) < $near){
                $near = $start->distanceSquared($entity);
                $best = $entity;
            }
        }
        return $best;
    }

    private function debug(string $message){
        if(self::DEBUG){
            $this->getServer()->getLogger()->info("[PureEntities:debug] " . $message);
        }
    }

    /** a burning projectile must not set an enderman alight: the server does this apart from the damage */
    public function EntityCombustByEntityEvent(EntityCombustByEntityEvent $ev){
        if($ev->getEntity() instanceof Enderman && $ev->getCombuster() instanceof \pocketmine\entity\Projectile){
            $ev->setCancelled();
        }
    }

    /**
     * tamed wolves defend their owner and join the owner's fights
     *
     * @priority MONITOR
     * @ignoreCancelled true
     */
    public function EntityDamageEvent(EntityDamageEvent $ev){
        if(!($ev instanceof EntityDamageByEntityEvent)){
            return;
        }
        $victim = $ev->getEntity();
        $attacker = $ev->getDamager();
        if($victim instanceof Player && $attacker instanceof Creature){
            $this->alertWolves($victim, $attacker);
        }
        if($attacker instanceof Player && $victim instanceof Creature){
            $this->alertWolves($attacker, $victim);
        }
    }

    private function alertWolves(Player $owner, Creature $enemy){
        foreach($owner->getLevel()->getEntities() as $entity){
            if($entity instanceof Wolf && $entity->isTamed() && $entity->isOwner($owner) && $entity->distanceSquared($owner) <= 1024){
                $entity->setEnemy($enemy);
            }
        }
    }

    public function PlayerInteractEvent(PlayerInteractEvent $ev){
        if($ev->getFace() == 255 || $ev->getAction() != PlayerInteractEvent::RIGHT_CLICK_BLOCK){
            return;
        }

        $item = $ev->getItem();
        $block = $ev->getBlock();
        if($item->getId() === Item::SPAWN_EGG && $block->getId() == Item::MONSTER_SPAWNER){
            $ev->setCancelled();

            $tile = $block->level->getTile($block);
            if($tile != null && $tile instanceof Spawner){
                $tile->setSpawnEntityType($item->getDamage());
            }else{
                if($tile != null){
                    $tile->close();
                }
                $nbt = new CompoundTag("", [
                    new StringTag("id", Tile::MOB_SPAWNER),
                    new IntTag("EntityId", $item->getId()),
                    new IntTag("x", $block->x),
                    new IntTag("y", $block->y),
                    new IntTag("z", $block->z),
                ]);
                new Spawner($block->getLevel()->getChunk((int) $block->x >> 4, (int) $block->z >> 4), $nbt);
            }
        }
    }

    public function BlockPlaceEvent(BlockPlaceEvent $ev){
        if($ev->isCancelled()){
            return;
        }

        $block = $ev->getBlock();
        if($block->getId() == Item::JACK_O_LANTERN || $block->getId() == Item::PUMPKIN){
            if(
                $block->getSide(Vector3::SIDE_DOWN)->getId() == Item::SNOW_BLOCK
                && $block->getSide(Vector3::SIDE_DOWN, 2)->getId() == Item::SNOW_BLOCK
            ){
                for($y = 1; $y < 3; $y++){
                    $block->getLevel()->setBlock($block->add(0, -$y, 0), new Air());
                }
                $entity = PureEntities::create("SnowGolem", Position::fromObject($block->add(0.5, -2, 0.5), $block->level));
                if($entity != null){
                    $entity->spawnToAll();
                }
                $ev->setCancelled();
            }elseif(
                $block->getSide(Vector3::SIDE_DOWN)->getId() == Item::IRON_BLOCK
                && $block->getSide(Vector3::SIDE_DOWN, 2)->getId() == Item::IRON_BLOCK
            ){
                $first = $block->getSide(Vector3::SIDE_EAST);
                $second = $block->getSide(Vector3::SIDE_EAST);
                if(
                    $first->getId() == Item::IRON_BLOCK
                    && $second->getId() == Item::IRON_BLOCK
                ){
                    $block->getLevel()->setBlock($first, new Air());
                    $block->getLevel()->setBlock($second, new Air());
                }else{
                    $first = $block->getSide(Vector3::SIDE_NORTH);
                    $second = $block->getSide(Vector3::SIDE_SOUTH);
                    if(
                        $first->getId() == Item::IRON_BLOCK
                        && $second->getId() == Item::IRON_BLOCK
                    ){
                        $block->getLevel()->setBlock($first, new Air());
                        $block->getLevel()->setBlock($second, new Air());
                    }else{
                        return;
                    }
                }

                if($second != null){
                    $entity = PureEntities::create("IronGolem", Position::fromObject($block->add(0.5, -2, 0.5), $block->level));
                    if($entity != null){
                        $entity->spawnToAll();
                    }

                    $block->getLevel()->setBlock($entity, new Air());
                    $block->getLevel()->setBlock($block->add(0, -1, 0), new Air());
                    $ev->setCancelled();
                }
            }
        }
    }

    public function BlockBreakEvent(BlockBreakEvent $ev){
        if($ev->isCancelled()){
            return;
        }

        $block = $ev->getBlock();
        if(
            (
                $block->getId() == Block::STONE
                or $block->getId() == Block::STONE_WALL
                or $block->getId() == Block::STONE_BRICK
                or $block->getId() == Block::STONE_BRICK_STAIRS
            ) && ($block->level->getBlockLightAt((int) $block->x, (int) $block->y, (int) $block->z) < 12 and mt_rand(1, 5) < 2)
        ){
            $entity = PureEntities::create("Silverfish", $block);
            if($entity != null){
                $entity->spawnToAll();
            }
        }
    }

}
