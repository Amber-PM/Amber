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

use pocketmine\math\Vector3;
use pocketmine\player\Player;
use function spl_object_id;

/**
 * Coordinates relative to each player of a selection.
 *
 * @internal
 */
final class PlayerPositions{

	/**
	 * @param Vector3[] $positions
	 * @phpstan-param array<int, Vector3> $positions
	 */
	public function __construct(
		private PlayerSelection $selection,
		private array $positions
	){}

	public function isFor(PlayerSelection $selection) : bool{
		return $this->selection === $selection;
	}

	public function get(Player $player) : Vector3{
		return $this->positions[spl_object_id($player)];
	}
}
