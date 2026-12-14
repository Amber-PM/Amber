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
use pocketmine\block\RuntimeBlockStateRegistry;
use pocketmine\world\format\Chunk;
use function array_map;
use function array_sum;
use function intdiv;
use function count;

final class BlockCacheAccountingTest extends TestCase{

	private function world() : World{
		$world = $this->getMockBuilder(World::class)->disableOriginalConstructor()
			->onlyMethods(["isSpawnChunk", "getAutoSave", "getDisplayName"])->getMock();
		$world->method("isSpawnChunk")->willReturn(false);
		$world->method("getAutoSave")->willReturn(false);
		$world->method("getDisplayName")->willReturn("block-cache-accounting");
		foreach(["minY" => -64, "maxY" => 320, "folderName" => "block-cache-accounting", "blockStateRegistry" => RuntimeBlockStateRegistry::getInstance(), "chunks" => [World::chunkHash(0, 0) => new Chunk([], true)]] as $name => $value){
			(new \ReflectionProperty(World::class, $name))->setValue($world, $value);
		}
		$world->timings = new WorldTimings($world);
		return $world;
	}

	private function counter(World $world) : int{
		return (new \ReflectionProperty(World::class, "blockCacheSize"))->getValue($world);
	}

	private function realSize(World $world) : int{
		/** @var array<int, array<int, mixed>> $cache */
		$cache = (new \ReflectionProperty(World::class, "blockCache"))->getValue($world);
		return array_sum(array_map(count(...), $cache));
	}

	private function cap() : int{
		return (new \ReflectionClass(World::class))->getConstant("BLOCK_CACHE_SIZE_CAP");
	}

	public function testCachedReadsKeepCounterExact() : void{
		$world = $this->world();
		for($i = 0; $i < 10; ++$i){
			$world->getBlockAt(0, 64, 0);
		}
		self::assertSame(1, $this->counter($world));
		self::assertSame(1, $this->realSize($world));
	}

	public function testUncachedReadOfCachedPositionKeepsCounterExact() : void{
		$world = $this->world();
		$world->getBlockAt(0, 64, 0);
		for($i = 0; $i < 10; ++$i){
			$world->getBlockAt(0, 64, 0, cached: false);
		}
		self::assertSame($this->realSize($world), $this->counter($world));
	}

	public function testUncachedReadsDoNotEvictUnrelatedEntries() : void{
		$world = $this->world();
		for($i = 0; $i < 100; ++$i){
			$world->getBlockAt($i % 16, 64 + intdiv($i, 16), 0);
		}
		for($i = 0; $i < $this->cap(); ++$i){
			$world->getBlockAt(0, 64, 0, cached: false);
		}
		self::assertSame(100, $this->realSize($world));
	}

	public function testClearCacheResyncsDriftedCounter() : void{
		$world = $this->world();
		$world->getBlockAt(0, 64, 0);
		for($i = 0; $i < 10; ++$i){
			$world->getBlockAt(0, 64, 0, cached: false);
		}
		$world->clearCache();
		self::assertSame($this->realSize($world), $this->counter($world));
	}

}
