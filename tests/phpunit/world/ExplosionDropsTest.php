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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use pocketmine\block\Block;
use pocketmine\block\VanillaBlocks;
use pocketmine\item\Item;
use pocketmine\item\VanillaItems;
use function count;

final class ExplosionDropsTest extends TestCase{

	/**
	 * @return Item[]
	 */
	private static function getDrops(Block $block, float $yield) : array{
		$explosion = (new \ReflectionClass(Explosion::class))->newInstanceWithoutConstructor();
		return (new \ReflectionMethod(Explosion::class, "getBlockDrops"))->invoke($explosion, $block, $yield);
	}

	/**
	 * @return \Generator<string, array{Block, Item}>
	 */
	public static function contentProvider() : \Generator{
		$disc = VanillaItems::RECORD_CAT();
		$jukebox = VanillaBlocks::JUKEBOX();
		(new \ReflectionProperty($jukebox, "record"))->setValue($jukebox, $disc);
		yield "jukebox" => [$jukebox, $disc];
		$book = VanillaItems::WRITTEN_BOOK()->setTitle("title");
		yield "lectern" => [VanillaBlocks::LECTERN()->setBook($book), $book];
		yield "item frame" => [VanillaBlocks::ITEM_FRAME()->setFramedItem(VanillaItems::DIAMOND()), VanillaItems::DIAMOND()];
	}

	#[DataProvider("contentProvider")]
	public function testContentIsNeverLostOrDuplicated(Block $block, Item $content) : void{
		$withoutBlock = 0;
		for($i = 0; $i < 200; ++$i){
			$count = 0;
			$drops = self::getDrops($block, 25);
			foreach($drops as $drop){
				if($drop->equals($content)){
					$count += $drop->getCount();
				}
			}
			self::assertSame(1, $count);
			if(count($drops) === 1){
				++$withoutBlock;
			}
		}
		self::assertGreaterThan(50, $withoutBlock);
	}

	public function testShulkerBoxAlwaysDrops() : void{
		$world = $this->createMock(World::class);
		$world->method("isLoaded")->willReturn(true);
		$block = VanillaBlocks::SHULKER_BOX();
		$block->position($world, 0, 0, 0);
		for($i = 0; $i < 200; ++$i){
			self::assertCount(1, self::getDrops($block, 1));
		}
	}

	public function testZeroYieldDropsNothing() : void{
		self::assertSame([], self::getDrops(VanillaBlocks::ITEM_FRAME()->setFramedItem(VanillaItems::DIAMOND()), 0));
		self::assertSame([], self::getDrops(VanillaBlocks::STONE(), 0));
	}
}
