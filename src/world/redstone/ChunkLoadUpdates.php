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

namespace pocketmine\world\redstone;

use pocketmine\block\Block;
use pocketmine\block\Button;
use pocketmine\block\Door;
use pocketmine\block\FenceGate;
use pocketmine\block\Note;
use pocketmine\block\RedstoneComparator;
use pocketmine\block\RedstoneLamp;
use pocketmine\block\RedstoneRepeater;
use pocketmine\block\RedstoneTorch;
use pocketmine\block\RedstoneWire;
use pocketmine\block\RuntimeBlockStateRegistry;
use pocketmine\block\SimplePressurePlate;
use pocketmine\block\Trapdoor;
use pocketmine\block\WeightedPressurePlate;
use pocketmine\world\format\Chunk;
use pocketmine\world\format\SubChunk;
use pocketmine\world\World;
use function count;

/**
 * Timers and the power seen by doors are not saved, so the blocks which depend on them are checked again when their
 * chunk loads. Blocks near a chunk border wait until the chunks they can take power from are loaded too.
 */
final class ChunkLoadUpdates{
	/** Blocks away from which a component can depend on others to know its power. */
	private const REACH = 3;

	private const IGNORE = 0;
	private const COMPONENT = 1;
	private const UPDATE = 2;
	private const RECORD_POWER = 3;
	private const WIRE = 4;

	/** @var array<int, int> */
	private static array $actions = [];

	/** @var array<int, array<int, array<int, bool>>> missing chunk => chunk of the block => block => only record its power */
	private array $waiting = [];
	/** @var array<int, true> chunks whose doors have had their power recorded */
	private array $recorded = [];

	public function __construct(private RedstoneEngine $engine, private World $world){}

	public function clear() : void{
		$this->waiting = [];
		$this->recorded = [];
	}

	private static function getAction(int $stateId) : int{
		return self::$actions[$stateId] ??= self::findAction(RuntimeBlockStateRegistry::getInstance()->fromStateId($stateId));
	}

	private static function findAction(Block $block) : int{
		if(($block instanceof Door && !$block->isTop()) || $block instanceof Trapdoor || $block instanceof FenceGate || $block instanceof Note){
			return self::RECORD_POWER;
		}
		if(
			$block instanceof RedstoneRepeater ||
			$block instanceof RedstoneComparator ||
			$block instanceof RedstoneTorch ||
			($block instanceof RedstoneLamp && $block->isLit()) ||
			($block instanceof Button && $block->isPressed()) ||
			($block instanceof SimplePressurePlate && $block->isPressed()) ||
			($block instanceof WeightedPressurePlate && $block->getOutputSignalStrength() > 0)
		){
			return self::UPDATE;
		}
		if($block instanceof RedstoneWire){
			return self::WIRE;
		}
		return RedstoneEngine::isComponent($block) ? self::COMPONENT : self::IGNORE;
	}

	/** Returns whether the chunk has any redstone component. */
	public function onChunkLoaded(int $chunkX, int $chunkZ, Chunk $chunk) : bool{
		$chunkHash = World::chunkHash($chunkX, $chunkZ);
		$hasComponents = false;
		$recordPower = !isset($this->recorded[$chunkHash]);
		foreach($chunk->getSubChunks() as $subChunkY => $subChunk){
			$layer = $subChunk->getBlockLayers()[0] ?? null;
			if($layer === null){
				continue;
			}
			$wanted = [];
			foreach($layer->getPalette() as $stateId){
				$action = self::getAction($stateId);
				$hasComponents = $hasComponents || $action !== self::IGNORE;
				if($action === self::WIRE){
					$this->engine->getWires()->addWireSubChunk($chunkX, $subChunkY, $chunkZ);
				}
				if($action === self::UPDATE || ($action === self::RECORD_POWER && $recordPower)){
					$wanted[$stateId] = $action === self::RECORD_POWER;
				}
			}
			if($wanted !== []){
				$this->requestAll($chunkX, $subChunkY, $chunkZ, $subChunk, $wanted);
			}
		}
		if($hasComponents){
			$this->recorded[$chunkHash] = true;
		}

		$waiting = $this->waiting[$chunkHash] ?? [];
		unset($this->waiting[$chunkHash]);
		foreach($waiting as $blocks){
			foreach($blocks as $hash => $recordOnly){
				World::getBlockXYZ($hash, $x, $y, $z);
				$this->request($x, $y, $z, $recordOnly);
			}
		}
		return $hasComponents;
	}

	/**
	 * @param array<int, bool> $wanted
	 */
	private function requestAll(int $chunkX, int $subChunkY, int $chunkZ, SubChunk $subChunk, array $wanted) : void{
		$baseX = $chunkX << Chunk::COORD_BIT_SIZE;
		$baseY = $subChunkY << SubChunk::COORD_BIT_SIZE;
		$baseZ = $chunkZ << Chunk::COORD_BIT_SIZE;
		for($x = 0; $x < SubChunk::EDGE_LENGTH; ++$x){
			for($z = 0; $z < SubChunk::EDGE_LENGTH; ++$z){
				for($y = 0; $y < SubChunk::EDGE_LENGTH; ++$y){
					$recordOnly = $wanted[$subChunk->getBlockStateId($x, $y, $z)] ?? null;
					if($recordOnly !== null){
						$this->request($baseX + $x, $baseY + $y, $baseZ + $z, $recordOnly);
					}
				}
			}
		}
	}

	public function onChunkUnloaded(int $chunkX, int $chunkZ) : void{
		$chunkHash = World::chunkHash($chunkX, $chunkZ);
		for($dx = -1; $dx <= 1; ++$dx){
			for($dz = -1; $dz <= 1; ++$dz){
				$missing = World::chunkHash($chunkX + $dx, $chunkZ + $dz);
				if(isset($this->waiting[$missing][$chunkHash])){
					foreach($this->waiting[$missing][$chunkHash] as $recordOnly){
						if($recordOnly){
							unset($this->recorded[$chunkHash]);
							break;
						}
					}
					unset($this->waiting[$missing][$chunkHash]);
					if($this->waiting[$missing] === []){
						unset($this->waiting[$missing]);
					}
				}
			}
		}
	}

	/** Requests an update of the block as soon as every chunk it can take power from is loaded. */
	public function request(int $x, int $y, int $z, bool $recordOnly = false) : void{
		foreach([$x - self::REACH, $x + self::REACH] as $sideX){
			foreach([$z - self::REACH, $z + self::REACH] as $sideZ){
				$chunkX = $sideX >> Chunk::COORD_BIT_SIZE;
				$chunkZ = $sideZ >> Chunk::COORD_BIT_SIZE;
				if(!$this->world->isChunkLoaded($chunkX, $chunkZ)){
					$own = World::chunkHash($x >> Chunk::COORD_BIT_SIZE, $z >> Chunk::COORD_BIT_SIZE);
					$this->waiting[World::chunkHash($chunkX, $chunkZ)][$own][World::blockHash($x, $y, $z)] = $recordOnly;
					return;
				}
			}
		}
		$this->engine->requestAfterLoad($x, $y, $z, $recordOnly);
	}

	public function getWaitingCount() : int{
		$count = 0;
		foreach($this->waiting as $chunks){
			foreach($chunks as $blocks){
				$count += count($blocks);
			}
		}
		return $count;
	}
}