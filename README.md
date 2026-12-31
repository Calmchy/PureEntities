# PureEntities for MCPE 0.14

Mob AI plugin for Genisys-based Minecraft PE 0.14 servers (PHP 7).

Based on [PureEntities](https://github.com/LeinneSW/PureEntities) by milk0417 (LeinneSW), modified for MCPE 0.14.

## Features

- Animals: bats, chickens, cows, mooshrooms, ocelots, pigs, rabbits, sheep and villagers.
- Monsters: zombies, skeletons, spiders, creepers, endermen, slimes, magma cubes, blazes, ghasts, witches and more.
- Iron golems and snow golems.
- Natural spawning near players.
- Milking, shearing, breeding and taming.
- Wolves and cats that follow or sit.

See [CHANGES.md](CHANGES.md) for the full history.

## Install

```
git clone https://github.com/Calmchy/PureEntities.git
cd PureEntities
php -d phar.readonly=0 build.php
```

Copy the new `.phar` into your server's `plugins` folder, remove any older PureEntities `.phar`, and restart.

## Natural spawning

Cows, pigs, sheep and chickens spawn on grass. Zombies, skeletons, spiders and creepers spawn at night. Zombie pigmen, ghasts and blazes spawn in the world named `nether`.

Limits are set in `src/milk/pureentities/task/AutoSpawnTask.php`.

## Credits and license

Original plugin by milk0417 (LeinneSW) and contributors. Licensed under LGPL-3.0; see [LICENSE](LICENSE).
