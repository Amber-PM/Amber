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

require_once __DIR__ . '/../../../support/redstone/NativeRedstoneWorldTrait.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use pocketmine\block\Air;
use pocketmine\block\Block;
use pocketmine\block\Button;
use pocketmine\block\Lever;
use pocketmine\block\RedstoneLamp;
use pocketmine\block\RedstoneRepeater;
use pocketmine\block\RedstoneTorch;
use pocketmine\block\RedstoneWire;
use pocketmine\block\SimplePressurePlate;
use pocketmine\block\Trapdoor;
use pocketmine\block\utils\LeverFacing;
use pocketmine\block\VanillaBlocks;
use pocketmine\math\Facing;
use pocketmine\utils\Random;
use pocketmine\world\format\Chunk;
use pocketmine\world\World;
use function explode;

/**
 * Components must never keep a state that a fresh look at their surroundings would change.
 */
final class RedstoneStaleStateTest extends TestCase{
	use NativeRedstoneWorldTrait;

	protected function tearDown() : void{
		$this->closeNativeWorlds();
	}

	private function world() : World{
		$world = $this->nativeWorld(2);
		for($x = 10; $x < 40; ++$x){
			for($z = 10; $z < 40; ++$z){
				$world->setBlockAt($x, 63, $z, VanillaBlocks::STONE(), false);
			}
		}
		return $world;
	}

	private function lever(bool $on) : Lever{
		return VanillaBlocks::LEVER()->setFacing(LeverFacing::UP_AXIS_X)->setActivated($on);
	}

	private function dust(World $world, int $x, int $y, int $z) : int{
		$wire = $world->getBlockAt($x, $y, $z);
		self::assertInstanceOf(RedstoneWire::class, $wire);
		return $wire->getOutputSignalStrength();
	}

	private function lit(World $world, int $x, int $y, int $z) : bool{
		$block = $world->getBlockAt($x, $y, $z);
		self::assertTrue($block instanceof RedstoneLamp || $block instanceof RedstoneTorch);
		return $block->isLit();
	}

	private function trapdoorOpen(World $world, int $x, int $y, int $z) : bool{
		$block = $world->getBlockAt($x, $y, $z);
		self::assertInstanceOf(Trapdoor::class, $block);
		return $block->isOpen();
	}

	/** Same blocks and tiles, with an engine that has just been created, like after a server restart. */
	private function restart(World $world) : RedstoneEngine{
		$engine = new RedstoneEngine($world, 2000);
		(new \ReflectionProperty(World::class, "redstone"))->setValue($world, $engine);
		(new \ReflectionProperty(World::class, "neighbourBlockUpdateQueue"))->setValue($world, new \SplQueue());
		(new \ReflectionProperty(World::class, "neighbourBlockUpdateQueueIndex"))->setValue($world, []);
		$world->clearCache(true);
		return $engine;
	}

	private function notifyLoad(World $world, RedstoneEngine $engine, int $x, int $z) : void{
		$chunk = $world->getChunk($x, $z);
		self::assertInstanceOf(Chunk::class, $chunk);
		$engine->onChunkLoaded($x, $z, $chunk);
	}

	private function restartAndLoad(World $world) : void{
		$engine = $this->restart($world);
		for($x = 0; $x <= 2; ++$x){
			for($z = 0; $z <= 2; ++$z){
				$this->notifyLoad($world, $engine, $x, $z);
			}
		}
	}

	/** @return \Generator<string, array{\Closure() : Block}> */
	public static function stairSupports() : \Generator{
		yield "stone" => [fn() => VanillaBlocks::STONE()];
		yield "glass" => [fn() => VanillaBlocks::GLASS()];
		yield "glowstone" => [fn() => VanillaBlocks::GLOWSTONE()];
	}

	/** @param \Closure() : Block $support */
	#[DataProvider("stairSupports")]
	public function testBreakingUpperDustTurnsOffTheLowerDust(\Closure $support) : void{
		$world = $this->world();
		$world->setBlockAt(20, 64, 20, VanillaBlocks::STONE());
		$world->setBlockAt(20, 65, 20, VanillaBlocks::REDSTONE());
		$world->setBlockAt(21, 64, 20, $support());
		$world->setBlockAt(21, 65, 20, VanillaBlocks::REDSTONE_WIRE());
		$world->setBlockAt(22, 64, 20, VanillaBlocks::REDSTONE_WIRE());
		$world->setBlockAt(23, 64, 20, VanillaBlocks::REDSTONE_LAMP());
		$this->nativeTicks($world, 10);
		self::assertSame(14, $this->dust($world, 22, 64, 20));
		self::assertTrue($this->lit($world, 23, 64, 20));

		$world->setBlockAt(21, 65, 20, VanillaBlocks::AIR());
		$this->nativeTicks($world, 10);
		self::assertSame(0, $this->dust($world, 22, 64, 20));
		self::assertFalse($this->lit($world, 23, 64, 20));
	}

