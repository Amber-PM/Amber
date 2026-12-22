<?php

/*
 *
 *     _             _               
 *    / \   _ __ ___ | |__   ___ _ __ 
 *   / _ \ | '_ ` _ \| '_ \ / _ \ '__|
 *  / ___ \| | | | | | |_) |  __/ |   
 * /_/   \_\_| |_| |_|_.__/ \___|_|   
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * @author AmberPM Team
 * @link https://github.com/Amber-PM/Amber
 *
 *
 */

declare(strict_types=1);

namespace pocketmine\network\mcpe;

use PHPUnit\Framework\TestCase;
use pocketmine\network\PacketHandlingException;
use function hrtime;

final class PacketRateLimiterTest extends TestCase{

	private static function countAccepted(int $quietSeconds) : int{
		$limiter = new PacketRateLimiter("test", 2, 100, 3_600_000_000_000);
		$frequency = new \ReflectionProperty($limiter, "updateFrequencyNs");
		$lastUpdate = new \ReflectionProperty($limiter, "lastUpdateTimeNs");
		$frequency->setValue($limiter, 50_000_000);
		$lastUpdate->setValue($limiter, hrtime(true) - $quietSeconds * 1_000_000_000);
		$accepted = 0;
		try{
			while($accepted < 10_000){
				$limiter->decrement();
				++$accepted;
			}
		}catch(PacketHandlingException){
		}
		return $accepted;
	}

	public function testQuietClientCannotSaveUpBudget() : void{
		self::assertLessThanOrEqual(420, self::countAccepted(600));
	}

	public function testBacklogOfLagSpikeIsAccepted() : void{
		self::assertGreaterThanOrEqual(400, self::countAccepted(5));
	}
}
