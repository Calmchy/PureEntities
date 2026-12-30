<?php

namespace milk\pureentities\task;

use pocketmine\Player;
use pocketmine\plugin\Plugin;
use pocketmine\scheduler\PluginTask;

/** resends the inventory after a mob interaction, so the client shows the new item at once */
class InventorySyncTask extends PluginTask{

    private $player;

    public function __construct(Plugin $owner, Player $player){
        parent::__construct($owner);
        $this->player = $player;
    }

    public function onRun($currentTick){
        if($this->player->isOnline()){
            $inventory = $this->player->getInventory();
            $inventory->sendContents($this->player);
            $inventory->sendHeldItem($this->player);
        }
    }
}
