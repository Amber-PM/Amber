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


namespace pocketmine\world\shape;

use PHPUnit\Framework\TestCase;
use pocketmine\math\Vector3;
use pocketmine\Server;
use pocketmine\timings\Timings;
use pocketmine\world\shape\shapes\LineShape;
use pocketmine\world\World;
use function array_keys;

final class WorldShapeTest extends TestCase{

	private World $world;

	/** @var \ArrayObject<int, float|int> */
	private \ArrayObject $queried;

	protected function setUp() : void{
		Timings::init();
		$server = $this->createStub(Server::class);
		$server->method("getTick")->willReturn(100);

		$this->queried = new \ArrayObject();
		$this->world = new class($this->queried) extends World{
			/** @param \ArrayObject<int, float|int> $queried */
			public function __construct(private \ArrayObject $queried){}

			public function getViewersForPosition(Vector3 $pos) : array{
				$this->queried[] = $pos->x;
				return [];
			}
		};
		(new \ReflectionProperty(World::class, "server"))->setValue($this->world, $server);
	}

	private function line(float $x) : LineShape{
		return new LineShape(new Vector3($x, 64, 0), new Vector3($x + 1, 65, 1));
	}

	public function testRemoveAfterMoveNotifiesViewersOfTheNewPosition() : void{
		$handle = $this->world->addShape(new Vector3(0, 64, 0), $this->line(0));
		$handle->update($this->line(500), new Vector3(500, 64, 0));
		$this->queried->exchangeArray([]);

		$handle->remove();

		self::assertEquals([500], $this->queried->getArrayCopy());
	}

	public function testMovedShapeLeavesItsOldChunk() : void{
		$handle = $this->world->addShape(new Vector3(0, 64, 0), $this->line(0));
		$handle->update($this->line(500), new Vector3(500, 64, 0));

		self::assertCount(0, $this->world->getChunkShapes(0, 0));
		self::assertCount(1, $this->world->getChunkShapes(31, 0));

		$handle->remove();
		self::assertCount(0, $this->world->getChunkShapes(31, 0));
	}

	public function testTemporaryShapeWithoutDurationIsStillScheduled() : void{
		$handle = $this->world->addTemporaryShape(new Vector3(0, 64, 0), $this->line(0), 0);

		$timers = (new \ReflectionProperty(World::class, "temporaryShapeTimers"))->getValue($this->world);
		self::assertSame([101], array_keys($timers));
		self::assertSame([$handle], $timers[101]);
	}
}