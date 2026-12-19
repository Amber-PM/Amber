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
use pocketmine\command\overload\StringArgumentParser;
use pocketmine\command\utils\InvalidCommandSyntaxException;
use pocketmine\utils\TextFormat;

final class OverloadedCommandTest extends TestCase{

	/**
	 * @return mixed[][]
	 */
	public static function wrongInputProvider() : array{
		return [
			"typo in the action" => [["sett", "100"], ['"sett" is not one of: set, add']],
			"typo in the value" => [["set", "nigth"], ['"nigth" is not one of: day, night', '"nigth" is not a valid integer']],
			"single word" => [["strat"], ['"strat" is not one of: set, add, start, stop']],
			"missing value" => [["set"], []],
			"too many words" => [["set", "1", "2"], []]
		];
	}

	/**
	 * @dataProvider wrongInputProvider
	 * @param string[] $args
	 * @param string[] $expected
	 */
	public function testErrorsComeFromTheClosestOverloads(array $args, array $expected) : void{
		$command = new class("time") extends OverloadedCommand{
			public function __construct(string $name){
				parent::__construct($name);
				foreach(["start", "stop"] as $action){
					$this->addOverload(fn(CommandSender $sender, string $action) => true, explicitParsers: ["action" => new StringArgumentParser([$action])]);
				}
				$this->addOverload(fn(CommandSender $sender, string $action, string $preset) => true, explicitParsers: [
					"action" => new StringArgumentParser(["set"]),
					"preset" => new StringArgumentParser(["day", "night"])
				]);
				foreach(["set", "add"] as $action){
					$this->addOverload(fn(CommandSender $sender, string $action, int $value) => true, explicitParsers: ["action" => new StringArgumentParser([$action])]);
				}
			}
		};

		$messages = [];
		$sender = $this->createStub(CommandSender::class);
		$sender->method("sendMessage")->willReturnCallback(function(string $message) use (&$messages) : void{
			$messages[] = TextFormat::clean($message);
		});

		try{
			$command->execute($sender, "time", $args);
			self::fail("Invalid input must not run an overload");
		}catch(InvalidCommandSyntaxException){
			self::assertSame($expected, $messages);
		}
	}
}
