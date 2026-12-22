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

namespace pocketmine\world\light;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use pocketmine\block\RuntimeBlockStateRegistry;
use pocketmine\block\VanillaBlocks;
use pocketmine\world\format\Chunk;
use pocketmine\world\format\LightArray;
use pocketmine\world\format\PalettedBlockArray;
use pocketmine\world\format\SubChunk;
use pocketmine\world\SimpleChunkManager;
use pocketmine\world\utils\SubChunkExplorer;
use pocketmine\world\World;
use function array_map;
use function count;
use function mt_rand;
use function mt_srand;

final class LightUpdateTest extends TestCase{

	/**
	 * @return \Generator<int, array{int}>
	 */
	public static function seedProvider() : \Generator{
		foreach([18, 26, 10005, 20022, 30032] as $seed){
			yield $seed => [$seed];
		}
	}

	/**
	 * @return array{BlockLightUpdate, SkyLightUpdate}
	 */
	private static function createUpdates(Chunk $chunk) : array{
		$registry = RuntimeBlockStateRegistry::getInstance();
		$manager = new SimpleChunkManager(World::Y_MIN, World::Y_MAX);
		$manager->setChunk(0, 0, $chunk);
		return [
			new BlockLightUpdate(new SubChunkExplorer($manager), $registry->lightFilter, $registry->light),
			new SkyLightUpdate(new SubChunkExplorer($manager), $registry->lightFilter, $registry->blocksDirectSkyLight)
		];
	}

	private static function computeAll(Chunk $chunk) : void{
		foreach(self::createUpdates($chunk) as $update){
			$update->recalculateChunk(0, 0);
			$update->execute();
		}
	}

	/**
	 * @return string[][]
	 */
	private static function getLight(Chunk $chunk) : array{
		$getData = fn(LightArray $light) => $light->getData();
		return array_map(fn(SubChunk $s) => array_map($getData, [$s->getBlockLightArray(), $s->getBlockSkyLightArray()]), $chunk->getSubChunks());
	}

	#[DataProvider("seedProvider")]
	public function testUpdatesMatchFullComputation(int $seed) : void{
		mt_srand($seed);
		$blocks = array_map(fn($block) => $block->getStateId(), [VanillaBlocks::AIR(), VanillaBlocks::STONE(), VanillaBlocks::GLOWSTONE(), VanillaBlocks::GLASS(), VanillaBlocks::WATER()->setStill()]);
		$subChunks = [];
		for($y = Chunk::MIN_SUBCHUNK_INDEX; $y <= Chunk::MAX_SUBCHUNK_INDEX; ++$y){
			$subChunks[$y] = new SubChunk($blocks[0], $y < 4 ? [new PalettedBlockArray($blocks[1])] : [], new PalettedBlockArray(1));
		}
		$chunk = new Chunk($subChunks, true);
		self::computeAll($chunk);

		for($i = 0; $i < 60; ++$i){
			$x = mt_rand(2, 5);
			$y = mt_rand(60, 72);
			$z = mt_rand(2, 5);
			$chunk->setBlockStateId($x, $y, $z, $blocks[mt_rand(0, count($blocks) - 1)]);
			foreach(self::createUpdates($chunk) as $update){
				$update->recalculateNode($x, $y, $z);
				$update->execute();
			}
		}
		$expected = clone $chunk;
		self::computeAll($expected);
		self::assertSame($expected->getHeightMapArray(), $chunk->getHeightMapArray());
		self::assertTrue(self::getLight($expected) === self::getLight($chunk));
	}
}
