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


namespace pocketmine\command;

use PHPUnit\Framework\TestCase;
use pocketmine\lang\Translatable;
use pocketmine\permission\DefaultPermissions;
use pocketmine\Server;
use pocketmine\timings\Timings;

final class DefaultCommandsTest extends TestCase{

	private SimpleCommandMap $map;

	protected function setUp() : void{
		Timings::init();
		DefaultPermissions::registerCorePermissions();
		$this->map = new SimpleCommandMap($this->createStub(Server::class));
	}

	public function testEveryDefaultCommandIsRegistered() : void{
		$commands = $this->map->getCommands();

		self::assertNotEmpty($commands);
		foreach(["kill", "tp", "gamemode", "xp", "give", "effect", "title", "world", "time"] as $name){
			self::assertArrayHasKey($name, $commands);
		}
	}

	public function testEveryDefaultCommandHasPermissionsAndUsage() : void{
		foreach($this->map->getCommands() as $name => $command){
			self::assertNotSame([], $command->getPermissions(), "Command $name has no permissions");
			$usage = $command->getUsage();
			self::assertTrue($usage instanceof Translatable || $usage !== "", "Command $name has no usage");
		}
	}

	public function testEveryOverloadedCommandDeclaresOverloads() : void{
		foreach($this->map->getCommands() as $name => $command){
			if($command instanceof OverloadedCommand){
				self::assertNotSame([], $command->getOverloads(), "Command $name has no overloads");
			}
		}
	}
}