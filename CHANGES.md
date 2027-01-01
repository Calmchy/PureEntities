# Changes for MCPE 0.14 (Genisys-based server)

Based on [PureEntities](https://github.com/LeinneSW/PureEntities) by milk0417 / LeinneSW, commit 0e69aba (March 2016).

- Matched `entityBaseTick` and `ExplosionPrimeEvent` to the server's signatures.
- Added natural spawning (`task/AutoSpawnTask.php`).
- Mobs jump up 1-block steps.
- Golems only attack hostile mobs; snow golems throw from a distance.
- Creepers only target players.
- Added a melee attack animation.
- Fixed divide-by-zero errors when a mob stands on its target.

Build with `php -d phar.readonly=0 build.php`.

## 1.1

- Snow golems stop at the water's edge and walk out if pushed in; they no longer try to swim or wade after a target.
- Skeletons and snow golems aim at the body and allow for projectile drop, and only shoot with line of sight.
- Villagers run from zombies and attackers; when calm they stroll, pause, look around and watch nearby players.
- Zombies and zombie villagers are slower.
- Wolves hunt skeletons.
- Blazes rewritten: hover and approach, melee, charge then fire three small fireballs, cool down.
- Fixed mobs stalling in water just short of the bank.

## 1.2

- Skeletons shelter in water within 16 blocks during the day, stop burning there, and keep shooting.
- Skeletons run from wolves within 8 blocks.
- Blazes no longer melee or charge up to their target; they hold position and shoot.

## 1.3

- Skeleton (and snow golem) shots play the launch sound at an audible pitch.
- Creepers drop 0-2 gunpowder only.
- Zombies, zombie villagers and skeletons burn only in open sunlight: not at night, in shade, rain or water.
- Burning or drowning no longer freezes a mob's AI.
- Witches throw splash potions: slowness, poison, weakness or harming.

## 1.4

- Blazes take damage while touching water.
- Skeletons, snow golems and witches play the server's own bow/throw sound, sent from head height to nearby players.

## 1.5

Right-click (tap the button on) a mob to use the held item.

- Cows and mooshrooms: empty bucket gives milk; bowl on a mooshroom gives stew.
- Sheep: shears give 1-3 wool in the sheep's colour; wool regrows after the sheep eats grass. Natural colours and lambs that inherit them.
- Animals follow players holding their food, breed, and raise babies that follow adults and grow up in 20 minutes.
  - Cow, mooshroom, sheep: wheat. Pig: carrot, potato, beetroot. Chicken: seeds. Rabbit: carrot, golden carrot, dandelion.
  - Tamed wolf: meat. Tamed cat: raw fish or salmon.
- Wolves: tame with bones; follow, sit, teleport to the owner, defend the owner, heal with meat.
- Ocelots: flee players, can be tempted with raw fish, hunt chickens, take no fall damage; tame into cats. Creepers run from them.
- Witches drink healing, fire resistance, water breathing and swiftness potions, and resist magic damage.
- Fixed: a witch's slowness potion hitting a golem could crash the server.

## 1.6

- Mob interactions accept the button tap and "use in air" on the mob being looked at.
- Inventory is resent after an interaction; repeat taps are ignored.
- Interaction logging (PureEntities::DEBUG).

## 1.7

- Tamed wolves and cats no longer send the owner name to the client (suspected client crash).

## 1.8

- Owners toggle sit/follow by tapping or hitting their pet; no damage is done.
- Tamed pets show a name label with their state.

## 1.9

- Breeding shows heart particles.
- Tamed pets send the owner name again, for the Sit/Stand button (experimental).
- Added comments to the main classes.

## 1.10

- Ground mobs no longer swim to the nearest bank; they keep heading for their target, slowed by water drag, and bob at the surface.
- Iron golems and snow golems sink and walk along the bottom (snow golems still head for a bank).
- No fall damage when landing in water.
- Fixed mobs staying pressed against a wall in water.

## 1.11

- Fixed a startup crash in 1.10: a property name clashed with one in Wolf.

## 1.12

- Chickens glide with 0.6 damping, including after a jump, and send motion while falling.
- The baby flag is sent as a byte.

## 1.13

- Shears turn an adult mooshroom into a cow and drop 5 red mushrooms.
- Mooshrooms are the same size as cows.

## 1.14

- Bats now work: registered with the correct id, fluttery flight, hanging under ceilings, waking near players, escaping water.

## 1.15

- Rabbits hop with pauses, flee from attackers and have coat colours.
- Fixed a witch crash: the swiftness potion used a constant the server does not have.

## 1.16

- Creepers stand still while the fuse is lit (30 ticks). It lights within 3 blocks and dies down past 7 blocks or out of sight.
- Creepers send swell metadata and play a fuse hiss.
- Flint and steel lights a creeper.
- Powered creepers explode with double force; unpowered ones are no longer read as powered.
- A creeper exploding in water leaves blocks intact.

## 1.17

- Particle effects while a creeper charges and when it explodes, plus an explosion sound.

## 1.18

- Removed the creeper charge particles; the "no AI" flag is lifted while the fuse is lit so the client can animate it.
- Skeletons shelter from daylight under any overhead block (trees, overhangs, caves) as well as in water, whichever is nearest.

## 1.19

- Skeleton arrows start up to 0.9 blocks forward, so crowded skeletons can shoot.
- A skeleton hit by another skeleton's arrow fights back.

## 1.20

- Shears take a snow golem's pumpkin and drop it.
- Snow golems have 4 health and move slower.

## 1.21

- Snow golems drop 0-15 snowballs however they die.

## 1.22

- Endermen refuse all projectile damage, knockback and fire, and teleport away, also just before impact.
- Endermen teleport out of water and rain, only onto dry solid ground with 3 blocks of air.

## 1.23

- Endermen are neutral: they only turn on whoever stares at their head or hits them.
- Angry endermen send screaming metadata, teleport to distant or hidden enemies and hit and run.

## 1.24

- Endermen: land on the floor's real surface, lose knockback on teleport and are resent to clients afterwards.
- Endermen: walk slowly when calm (with the client's "no AI" flag off) and chase much faster.
- Endermen: pick up, carry and put down blocks; the held block is saved.
- Endermen: ghast cry when provoked (0.14 has no enderman scream).
- Endermen: in water or rain they teleport every half second instead of every tick.

## 1.25

- Endermen step up one block instead of jumping, and only where the whole body fits.
- Endermen keep "no AI" on, so the client no longer moves them by itself.
- Endermen: no more ghast cry; chase faster and at the same speed in every direction.

## 1.26

- Endermen teleport to a random spot 6-16 blocks from their enemy, not right beside it, and then run in.
- Stepping up a block no longer counts as being stuck.

## 1.27

- Slimes are now registered and replace the server's own.
- They hop (never slide), float and hop in water, and come from a spawn egg in sizes 1, 2 and 4.
- Hitbox, health, damage and knockback follow the size; slimes split into 2-4 smaller ones.

## 1.28

- Slimes no longer click when they hop, land or attack. PopSound sends LevelEvent 1001 (a click), and no slime sound was found in the Genisys 0.14 server code.

## 1.29

- Magma cubes are now registered. Sizes 1, 2 and 4: higher, rarer hops, contact damage at every size, natural armor, splitting and magma cream.
- Immune to fire, lava and fall damage; bob and hop out of lava; flame and lava particles on landing; no sound.

## 1.30

- Slimes and magma cubes all use the same animation settings: client "no AI" off, velocity sent at takeoff and landing.
- Removed the "test 1" to "test 4" labels, including ones already saved on mobs.
- Removed debug console logging.

## 1.31

- Spiders (and cave spiders) are neutral at light 12 or more, hostile at 11 or less, and retaliate when hit. Follow range 16.
- They climb walls, leap at close targets with a cooldown, and are immune to poison.
- They stroll, pause, look around and watch nearby players. Melee attacks once per second.

## 1.32

- Spider light: block light and time/weather-adjusted sky light. Shade near open sky counts as lit in daytime; rain and thunder darken.
- Spiders check light at the moment of picking a target and scan every 4 ticks.
- A newly provoked or newly spawned spider can bite at once; spiders also bite while knocked back.
- Leaps stop moving forward once the target is in reach.

## 1.33

- Spiders and cave spiders chase at 4.8 blocks per second in every direction and stroll at 2.
- Slower leap, so it no longer outpaces a sprinting player.
- Spiders look for a target every tick.
- Cave spiders poison on normal (7 s) and hard (15 s); hitbox is now 0.7 x 0.5.

## 1.34

- Spiders and cave spiders are slower: chase 3 blocks per second, stroll 1.4, shorter leap.
- Targets are picked up after at most half a second.
- An unprovoked spider gives up its chase after a few seconds in bright light.

## 1.35

- Spiders and cave spiders climb more slowly.

## 1.36

- Spiders and cave spiders have a shorter bite and cannot bite a target standing a full block higher.

## Spider climbing fix

- Spiders keep climbing when the player is at or over the edge above them.
- Spiders walk off an edge to reach a player below, and crawl down the wall without fall damage.
- Spiders no longer back away from a high ledge when the player is below.

## 1.37

- Restored the 1.15 behaviour for feeding, breeding, shearing and taming: only an owner's hit on their own pet counts as a tap, and animals and wolves keep the "no AI" flag (chickens and rabbits still turn it off).

## 1.38

- Fixed: the plugin was disabled at startup (EntityCombustByEntityEvent has no handler list), so feeding, breeding, shearing, taming and every other event did nothing.
- Fixed: rabbits crashed the world tick (missing startPanic()).
- Fixed: mob spawners never noticed a player nearby (wrong Player import).

## 1.39

- Fixed: client force-quit when loading plugin (removed unknown NETWORK_ID entities: Witch=45, FireBall=85, SmallFireBall=94 which don't exist in 0.14.x protocol).
- Fixed: entities passing through 1-block high gaps instead of climbing (WalkingEntity::checkJump() now checks full vertical range from feet to head at 16 points along path, preventing diagonal corner-squeezing).
- Fixed: Iron Golem hitbox too small (0.3 wide) making it easily killed - corrected to vanilla 1.4×1.4×2.7 with attack reach 1.0.
- Fixed: Iron Golem knockback immunity for entity attacks/projectiles (still takes damage, retargets attacker like Skeleton).
- Fixed: Iron Golem speed boost (1.0 vs 0.6) when chasing hostile mobs.
- Fixed: Iron Golem attack animation stuck after target dies (added isAlive() check).
- Fixed: Iron Golem only excludes tamed wolves from targets (wild/angry wolves still targeted).
- Fixed: Creeper explosion crashes 0.14.3 client (HugeExplodeParticle/LargeExplodeParticle don't exist - replaced with basic ExplodeParticle).
- Fixed: Creeper swell metadata (DATA_SWELL, DATA_SWELL_OLD, DATA_SWELL_DIRECTION) crashes 0.14.x client - disabled metadata animation, internal fuse still works.
- Fixed: Creeper only targets Players (not Iron Golems/Snow Golems), retaliates when hit by golems.
- Fixed: Creeper stops movement and clears wandering target when fuse lit, then explodes after ~1.5s.
- Fixed: Spider hitbox corrected to vanilla 1.4×1.4×0.9 (was 0.3×0.9 making bite range broken).
- Fixed: All 21 entity dimensions updated to match Genisys vanilla (CaveSpider, Enderman, Silverfish, SnowGolem, Wolf, Blaze, Ghast, Chicken, Cow, Mooshroom, Ocelot, Pig, Rabbit, Sheep, Villager, Bat, Zombie, ZombieVillager, PigZombie, Skeleton, Spider).
- Fixed: BaseEntity incorrectly set DATA_NO_AI=1 flag - entities have custom AI.
- Added: geniapi: "1.7.3" for Genisys 0.14.x compatibility.
