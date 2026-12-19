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

namespace pocketmine\event\player;

use pocketmine\block\Block;
use pocketmine\entity\Entity;
use pocketmine\item\Item;
use pocketmine\player\Player;

class PlayerClickEvent extends PlayerEvent{

	public const TARGET_AIR = 0;
	public const TARGET_BLOCK = 1;
	public const TARGET_ENTITY = 2;

	private Item $item;

	private function __construct(
		Player $player,
		private int $targetType,
		private ?Block $block,
		private ?Entity $entity
	){
		$this->player = $player;
		$this->item = $player->getInventory()->getItemInHand();
	}

	public static function air(Player $player) : self{
		return new self($player, self::TARGET_AIR, null, null);
	}

	public static function block(Player $player, Block $block) : self{
		return new self($player, self::TARGET_BLOCK, $block, null);
	}

	public static function entity(Player $player, Entity $entity) : self{
		return new self($player, self::TARGET_ENTITY, null, $entity);
	}

	public function getTargetType() : int{
		return $this->targetType;
	}

	public function getBlock() : ?Block{
		return $this->block;
	}

	public function getEntity() : ?Entity{
		return $this->entity;
	}

	public function getItem() : Item{
		return clone $this->item;
	}
}
