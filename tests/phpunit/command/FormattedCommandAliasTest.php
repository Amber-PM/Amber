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
use pocketmine\Server;

final class FormattedCommandAliasTest extends TestCase{
	/** @var string[] */
	private array $executed = [];

	private function createCommand(string $name, string $permission) : Command{
		$command = new class($name, function() use ($name) : void{ $this->executed[] = $name; }) extends Command{
			public function __construct(string $name, private \Closure $callback){
				parent::__construct($name);
			}

			public function execute(CommandSender $sender, string $commandLabel, array $args){
				($this->callback)();
				return true;
			}
		};
		(new \ReflectionProperty(Command::class, "permission"))->setValue($command, [$permission]);
		return $command;
	}

	/**
	 * @param Command[] $commands
	 * @phpstan-param array<string, Command> $commands
	 */
	private function createSender(array $commands) : CommandSender{
		$map = $this->createMock(SimpleCommandMap::class);
		$map->method("getCommand")->willReturnCallback(static fn(string $name) => $commands[$name] ?? null);
		$server = $this->createMock(Server::class);
		$server->method("getCommandMap")->willReturn($map);
		$sender = $this->createMock(CommandSender::class);
		$sender->method("getServer")->willReturn($server);
		$sender->method("hasPermission")->willReturnCallback(static fn(string $permission) => $permission === "allowed");
		return $sender;
	}

	public function testTargetPermissionIsChecked() : void{
		$sender = $this->createSender(["a" => $this->createCommand("a", "allowed"), "b" => $this->createCommand("b", "denied")]);
		(new FormattedCommandAlias("alias", ["a", "b", "a"]))->execute($sender, "alias", []);
		self::assertSame(["a", "a"], $this->executed);
	}

	public function testUsableByAnyoneWhoCanUseOneOfItsCommands() : void{
		$sender = $this->createSender(["a" => $this->createCommand("a", "allowed"), "b" => $this->createCommand("b", "denied")]);
		self::assertTrue((new FormattedCommandAlias("alias", ["b", "a"]))->testPermission($sender));
		self::assertFalse((new FormattedCommandAlias("alias", ["b"]))->testPermission($sender));
	}

	public function testRecursiveAliasIsStopped() : void{
		$first = new FormattedCommandAlias("first", ["second"]);
		$second = new FormattedCommandAlias("second", ["first", "a"]);
		$sender = $this->createSender(["first" => $first, "second" => $second, "a" => $this->createCommand("a", "allowed")]);
		$first->execute($sender, "first", []);
		$first->execute($sender, "first", []);
		self::assertSame(["a", "a"], $this->executed);
	}
}
