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

namespace pocketmine\event\fixtures;

use pocketmine\event\EventHandler;
use pocketmine\event\EventPriority;
use pocketmine\event\Listener;

class TestAttributedListener implements Listener{
	public int $calls = 0;

	#[EventHandler(priority: EventPriority::MONITOR)]
	public function onEvent(TestConcreteEvent $event) : void{
		++$this->calls;
	}
}