	/** @return \Generator<string, array{\Closure() : Block}> */
	public static function conductingComponents() : \Generator{
		yield "lamp" => [fn() => VanillaBlocks::REDSTONE_LAMP()];
		yield "dispenser" => [fn() => VanillaBlocks::DISPENSER()];
		yield "note block" => [fn() => VanillaBlocks::NOTE_BLOCK()];
	}

	/** @param \Closure() : Block $component */
	#[DataProvider("conductingComponents")]
	public function testPowerFollowsThroughComponentsThatConduct(\Closure $component) : void{
		$world = $this->world();
		$world->setBlockAt(20, 64, 20, $this->lever(true));
		$world->setBlockAt(21, 64, 20, VanillaBlocks::REDSTONE_REPEATER()->setFacing(Facing::WEST));
		$world->setBlockAt(22, 64, 20, $component());
		$world->setBlockAt(23, 64, 20, VanillaBlocks::REDSTONE_WIRE());
		$this->nativeTicks($world, 10);
		self::assertSame(15, $this->dust($world, 23, 64, 20));

		$world->setBlockAt(20, 64, 20, $this->lever(false));
		$this->nativeTicks($world, 20);
		self::assertSame(0, $this->dust($world, 23, 64, 20));
	}

	public function testDustTurningAwayStopsPoweringALamp() : void{
		$world = $this->world();
		$world->setBlockAt(20, 64, 20, VanillaBlocks::REDSTONE());
		$world->setBlockAt(21, 64, 20, VanillaBlocks::REDSTONE_WIRE());
		$world->setBlockAt(22, 64, 20, VanillaBlocks::REDSTONE_LAMP());
		$this->nativeTicks($world, 10);
		self::assertTrue($this->lit($world, 22, 64, 20));

		$world->setBlockAt(21, 64, 19, VanillaBlocks::REDSTONE_WIRE());
		$world->setBlockAt(20, 64, 20, VanillaBlocks::AIR());
		$world->setBlockAt(21, 64, 21, VanillaBlocks::REDSTONE());
		$this->nativeTicks($world, 20);
		self::assertSame(15, $this->dust($world, 21, 64, 20));
		self::assertFalse($this->lit($world, 22, 64, 20));
	}

	public function testTorchIgnoresPowerNextToABlockThatDoesNotConduct() : void{
		foreach([true, false] as $conducts){
			$world = $this->world();
			$world->setBlockAt(20, 64, 20, VanillaBlocks::REDSTONE());
			$world->setBlockAt(21, 64, 20, VanillaBlocks::REDSTONE_WIRE());
			$world->setBlockAt(22, 64, 20, $conducts ? VanillaBlocks::STONE() : VanillaBlocks::GLASS());
			$world->setBlockAt(22, 65, 20, VanillaBlocks::REDSTONE_TORCH()->setFacing(Facing::UP));
			$this->nativeTicks($world, 10);
			$world->setBlockAt(23, 65, 20, VanillaBlocks::REDSTONE_LAMP());
			$this->nativeTicks($world, 10);
			self::assertSame(!$conducts, $this->lit($world, 22, 65, 20));
		}
	}

	public function testTimersContinueAfterARestart() : void{
		$world = $this->world();
		$world->setBlockAt(20, 64, 20, VanillaBlocks::STONE_BUTTON()->setFacing(Facing::UP)->setPressed(true));
		$world->setBlockAt(20, 64, 24, VanillaBlocks::STONE_PRESSURE_PLATE()->setPressed(true));
		$world->setBlockAt(21, 64, 24, VanillaBlocks::REDSTONE_LAMP());
		$this->nativeTicks($world, 3);
		self::assertTrue($this->lit($world, 21, 64, 24));

		$this->restartAndLoad($world);
		$this->nativeTicks($world, 60);
		$button = $world->getBlockAt(20, 64, 20);
		$plate = $world->getBlockAt(20, 64, 24);
		self::assertInstanceOf(Button::class, $button);
		self::assertInstanceOf(SimplePressurePlate::class, $plate);
		self::assertFalse($button->isPressed());
		self::assertFalse($plate->isPressed());
		self::assertFalse($this->lit($world, 21, 64, 24));
	}

