<?php

namespace milk\pureentities\entity\projectile;

use pocketmine\math\Vector3;

class Aim{

    /**
     * Launch velocity (blocks per tick) that carries a projectile from $from to $to.
     * The server moves a projectile by its velocity each tick after taking $gravity off the
     * vertical part, so after t ticks it has moved t * v, minus gravity * t * (t + 1) / 2 downwards.
     *
     * @param float $speed  launch speed
     * @param float $spread random error, as a standard deviation of the direction (0 = perfect)
     */
    public static function solve(Vector3 $from, Vector3 $to, float $speed, float $gravity, float $spread = 0.0) : Vector3{
        $dx = $to->x - $from->x;
        $dy = $to->y - $from->y;
        $dz = $to->z - $from->z;

        // find the shortest flight time that needs no more than $speed
        $low = 0.0;
        $high = 1.0;
        while($high < 80 && self::needed($dx, $dy, $dz, $high, $gravity) > $speed){
            $low = $high;
            $high += 1.0;
        }
        if($high >= 80){
            // out of range: throw straight at it with the normal flight time
            $high = max(1.0, sqrt($dx * $dx + $dz * $dz) / $speed);
        }else{
            for($i = 0; $i < 20; $i++){
                $mid = ($low + $high) / 2;
                if(self::needed($dx, $dy, $dz, $mid, $gravity) > $speed){
                    $low = $mid;
                }else{
                    $high = $mid;
                }
            }
        }

        $motion = new Vector3($dx / $high, $dy / $high + $gravity * ($high + 1) / 2, $dz / $high);
        if($spread > 0){
            $length = sqrt($motion->x ** 2 + $motion->y ** 2 + $motion->z ** 2);
            $motion->x += self::gaussian() * $spread * $length;
            $motion->y += self::gaussian() * $spread * $length;
            $motion->z += self::gaussian() * $spread * $length;
        }
        return $motion;
    }

    private static function needed($dx, $dy, $dz, $ticks, $gravity) : float{
        $vy = $dy / $ticks + $gravity * ($ticks + 1) / 2;
        return sqrt(($dx / $ticks) ** 2 + $vy ** 2 + ($dz / $ticks) ** 2);
    }

    /** normally distributed random number (mean 0, deviation 1) */
    public static function gaussian() : float{
        $u = mt_rand(1, 1000000) / 1000000;
        $v = mt_rand(0, 1000000) / 1000000;
        return sqrt(-2 * log($u)) * cos(2 * M_PI * $v);
    }

}
