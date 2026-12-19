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

namespace pocketmine\network\mcpe\convert;

use pocketmine\block\Block;
use pocketmine\block\Fence;
use pocketmine\block\FenceGate;
use pocketmine\block\RuntimeBlockStateRegistry;
use pocketmine\block\Stair;
use pocketmine\block\Thin;
use pocketmine\block\utils\StairShape;
use pocketmine\block\utils\SupportType;
use pocketmine\block\Wall;
use pocketmine\math\Facing;

final class BlockConnections{
	public const NORTH = 1;
	public const SOUTH = 2;
	public const EAST = 4;
	public const WEST = 8;

	public const CORNER_NONE = 0;
	public const CORNER_INNER_LEFT = 1;
	public const CORNER_INNER_RIGHT = 2;
	public const CORNER_OUTER_LEFT = 3;
	public const CORNER_OUTER_RIGHT = 4;

	private const SIDES = [
		Facing::NORTH => self::NORTH,
		Facing::SOUTH => self::SOUTH,
		Facing::EAST => self::EAST,
		Facing::WEST => self::WEST,
	];

	/**
	 * @var bool[]
	 * @phpstan-var array<int, bool>
	 */
	private static array $connectable = [];

	private function __construct(){}

	public static function isConnectable(int $stateId) : bool{
		return self::$connectable[$stateId] ??= self::isConnectableBlock(RuntimeBlockStateRegistry::getInstance()->fromStateId($stateId));
	}

	private static function isConnectableBlock(Block $block) : bool{
		return $block instanceof Fence || $block instanceof Thin || $block instanceof Stair;
	}

	/**
	 * @phpstan-param \Closure(int, int) : int $getStateId
	 */
	public static function getVariant(int $stateId, \Closure $getStateId) : int{
		$registry = RuntimeBlockStateRegistry::getInstance();
		$block = $registry->fromStateId($stateId);
		if($block instanceof Stair){
			return match(self::getStairShape($block, 0, 0, $getStateId)){
				StairShape::STRAIGHT => self::CORNER_NONE,
				StairShape::INNER_LEFT => self::CORNER_INNER_LEFT,
				StairShape::INNER_RIGHT => self::CORNER_INNER_RIGHT,
				StairShape::OUTER_LEFT => self::CORNER_OUTER_LEFT,
				StairShape::OUTER_RIGHT => self::CORNER_OUTER_RIGHT,
			};
		}

		if(!$block instanceof Fence && !$block instanceof Thin){
			return 0;
		}

		$variant = 0;
		foreach(self::SIDES as $facing => $bit){
			[$x, , $z] = Facing::OFFSET[$facing];
			$side = $registry->fromStateId($getStateId($x, $z));
			if($side instanceof Stair){
				$side->setShape(self::getStairShape($side, $x, $z, $getStateId));
			}
			$joins = $block instanceof Fence ?
				$side instanceof $block || $side instanceof FenceGate :
				$side instanceof Thin || $side instanceof Wall;
			if($joins || $side->getSupportType(Facing::opposite($facing)) === SupportType::FULL){
				$variant |= $bit;
			}
		}

		return $variant;
	}

	/**
	 * @phpstan-param \Closure(int, int) : int $getStateId
	 */
	private static function getStairShape(Stair $stair, int $x, int $z, \Closure $getStateId) : StairShape{
		$facing = $stair->getFacing();
		$clockwise = Facing::rotateY($facing, true);

		foreach([[$facing, true], [Facing::opposite($facing), false]] as [$direction, $outer]){
			[$offsetX, , $offsetZ] = Facing::OFFSET[$direction];
			$side = RuntimeBlockStateRegistry::getInstance()->fromStateId($getStateId($x + $offsetX, $z + $offsetZ));
			if($side instanceof Stair && $side->isUpsideDown() === $stair->isUpsideDown() && Facing::axis($side->getFacing()) !== Facing::axis($facing)){
				$right = $side->getFacing() === $clockwise;
				if($outer){
					return $right ? StairShape::OUTER_RIGHT : StairShape::OUTER_LEFT;
				}
				return $right ? StairShape::INNER_RIGHT : StairShape::INNER_LEFT;
			}
		}

		return StairShape::STRAIGHT;
	}
}
