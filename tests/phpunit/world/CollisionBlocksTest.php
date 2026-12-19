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

namespace pocketmine\world;

use PHPUnit\Framework\TestCase;
use pocketmine\block\Block;
use pocketmine\block\RuntimeBlockStateRegistry;
use pocketmine\block\utils\SlabType;
use pocketmine\block\VanillaBlocks;
use pocketmine\math\AxisAlignedBB;
use pocketmine\world\format\Chunk;
use function count;
use function floor;
use function mt_rand;
use function mt_srand;

final class CollisionBlocksTest extends TestCase{

	private function world() : World{
		$world = (new \ReflectionClass(World::class))->newInstanceWithoutConstructor();
		mt_srand(4242);
		$air = VanillaBlocks::AIR()->getStateId();
		$stone = VanillaBlocks::STONE()->getStateId();
		$decorations = [
			VanillaBlocks::OAK_FENCE()->getStateId(),
			VanillaBlocks::COBBLESTONE_WALL()->getStateId(),
			VanillaBlocks::GLASS_PANE()->getStateId(),
			VanillaBlocks::OAK_SLAB()->getStateId(),
			VanillaBlocks::OAK_SLAB()->setSlabType(SlabType::TOP)->getStateId(),
			VanillaBlocks::OAK_STAIRS()->getStateId(),
			VanillaBlocks::CARPET()->getStateId(),
			VanillaBlocks::OAK_TRAPDOOR()->getStateId(),
			VanillaBlocks::TALL_GRASS()->getStateId(),
			VanillaBlocks::CHEST()->getStateId(),
			VanillaBlocks::SNOW_LAYER()->getStateId()
		];
		$chunks = [];
		// chunk (0, 0) stays unloaded
		foreach([[-1, -1], [-1, 0], [0, -1]] as [$chunkX, $chunkZ]){
			$chunk = new Chunk([], true);
			for($x = 0; $x < 16; ++$x){
				for($z = 0; $z < 16; ++$z){
					$height = mt_rand(-64, -60);
					for($y = -64; $y < $height; ++$y){
						$chunk->setBlockStateId($x, $y, $z, mt_rand(0, 6) === 0 ? $air : $stone);
					}
					$chunk->setBlockStateId($x, $height, $z, $decorations[mt_rand(0, count($decorations) - 1)]);
					$chunk->setBlockStateId($x, 319, $z, mt_rand(0, 1) === 0 ? $stone : $decorations[mt_rand(0, count($decorations) - 1)]);
					if(mt_rand(0, 4) === 0){
						$chunk->setBlockStateId($x, mt_rand(-62, -58), $z, $decorations[mt_rand(0, count($decorations) - 1)]);
					}
				}
			}
			$chunks[World::chunkHash($chunkX, $chunkZ)] = $chunk;
		}
		foreach(["minY" => -64, "maxY" => 320, "folderName" => "collision-blocks", "blockStateRegistry" => RuntimeBlockStateRegistry::getInstance(), "chunks" => $chunks] as $name => $value){
			(new \ReflectionProperty(World::class, $name))->setValue($world, $value);
		}
		return $world;
	}

	/**
	 * @return list<Block>
	 */
	private function expected(World $world, AxisAlignedBB $bb, bool $targetFirst, int $paddingY) : array{
		$minX = (int) floor($bb->minX - 1);
		$minY = (int) floor($bb->minY - $paddingY);
		$minZ = (int) floor($bb->minZ - 1);
		$maxX = (int) floor($bb->maxX + 1);
		$maxY = (int) floor($bb->maxY + $paddingY);
		$maxZ = (int) floor($bb->maxZ + 1);
		$info = RuntimeBlockStateRegistry::getInstance()->collisionInfo;
		$result = [];
		for($z = $minZ; $z <= $maxZ; ++$z){
			for($x = $minX; $x <= $maxX; ++$x){
				for($y = $minY; $y <= $maxY; ++$y){
					$chunk = $world->isInWorld($x, $y, $z) ? $world->getChunk($x >> Chunk::COORD_BIT_SIZE, $z >> Chunk::COORD_BIT_SIZE) : null;
					$state = $chunk === null ? RuntimeBlockStateRegistry::COLLISION_NONE : $info[$chunk->getBlockStateId($x & Chunk::COORD_MASK, $y, $z & Chunk::COORD_MASK)];
					$ring = $x === $minX || $x === $maxX || $z === $minZ || $z === $maxZ || $y < $minY + $paddingY || $y > $maxY - $paddingY;
					$collides = $ring ?
						$state === RuntimeBlockStateRegistry::COLLISION_MAY_OVERFLOW && $world->getBlockAt($x, $y, $z)->collidesWithBB($bb) :
						match($state){
							RuntimeBlockStateRegistry::COLLISION_CUBE => true,
							RuntimeBlockStateRegistry::COLLISION_NONE => false,
							default => $world->getBlockAt($x, $y, $z)->collidesWithBB($bb)
						};
					if($collides){
						$result[] = $world->getBlockAt($x, $y, $z);
						if($targetFirst){
							return $result;
						}
					}
				}
			}
		}
		return $result;
	}

