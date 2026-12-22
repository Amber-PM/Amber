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
use pocketmine\crafting\CraftingManager;
use pocketmine\crafting\ExactRecipeIngredient;
use pocketmine\crafting\FurnaceRecipe;
use pocketmine\crafting\FurnaceRecipeManager;
use pocketmine\entity\Entity;
use pocketmine\item\Item;
use pocketmine\item\ItemLockMode;
use pocketmine\item\VanillaItems;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\player\Player;
use pocketmine\Server;
use pocketmine\world\redstone\NativeRedstoneWorldTrait;
use pocketmine\world\World;
use function dirname;

final class LockedItemStorageTest extends TestCase{
	use NativeRedstoneWorldTrait;

	protected function tearDown() : void{
		$this->closeNativeWorlds();
	}

	public static function storageBlocks() : \Generator{
		yield "item frame" => [VanillaBlocks::ITEM_FRAME()->setFacing(Facing::WEST), VanillaItems::DIAMOND()];
		yield "lectern" => [VanillaBlocks::LECTERN(), VanillaItems::WRITABLE_BOOK()];
		yield "jukebox" => [VanillaBlocks::JUKEBOX(), VanillaItems::RECORD_CAT()];
		yield "chiseled bookshelf" => [VanillaBlocks::CHISELED_BOOKSHELF()->setFacing(Facing::WEST), VanillaItems::BOOK()];
		yield "flower pot" => [VanillaBlocks::FLOWER_POT(), VanillaBlocks::POPPY()->asItem()];
		yield "campfire" => [VanillaBlocks::CAMPFIRE()->setLit(true), VanillaItems::RAW_BEEF()];
	}

	private function click(Block $block, Item $item) : void{
		$world = $this->nativeWorld();
		$recipes = new FurnaceRecipeManager();
		$recipes->register(new FurnaceRecipe(VanillaItems::STEAK(), new ExactRecipeIngredient(VanillaItems::RAW_BEEF())));
		$crafting = $this->createMock(CraftingManager::class);
		$crafting->method("getFurnaceRecipeManager")->willReturn($recipes);
		$server = $this->createMock(Server::class);
		$server->method("getCraftingManager")->willReturn($crafting);
		(new \ReflectionProperty(World::class, "server"))->setValue($world, $server);

		$world->setBlockAt(20, 63, 20, VanillaBlocks::STONE());
		$world->setBlockAt(21, 64, 20, VanillaBlocks::STONE());
		$world->setBlockAt(20, 64, 20, $block, false);
		$player = $this->createMock(Player::class);
		(new \ReflectionProperty(Entity::class, "closed"))->setValue($player, true);
		(new \ReflectionProperty(Player::class, "logger"))->setValue($player, $this->createMock(\Logger::class));
		$world->getBlockAt(20, 64, 20)->onInteract($item, Facing::WEST, new Vector3(0, 0.5, 0.5), $player);
	}

	/**
	 * @dataProvider storageBlocks
	 */
	public function testOnlyUnlockedItemsCanBeStored(Block $block, Item $item) : void{
		$locked = (clone $item)->setLockMode(ItemLockMode::PLAYER_INVENTORY);
		$this->click(clone $block, $locked);
		self::assertSame(1, $locked->getCount());

		$unlocked = clone $item;
		$this->click(clone $block, $unlocked);
		self::assertTrue($unlocked->isNull());
	}
}
