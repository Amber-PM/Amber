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

namespace pocketmine\block;

require_once dirname(__DIR__, 2) . '/support/redstone/NativeRedstoneWorldTrait.php';

use PHPUnit\Framework\TestCase;
use pocketmine\block\dispenser\BlockSource;
use pocketmine\block\dispenser\BoneMealDispenseBehavior;
use pocketmine\block\tile\ChiseledBookshelf as TileChiseledBookshelf;
use pocketmine\block\utils\DirtType;
use pocketmine\item\Fertilizer;
use pocketmine\item\VanillaItems;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\world\redstone\NativeRedstoneWorldTrait;
use pocketmine\world\World;
use function array_fill;
use function basename;
use function dirname;
use function file_get_contents;
use function glob;
use function str_contains;

final class BoneMealDispenseTest extends TestCase{
	use NativeRedstoneWorldTrait;

	protected function tearDown() : void{
		$this->closeNativeWorlds();
	}

	private function dispenseAt(World $world, Block $target) : int{
		$world->setBlockAt(21, 63, 20, VanillaBlocks::STONE());
		$world->setBlockAt(21, 64, 20, $target, false);
		return (new BoneMealDispenseBehavior())->dispense(new BlockSource($world, new Vector3(20, 64, 20), Facing::EAST), VanillaItems::BONE_MEAL()->setCount(3))->getCount();
	}

	public static function unaffectedBlocks() : \Generator{
		yield "lever" => [VanillaBlocks::LEVER()];
		yield "trapdoor" => [VanillaBlocks::OAK_TRAPDOOR()];
		yield "repeater" => [VanillaBlocks::REDSTONE_REPEATER()];
		yield "item frame" => [VanillaBlocks::ITEM_FRAME()];
		yield "water cauldron" => [VanillaBlocks::WATER_CAULDRON()];
		yield "mature sweet berry bush" => [VanillaBlocks::SWEET_BERRY_BUSH()->setAge(SweetBerryBush::STAGE_MATURE)];
		yield "cave vines with berries" => [VanillaBlocks::CAVE_VINES()->setBerries(true)];
		yield "dirt" => [VanillaBlocks::DIRT()];
	}

	/**
	 * @dataProvider unaffectedBlocks
	 */
	public function testOtherBlocksAreNotUsed(Block $target) : void{
		$world = $this->nativeWorld();
		self::assertSame(3, $this->dispenseAt($world, $target));
		self::assertSame($target->getStateId(), $world->getBlockAt(21, 64, 20)->getStateId());
	}

	public function testBookshelfKeepsItsBooks() : void{
		$world = $this->nativeWorld();
		$world->setBlockAt(21, 64, 20, VanillaBlocks::CHISELED_BOOKSHELF()->setFacing(Facing::WEST), false);
		$tile = $world->getTileAt(21, 64, 20);
		self::assertInstanceOf(TileChiseledBookshelf::class, $tile);
		$tile->getInventory()->setContents(array_fill(0, 6, VanillaItems::BOOK()));
		(new BoneMealDispenseBehavior())->dispense(new BlockSource($world, new Vector3(20, 64, 20), Facing::EAST), VanillaItems::BONE_MEAL());
		self::assertCount(6, $tile->getInventory()->getContents());
	}

	public static function growingBlocks() : \Generator{
		yield "wheat" => [VanillaBlocks::WHEAT()];
		yield "sweet berry bush" => [VanillaBlocks::SWEET_BERRY_BUSH()];
		yield "cave vines" => [VanillaBlocks::CAVE_VINES()];
		yield "rooted dirt" => [VanillaBlocks::DIRT()->setDirtType(DirtType::ROOTED)];
	}

	/**
	 * @dataProvider growingBlocks
	 */
	public function testGrowingBlocksUseBoneMeal(Block $target) : void{
		$world = $this->nativeWorld();
		if($target instanceof Dirt){
			$world->setBlockAt(21, 63, 20, VanillaBlocks::AIR());
			$world->setBlockAt(21, 64, 20, $target, false);
			$left = (new BoneMealDispenseBehavior())->dispense(new BlockSource($world, new Vector3(20, 64, 20), Facing::EAST), VanillaItems::BONE_MEAL()->setCount(3))->getCount();
		}else{
			$left = $this->dispenseAt($world, $target);
		}
		self::assertSame(2, $left);
	}

	public function testEveryFertilizableBlockIsListed() : void{
		$behavior = file_get_contents(dirname(__DIR__, 3) . "/src/block/dispenser/BoneMealDispenseBehavior.php");
		self::assertIsString($behavior);
		$files = glob(dirname(__DIR__, 3) . "/src/block/*.php");
		self::assertIsArray($files);
		$found = 0;
		foreach($files as $file){
			$code = file_get_contents($file);
			if($code !== false && str_contains($code, "use " . Fertilizer::class . ";")){
				++$found;
				self::assertStringContainsString("instanceof " . basename($file, ".php"), $behavior);
			}
		}
		self::assertGreaterThan(0, $found);
	}
}
