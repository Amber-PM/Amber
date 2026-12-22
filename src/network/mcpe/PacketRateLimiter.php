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

use pocketmine\network\PacketHandlingException;
use function hrtime;
use function intdiv;
use function min;

final class PacketRateLimiter{
	/**
	 * At most this many more packets can be received. If this reaches zero, any additional packets received will cause
	 * the player to be kicked from the server.
	 * This number is increased every tick up to a maximum limit, and decreased by one every time a packet is received.
	 */
	private int $budget;
	private int $lastUpdateTimeNs;
	private int $maxBudget;

	public function __construct(
		private string $name,
		private int $averagePerTick,
		int $maxBufferTicks,
		private int $updateFrequencyNs = 50_000_000,
	){
		$this->maxBudget = $this->averagePerTick * $maxBufferTicks;
		$this->budget = $this->maxBudget;
		$this->lastUpdateTimeNs = hrtime(true);
	}

	/**
	 * @throws PacketHandlingException if the rate limit has been exceeded
	 */
	public function decrement(int $amount = 1) : void{
		if($this->budget <= 0){
			$this->update();
			if($this->budget <= 0){
				throw new PacketHandlingException("Exceeded rate limit for \"$this->name\"");
			}
		}
		$this->budget -= $amount;
	}

	public function update() : void{
		$nowNs = hrtime(true);
		$timeSinceLastUpdateNs = $nowNs - $this->lastUpdateTimeNs;
		if($timeSinceLastUpdateNs > $this->updateFrequencyNs){
			$ticksSinceLastUpdate = intdiv($timeSinceLastUpdateNs, $this->updateFrequencyNs);
			/*
			 * If the server takes an abnormally long time to process a tick, add the budget for time difference to
			 * compensate. This ensures that backlogs during a large lag spike don't cause everyone to get kicked.
			 * As long as all the backlogged packets are processed before the next tick, everything should be OK for
			 * clients behaving normally.
			 * This only runs when the budget is spent, so the time difference also covers the time a client was quiet.
			 * The extra budget is limited so that it can't be saved up for a huge burst of packets.
			 */
			$this->budget = min($this->budget, $this->maxBudget) + min($this->maxBudget, $this->averagePerTick * 2 * $ticksSinceLastUpdate);
			$this->lastUpdateTimeNs = $nowNs;
		}
	}
}
