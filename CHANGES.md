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
