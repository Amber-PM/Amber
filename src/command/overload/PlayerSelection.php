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

namespace pocketmine\command\overload;

use pocketmine\player\Player;

final class PlayerSelection{

	/**
	 * @param Player[] $players
	 * @phpstan-param non-empty-list<Player> $players
	 */
	public function __construct(private array $players){}

	/**
	 * @return Player[]
	 * @phpstan-return non-empty-list<Player>
	 */
	public function getPlayers() : array{ return $this->players; }
}