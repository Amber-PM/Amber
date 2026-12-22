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

namespace pocketmine\inventory\transaction;

use PHPUnit\Framework\TestCase;
use pocketmine\entity\Entity;
use pocketmine\inventory\ArmorInventory;
use pocketmine\inventory\Inventory;
use pocketmine\inventory\PlayerCraftingInventory;
use pocketmine\inventory\PlayerCursorInventory;
use pocketmine\inventory\PlayerInventory;
use pocketmine\inventory\PlayerOffHandInventory;
use pocketmine\inventory\SimpleInventory;
use pocketmine\inventory\transaction\action\DropItemAction;
use pocketmine\inventory\transaction\action\InventoryAction;
use pocketmine\inventory\transaction\action\SlotChangeAction;
use pocketmine\item\Item;
use pocketmine\item\ItemLockMode;
use pocketmine\item\ItemUseResult;
use pocketmine\item\VanillaItems;
use pocketmine\math\Vector3;
use pocketmine\player\GameMode;
use pocketmine\player\Player;
use function count;

final class ItemLockTest extends TestCase{
	private Player $player;
	/**
	 * @var Item[]
	 * @phpstan-var list<Item>
	 */
	private array $dropped = [];

	protected function setUp() : void{
		$this->dropped = [];
		$player = $this->getMockBuilder(Player::class)->disableOriginalConstructor()->onlyMethods(["dropItem"])->getMock();
		$player->method("dropItem")->willReturnCallback(function(Item $item) : void{ $this->dropped[] = $item; });
		(new \ReflectionProperty(Entity::class, "closed"))->setValue($player, true);
		foreach([
			"logger" => $this->createMock(\Logger::class),
			"gamemode" => GameMode::SURVIVAL,
			"inventory" => new PlayerInventory($player),
			"cursorInventory" => new PlayerCursorInventory($player),
			"craftingGrid" => new PlayerCraftingInventory($player),
			"armorInventory" => new ArmorInventory($player),
			"offHandInventory" => new PlayerOffHandInventory($player)
		] as $name => $value){
			(new \ReflectionProperty(Player::class, $name))->setValue($player, $value);
		}
		$this->player = $player;
	}

	private static function lock(Item $item, ItemLockMode $mode) : Item{
		return $item->setLockMode($mode);
	}

	private static function change(Inventory $inventory, int $slot, Item $new) : InventoryAction{
		return new SlotChangeAction($inventory, $slot, $inventory->getItem($slot), $new);
	}

	/**
	 * @param InventoryAction[] $actions
	 * @phpstan-param list<InventoryAction> $actions
	 */
	private function isAllowed(array $actions) : bool{
		try{
			(new InventoryTransaction($this->player, $actions))->validateItemLocks();
			return true;
		}catch(TransactionValidationException){
			return false;
		}
	}

	public function testLockModeIsSavedInNbt() : void{
		foreach(ItemLockMode::cases() as $mode){
			$item = self::lock(VanillaItems::DIAMOND(), $mode);
			self::assertSame($mode, Item::nbtDeserialize($item->nbtSerialize())->getLockMode());
			self::assertSame($mode === ItemLockMode::NONE, $item->canStackWith(VanillaItems::DIAMOND()));
		}
	}