	public function testRepeaterClockContinuesAfterARestartAtAnyMoment() : void{
		for($moment = 0; $moment < 16; $moment += 3){
			$world = $this->world();
			foreach([[21, 21, Facing::WEST], [22, 21, null], [22, 22, null], [21, 22, Facing::EAST], [20, 22, null], [20, 21, null]] as [$x, $z, $facing]){
				$world->setBlockAt($x, 64, $z, $facing === null ? VanillaBlocks::REDSTONE_WIRE() : VanillaBlocks::REDSTONE_REPEATER()->setFacing($facing)->setDelay(4));
			}
			$world->setBlockAt(19, 64, 21, $this->lever(true));
			$this->nativeTicks($world, 5);
			$world->setBlockAt(19, 64, 21, VanillaBlocks::AIR());
			$this->nativeTicks($world, 40 + $moment);

			$this->restartAndLoad($world);
			$this->nativeTicks($world, 40);
			$changes = 0;
			$last = null;
			for($tick = 0; $tick < 64; ++$tick){
				$this->nativeTicks($world);
				$repeater = $world->getBlockAt(21, 64, 21);
				self::assertInstanceOf(RedstoneRepeater::class, $repeater);
				if($last !== null && $last !== $repeater->isPowered()){
					++$changes;
				}
				$last = $repeater->isPowered();
			}
			self::assertGreaterThanOrEqual(6, $changes, "clock stopped when restarted at tick $moment");
		}
	}

	public function testPoweredTrapdoorClosesOnTheFirstPowerOffAfterARestart() : void{
		$world = $this->world();
		$world->setBlockAt(20, 64, 20, $this->lever(true));
		$world->setBlockAt(21, 64, 20, VanillaBlocks::IRON_TRAPDOOR());
		$world->setBlockAt(24, 64, 24, VanillaBlocks::OAK_TRAPDOOR()->setOpen(true));
		$this->nativeTicks($world, 5);
		$this->restartAndLoad($world);
		$this->nativeTicks($world, 5);
		self::assertTrue($this->trapdoorOpen($world, 21, 64, 20));
		self::assertTrue($this->trapdoorOpen($world, 24, 64, 24), "a trapdoor opened by hand stays open");

		$world->setBlockAt(20, 64, 20, $this->lever(false));
		$this->nativeTicks($world, 5);
		self::assertFalse($this->trapdoorOpen($world, 21, 64, 20));
	}

	public function testDoorSeesPowerChangedWhileItsChunkWasUnloaded() : void{
		$world = $this->world();
		$world->setBlockAt(15, 64, 20, $this->lever(true));
		$world->setBlockAt(16, 64, 20, VanillaBlocks::IRON_TRAPDOOR());
		$this->nativeTicks($world, 5);
		$engine = $this->engineOf($world);
		$this->notifyLoad($world, $engine, 1, 1);
		$this->nativeTicks($world, 5);
		self::assertTrue($this->trapdoorOpen($world, 16, 64, 20));

		$engine->onChunkUnloaded(1, 1);
		$this->unloadNativeChunk($world, 1, 1);
		$world->setBlockAt(15, 64, 20, $this->lever(false));
		$engine->request(16, 64, 20);
		$this->nativeTicks($world, 5);
		$this->reloadNativeChunk($world, 1, 1);
		$this->notifyLoad($world, $engine, 1, 1);
		$this->nativeTicks($world, 5);
		self::assertFalse($this->trapdoorOpen($world, 16, 64, 20));
	}

	public function testBlocksNextToAMissingChunkWaitForIt() : void{
		$world = $this->world();
		$world->setBlockAt(15, 64, 20, VanillaBlocks::REDSTONE());
		$world->setBlockAt(16, 64, 20, VanillaBlocks::REDSTONE_LAMP()->setLit(true));
		$world->setBlockAt(16, 64, 24, VanillaBlocks::REDSTONE_LAMP()->setLit(true));
		$engine = $this->restart($world);
		$this->unloadNativeChunk($world, 0, 1);

		$this->notifyLoad($world, $engine, 1, 1);
		$this->nativeTicks($world, 20);
		self::assertTrue($this->lit($world, 16, 64, 20), "its source is in the chunk that is missing");
		self::assertSame(2, $engine->getLoadUpdates()->getWaitingCount());

		$this->reloadNativeChunk($world, 0, 1);
		$this->notifyLoad($world, $engine, 0, 1);
		$this->nativeTicks($world, 20);
		self::assertSame(0, $engine->getLoadUpdates()->getWaitingCount());
		self::assertTrue($this->lit($world, 16, 64, 20));
		self::assertFalse($this->lit($world, 16, 64, 24), "nothing powers this lamp");
	}

