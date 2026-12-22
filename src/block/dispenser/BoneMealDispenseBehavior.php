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

namespace pocketmine\block\dispenser;

use pocketmine\block\Azalea;
use pocketmine\block\Bamboo;
use pocketmine\block\BambooSapling;
use pocketmine\block\BaseBigDripleaf;
use pocketmine\block\Block;
use pocketmine\block\CaveVines;
use pocketmine\block\CocoaBlock;
use pocketmine\block\Crops;
use pocketmine\block\Dirt;
use pocketmine\block\DoublePitcherCrop;
use pocketmine\block\GlowLichen;
use pocketmine\block\Grass;
use pocketmine\block\NetherFungus;
use pocketmine\block\Netherrack;
use pocketmine\block\NetherVines;
use pocketmine\block\Nylium;
use pocketmine\block\PinkPetals;
use pocketmine\block\PitcherCrop;
use pocketmine\block\Sapling;
use pocketmine\block\SmallDripleaf;
use pocketmine\block\Sugarcane;
use pocketmine\block\SweetBerryBush;
use pocketmine\block\TallGrass;
use pocketmine\block\TorchflowerCrop;
use pocketmine\item\Item;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\world\particle\HappyVillagerParticle;
use pocketmine\world\sound\ClickFailSound;
use pocketmine\world\sound\ItemUseOnBlockSound;

class BoneMealDispenseBehavior implements DispenseBehavior{

	public function dispense(BlockSource $source, Item $item) : Item{
		if(!$source->isTargetAvailable()){
			$source->getWorld()->addSound($source->getPos(), new ClickFailSound());
			return $item;
		}
		$world = $source->getWorld();
		$targetPos = $source->getPos()->getSide($source->getFacing());
		$targetBlock = $world->getBlock($targetPos);

		$returnedItems = [];
		if(self::acceptsBoneMeal($targetBlock) && $targetBlock->onInteract($item, Facing::opposite($source->getFacing()), new Vector3(0, 0, 0), null, $returnedItems)){
			$world->addParticle($targetPos->add(0.5, 0.5, 0.5), new HappyVillagerParticle());
			$world->addSound($targetPos, new ItemUseOnBlockSound($targetBlock));
			return $item;
		}

		$world->addSound($source->getPos(), new ClickFailSound());
		return $item;
	}

	private static function acceptsBoneMeal(Block $block) : bool{
		return match(true){
			//with berries these get harvested instead
			$block instanceof CaveVines => !$block->hasBerries(),
			$block instanceof SweetBerryBush => $block->getAge() < SweetBerryBush::STAGE_MATURE,
			$block instanceof Azalea,
			$block instanceof Bamboo,
			$block instanceof BambooSapling,
			$block instanceof BaseBigDripleaf,
			$block instanceof CocoaBlock,
			$block instanceof Crops,
			$block instanceof Dirt,
			$block instanceof DoublePitcherCrop,
			$block instanceof GlowLichen,
			$block instanceof Grass,
			$block instanceof NetherFungus,
			$block instanceof Netherrack,
			$block instanceof NetherVines,
			$block instanceof Nylium,
			$block instanceof PinkPetals,
			$block instanceof PitcherCrop,
			$block instanceof Sapling,
			$block instanceof SmallDripleaf,
			$block instanceof Sugarcane,
			$block instanceof TallGrass,
			$block instanceof TorchflowerCrop => true,
			default => false
		};
	}
}
