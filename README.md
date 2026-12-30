# PureEntities
  
Author(제작자): **[SW승원(milk0417)](https://github.com/milk0417)**  
  
Nukkit(Java Server) Version: [PureEntities-Nukkit](https://github.com/SW-Team/PureEntities)  
Sub Module: [EntityManager](https://github.com/milk0417/EntityManager)
    
**[NOTICE] This plug-in is not perfect, the entity may move abnormally (It was written in PHP7)**
  
PureEntities is a plugin for implement entities.  
The plugin provides Mob AIs like walking, auto-jumping, etc.  
  
PureEntities also has simple API for developers, such as **isMovement()** or **isWallCheck()**.  
See documentation page for details.  

### Method
  * PureEntities
    * public static function create(int|string $type, Position $pos, ...$args) : Entity
  * BaseEntity
    * public function isMovement() : bool
    * public function isFriendly() : bool
    * public function isWallCheck() : bool
    * public function setMovement(bool $value) : void
    * public function setFriendly(bool $value) : void
    * public function setWallCheck(bool $value) : void
  * Monster
    * public function getDamage(int $difficulty = null) : float
    * public function setDamage(float|float[] $damage, int $difficulty = null) : void
  * PigZombie
    * public function isAngry() : bool
    * public function setAngry(int $angry) : void

### Method Examples
``` php
foreach(EntityManager::getEntity() as $entity){
    $entity->setWallCheck(false);
    $entity->setMovement(!$entity->isMovement());

    if($entity instanceof Monster){
        $entity->setDamage(10);

        $entity->setMaxDamage(10);
        $entity->setMinDamage(10);
    }
}

$arrow = PureEntities::create("Arrow", $pos, $player, true);
$zombie = PureEntities::create("Zombie", $pos);
```
