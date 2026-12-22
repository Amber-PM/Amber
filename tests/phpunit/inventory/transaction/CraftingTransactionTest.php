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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use pocketmine\crafting\CraftingGrid;
use pocketmine\crafting\CraftingManager;
use pocketmine\crafting\ExactRecipeIngredient;
use pocketmine\crafting\ShapelessRecipe;
use pocketmine\crafting\ShapelessRecipeType;
use pocketmine\entity\Entity;
use pocketmine\inventory\SimpleInventory;
use pocketmine\inventory\transaction\action\SlotChangeAction;
use pocketmine\item\Item;
use pocketmine\item\VanillaItems;
use pocketmine\player\Player;
use function array_fill;

final class CraftingTransactionTest extends TestCase{

	/**
	 * @phpstan-return \Generator<string, array{list<array{int, int}>, int, int|null, bool}>
	 */
	public static function duplicationProvider() : \Generator{
		yield "last template" => [[[1, 0], [0, 2]], 7, 1, true];
		yield "templates left in the grid" => [[[3, 2], [0, 2]], 7, 1, true];
		yield "result merged into a stack" => [[[1, 0], [5, 7]], 7, 1, true];
		yield "both" => [[[3, 2], [5, 7]], 7, 1, true];
		yield "two repetitions" => [[[3, 1], [0, 4]], 14, 2, true];
		yield "result put back in the grid" => [[[3, 4]], 7, 1, true];
		yield "no template consumed" => [[[0, 1]], 7, 1, false];
		yield "too many created" => [[[3, 2], [0, 3]], 7, 1, false];
		yield "too few created" => [[[3, 2], [0, 1]], 7, 1, false];
		yield "not enough diamonds" => [[[3, 2], [0, 2]], 6, 1, false];
		yield "too many diamonds" => [[[3, 2], [0, 2]], 8, 1, false];
		yield "wrong repetitions" => [[[3, 2], [0, 2]], 7, 2, false];
		yield "fewer templates than repetitions" => [[[1, 3]], 14, 2, false];
		yield "unknown repetitions" => [[[3, 2], [0, 2]], 7, null, true];
	}

	/**
	 * @param int[][] $templateSlots
	 * @phpstan-param list<array{int, int}> $templateSlots
	 */
	#[DataProvider("duplicationProvider")]
	public function testTemplateDuplication(array $templateSlots, int $diamonds, ?int $repetitions, bool $valid) : void{
		$template = VanillaItems::NETHERITE_UPGRADE_SMITHING_TEMPLATE();
		$diamond = VanillaItems::DIAMOND();
		$recipe = new ShapelessRecipe(
			[new ExactRecipeIngredient($template), ...array_fill(0, 7, new ExactRecipeIngredient($diamond))],
			[(clone $template)->setCount(2)],
			ShapelessRecipeType::CRAFTING
		);

		$inventory = new SimpleInventory(10);
		$actions = [];
		foreach($templateSlots as $slot => [$before, $after]){
			$actions[] = self::change($inventory, $slot, $template, $before, $after);
		}
		$actions[] = self::change($inventory, 9, $diamond, $diamonds, 0);

		$manager = new CraftingManager();
		$manager->registerShapelessRecipe($recipe);
		$grid = $this->createStub(CraftingGrid::class);
		$player = $this->getMockBuilder(Player::class)->disableOriginalConstructor()->onlyMethods(["getCraftingGrid"])->getMock();
		(new \ReflectionProperty(Entity::class, "closed"))->setValue($player, true);
		(new \ReflectionProperty(Player::class, "logger"))->setValue($player, $this->createStub(\Logger::class));
		$player->method("getCraftingGrid")->willReturn($grid);
		$transaction = new CraftingTransaction($player, $manager, $actions, $repetitions !== null ? $recipe : null, $repetitions);

		if(!$valid){
			$this->expectException(TransactionValidationException::class);
		}
		$transaction->validate();
		self::assertTrue($valid);
	}

	private static function change(SimpleInventory $inventory, int $slot, Item $item, int $before, int $after) : SlotChangeAction{
		$source = $before > 0 ? (clone $item)->setCount($before) : VanillaItems::AIR();
		$target = $after > 0 ? (clone $item)->setCount($after) : VanillaItems::AIR();
		$inventory->setItem($slot, $source);
		return new SlotChangeAction($inventory, $slot, $source, $target);
	}
}