	public function testItemLockedInInventory() : void{
		$inventory = $this->player->getInventory();
		$cursor = $this->player->getCursorInventory();
		$chest = new SimpleInventory(27);
		$locked = self::lock(VanillaItems::DIAMOND()->setCount(5), ItemLockMode::PLAYER_INVENTORY);
		$air = VanillaItems::AIR();
		$inventory->setItem(0, $locked);

		self::assertTrue($this->isAllowed([self::change($inventory, 0, $air), self::change($inventory, 9, $locked)]));
		self::assertTrue($this->isAllowed([self::change($inventory, 0, $air), self::change($cursor, 0, $locked)]));
		self::assertTrue($this->isAllowed([self::change($inventory, 0, (clone $locked)->setCount(2)), self::change($cursor, 0, (clone $locked)->setCount(3))]));
		self::assertFalse($this->isAllowed([self::change($inventory, 0, $air), self::change($chest, 0, $locked)]));
		self::assertFalse($this->isAllowed([self::change($inventory, 0, (clone $locked)->setCount(4)), self::change($chest, 0, (clone $locked)->setCount(1))]));
		self::assertFalse($this->isAllowed([self::change($inventory, 0, $air), new DropItemAction($locked)]));
		self::assertFalse($this->isAllowed([self::change($inventory, 0, $air), self::change($this->player->getCraftingGrid(), 0, $locked)]));

		$chest->setItem(3, $locked);
		self::assertTrue($this->isAllowed([self::change($chest, 3, $air), self::change($inventory, 5, $locked)]));
		self::assertTrue($this->isAllowed([self::change($chest, 3, $air), new DropItemAction($locked)]));
	}

	public function testItemLockedInSlot() : void{
		$inventory = $this->player->getInventory();
		$locked = self::lock(VanillaItems::DIAMOND(), ItemLockMode::PLAYER_INVENTORY_SLOT);
		$air = VanillaItems::AIR();
		$inventory->setItem(0, $locked);
		$inventory->setItem(1, VanillaItems::STICK());

		self::assertFalse($this->isAllowed([self::change($inventory, 0, $air), self::change($inventory, 9, $locked)]));
		self::assertFalse($this->isAllowed([self::change($inventory, 0, VanillaItems::STICK()), self::change($inventory, 1, $locked)]));
		self::assertFalse($this->isAllowed([self::change($inventory, 0, $air), new DropItemAction($locked)]));
		self::assertTrue($this->isAllowed([self::change($inventory, 1, $air), self::change($inventory, 2, VanillaItems::STICK())]));
	}

	public function testServerCanMoveLockedItems() : void{
		$inventory = $this->player->getInventory();
		$chest = new SimpleInventory(27);
		$locked = self::lock(VanillaItems::DIAMOND(), ItemLockMode::PLAYER_INVENTORY_SLOT);
		$inventory->setItem(0, $locked);
		(new InventoryTransaction($this->player, [self::change($inventory, 0, VanillaItems::AIR()), self::change($chest, 0, $locked)]))->execute();
		self::assertTrue($chest->getItem(0)->equalsExact($locked));
	}

	public function testLockedItemOnCursorIsNotDroppedWhenInventoryIsFull() : void{
		$inventory = $this->player->getInventory();
		for($i = 0; $i < $inventory->getSize(); ++$i){
			$inventory->setItem($i, VanillaItems::STICK()->setCount(64));
		}
		$locked = self::lock(VanillaItems::DIAMOND(), ItemLockMode::PLAYER_INVENTORY);
		$this->player->getCursorInventory()->setItem(0, $locked);
		(new \ReflectionMethod(Player::class, "doCloseInventory"))->invoke($this->player);
		self::assertTrue($this->player->getCursorInventory()->getItem(0)->isNull());
		self::assertCount(1, $inventory->all($locked));
		self::assertSame(1, count($this->dropped));
		self::assertTrue($this->dropped[0]->equalsExact(VanillaItems::STICK()->setCount(64)));
	}

	public function testArmorLockedInSlot() : void{
		$armor = $this->player->getArmorInventory();
		$inventory = $this->player->getInventory();
		$armor->setHelmet(self::lock(VanillaItems::IRON_HELMET(), ItemLockMode::PLAYER_INVENTORY_SLOT));
		$inventory->setItemInHand(VanillaItems::DIAMOND_HELMET());
		$returned = [];
		self::assertSame(ItemUseResult::FAIL, $inventory->getItemInHand()->onClickAir($this->player, new Vector3(0, 0, 0), $returned));
		self::assertTrue($armor->getHelmet()->equals(VanillaItems::IRON_HELMET(), true, false));
	}
}