	/** @param list<Block> $blocks */
	private function describe(array $blocks) : string{
		$out = "";
		foreach($blocks as $block){
			$position = $block->getPosition();
			$out .= $block->getStateId() . "@" . $position->x . "," . $position->y . "," . $position->z . ";";
		}
		return $out;
	}

	/** @return list<AxisAlignedBB> */
	private function boxes() : array{
		mt_srand(99);
		$boxes = [];
		$player = fn(float $x, float $y, float $z, float $dx, float $dy, float $dz) => (new AxisAlignedBB($x - 0.3, $y - 0.2, $z - 0.3, $x + 0.3, $y + 0.2, $z + 0.3))->addCoord($dx, $dy, $dz);
		for($i = 0; $i < 400; ++$i){
			$x = mt_rand(-1700, 1700) / 100;
			$z = mt_rand(-1700, 1700) / 100;
			$boxes[] = $player($x, mt_rand(-6400, -5500) / 100, $z, mt_rand(-50, 50) / 100, mt_rand(-150, 50) / 100, mt_rand(-50, 50) / 100);
			$boxes[] = $player($x, mt_rand(31700, 32200) / 100, $z, 0.2, -0.5, 0.1);
		}
		// world floor and ceiling, chunk seams, the unloaded chunk and huge coordinates
		foreach([[-0.01, -64.1, -0.01], [-0.01, -66.0, 15.99], [0.5, 319.9, -0.5], [-16.0, -60.0, -16.0], [5.0, -60.0, 5.0], [2147483646.5, 0.0, 0.0], [-2147483648.5, 0.0, 0.0]] as [$x, $y, $z]){
			$boxes[] = $player($x, $y, $z, 0.0, 0.0, 0.0);
			$boxes[] = $player($x, $y, $z, 1.5, -2.0, -1.5);
		}
		return $boxes;
	}

	public function testMatchesPerCellScan() : void{
		$world = $this->world();
		foreach($this->boxes() as $bb){
			foreach([false, true] as $targetFirst){
				self::assertSame($this->describe($this->expected($world, $bb, $targetFirst, 1)), $this->describe($world->getCollisionBlocks($bb, $targetFirst)), "$bb targetFirst=" . ($targetFirst ? "yes" : "no"));
			}
		}
	}

	public function testMatchesPerCellScanNearMovingBlocks() : void{
		$world = $this->world();
		$moving = [];
		foreach([[-1, -1], [0, -1], [-1, 0], [0, 0]] as [$chunkX, $chunkZ]){
			$moving[World::chunkHash($chunkX, $chunkZ)] = [World::chunkBlockHash(0, -60, 0) => true];
		}
		(new \ReflectionProperty(World::class, "movingBlocksByChunk"))->setValue($world, $moving);
		foreach($this->boxes() as $bb){
			foreach([false, true] as $targetFirst){
				self::assertSame($this->describe($this->expected($world, $bb, $targetFirst, 2)), $this->describe($world->getCollisionBlocks($bb, $targetFirst)), "$bb targetFirst=" . ($targetFirst ? "yes" : "no"));
			}
		}
	}

	public function testFindsGroundUnderPlayer() : void{
		$world = $this->world();
		$world->getChunk(-1, -1)?->setBlockStateId(8, -50, 8, VanillaBlocks::STONE()->getStateId());
		$bb = new AxisAlignedBB(-8.3, -49.2, -8.3, -7.7, -48.8, -7.7);
		self::assertSame(VanillaBlocks::STONE()->getStateId(), $world->getCollisionBlocks($bb, true)[0]->getStateId());
		self::assertSame([], $world->getCollisionBlocks($bb->offsetCopy(0, 5, 0), true));
	}
}