	public function testWaitingBlocksAreForgottenWithTheirChunk() : void{
		$world = $this->world();
		$world->setBlockAt(16, 64, 24, VanillaBlocks::REDSTONE_LAMP()->setLit(true));
		$engine = $this->restart($world);
		$this->unloadNativeChunk($world, 0, 1);
		$this->notifyLoad($world, $engine, 1, 1);
		self::assertSame(1, $engine->getLoadUpdates()->getWaitingCount());
		$engine->onChunkUnloaded(1, 1);
		self::assertSame(0, $engine->getLoadUpdates()->getWaitingCount());
	}

	private function randomBlock(Random $random) : Block{
		return match($random->nextBoundedInt(12)){
			0, 1 => VanillaBlocks::AIR(),
			2 => VanillaBlocks::STONE(),
			3 => VanillaBlocks::GLASS(),
			4, 5, 6 => VanillaBlocks::REDSTONE_WIRE(),
			7 => $this->lever($random->nextBoolean()),
			8 => VanillaBlocks::REDSTONE_TORCH()->setFacing(Facing::UP),
			9 => VanillaBlocks::REDSTONE_REPEATER()->setFacing(Facing::HORIZONTAL[$random->nextBoundedInt(4)])->setDelay($random->nextRange(1, 4)),
			10 => VanillaBlocks::REDSTONE_LAMP(),
			default => $random->nextBoundedInt(3) === 0 ? VanillaBlocks::REDSTONE() : VanillaBlocks::GLOWSTONE()
		};
	}

	/** @return array<string, int> */
	private function snapshot(World $world) : array{
		$states = [];
		for($x = 2; $x < 9; ++$x){
			for($z = 2; $z < 9; ++$z){
				for($y = 65; $y < 67; ++$y){
					$states["$x $y $z"] = $world->getBlockAt($x, $y, $z)->getStateId();
				}
			}
		}
		return $states;
	}

	private function isSteady(World $world) : bool{
		$before = $this->snapshot($world);
		for($i = 0; $i < 20; ++$i){
			$this->nativeTicks($world);
			if($this->snapshot($world) !== $before){
				return false;
			}
		}
		return true;
	}

	public function testRandomCircuitsNeverSettleInAStaleState() : void{
		$burntOut = new \ReflectionProperty(TorchBurnout::class, "burntOut");
		$checks = 0;
		for($seed = 1; $seed <= 40; ++$seed){
			$random = new Random($seed);
			$world = $this->nativeWorld(0);
			for($x = 1; $x < 10; ++$x){
				for($z = 1; $z < 10; ++$z){
					$world->setBlockAt($x, 64, $z, $random->nextBoundedInt(4) === 0 ? VanillaBlocks::GLASS() : VanillaBlocks::STONE());
				}
			}
			for($x = 2; $x < 9; ++$x){
				for($z = 2; $z < 9; ++$z){
					$block = $this->randomBlock($random);
					$world->setBlockAt($x, 65, $z, $block);
					if($block->isFullCube() && $random->nextBoundedInt(3) > 0){
						$world->setBlockAt($x, 66, $z, $random->nextBoundedInt(5) === 0 ? VanillaBlocks::REDSTONE_TORCH()->setFacing(Facing::UP) : VanillaBlocks::REDSTONE_WIRE());
					}
				}
			}
			$this->nativeTicks($world, 30);
			for($step = 0; $step < 6; ++$step){
				$x = $random->nextRange(2, 8);
				$z = $random->nextRange(2, 8);
				$y = $world->getBlockAt($x, 66, $z) instanceof Air ? 65 : 66;
				$old = $world->getBlockAt($x, $y, $z);
				$world->setBlockAt($x, $y, $z, match(true){
					$y === 66 => $random->nextBoolean() ? VanillaBlocks::AIR() : VanillaBlocks::REDSTONE_WIRE(),
					$old instanceof Lever => $this->lever(!$old->isActivated()),
					default => $this->randomBlock($random)
				});
				$this->nativeTicks($world, 40);
				$engine = $this->engineOf($world);
				if(!$this->isSteady($world) || $burntOut->getValue($engine->getTorchBurnout()) !== []){
					break;
				}
				$settled = $this->snapshot($world);
				foreach($settled as $key => $_){
					[$blockX, $blockY, $blockZ] = explode(" ", $key);
					$engine->request((int) $blockX, (int) $blockY, (int) $blockZ);
				}
				$this->nativeTicks($world, 12);
				self::assertSame($settled, $this->snapshot($world), "seed $seed step $step replacing " . $old->getName() . " at $x $y $z");
				++$checks;
			}
			$this->closeNativeWorlds();
		}
		self::assertGreaterThan(100, $checks);
	}
}
