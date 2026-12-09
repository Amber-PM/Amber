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

namespace pocketmine\command\overload;

use PHPUnit\Framework\TestCase;
use pocketmine\command\CommandSender;
use pocketmine\math\Vector3;

final class CommandOverloadTest extends TestCase{

	/**
	 * @param string[] $args
	 */
	private function dispatch(CommandOverload $overload, array $args) : mixed{
		$sender = $this->createStub(CommandSender::class);
		$attempt = $overload->tryParse($sender, $args);
		self::assertTrue($attempt->isOk());
		return $overload->call($sender, $attempt->getValues());
	}

	public function testOmittedNullableParameterWithoutDefaultReceivesNull() : void{
		$overload = new CommandOverload(fn(CommandSender $sender, ?string $name) => [$name]);

		self::assertSame([null], $this->dispatch($overload, []));
		self::assertSame(["a"], $this->dispatch($overload, ["a"]));
	}

	public function testOmittedParametersKeepTheirDefaults() : void{
		$overload = new CommandOverload(fn(CommandSender $sender, int $amount = 5, ?string $name = "x") => [$amount, $name]);

		self::assertSame([5, "x"], $this->dispatch($overload, []));
		self::assertSame([2, "x"], $this->dispatch($overload, ["2"]));
	}

	public function testOmittedGreedyParameterKeepsItsDefault() : void{
		$overload = new CommandOverload(fn(CommandSender $sender, string $reason = "none") => $reason, null, ["reason" => new GreedyStringArgumentParser()]);

		self::assertSame("none", $this->dispatch($overload, []));
		self::assertSame("a b", $this->dispatch($overload, ["a", "b"]));
	}

	/**
	 * @return string[][][]
	 */
	public static function incompleteVectorProvider() : array{
		return [[["1"]], [["1", "2"]]];
	}

	/**
	 * @dataProvider incompleteVectorProvider
	 * @param string[] $args
	 */
	public function testIncompleteOptionalVectorIsRejected(array $args) : void{
		$overload = new CommandOverload(fn(CommandSender $sender, ?Vector3 $pos = null) => $pos);

		self::assertFalse($overload->tryParse($this->createStub(CommandSender::class), $args)->isOk());
	}

	public function testOptionalVectorCanBeOmittedOrComplete() : void{
		$overload = new CommandOverload(fn(CommandSender $sender, ?Vector3 $pos = null) => $pos);

		self::assertNull($this->dispatch($overload, []));
		self::assertEquals(new Vector3(1, 2, 3), $this->dispatch($overload, ["1", "2", "3"]));
	}

	public function testEnumValuesMatchIgnoringCaseAndPassTheDeclaredValue() : void{
		$overload = new CommandOverload(
			fn(CommandSender $sender, string $action) => $action,
			explicitParsers: ["action" => new StringArgumentParser(["list", "backup"])]
		);

		self::assertSame("list", $this->dispatch($overload, ["LIST"]));
		self::assertFalse($overload->tryParse($this->createStub(CommandSender::class), ["nope"])->isOk());
	}

	public function testExactEnumValueWinsOverCaseInsensitiveMatch() : void{
		$overload = new CommandOverload(
			fn(CommandSender $sender, string $world) => $world,
			explicitParsers: ["world" => new StringArgumentParser(["Arena", "arena"])]
		);

		self::assertSame("arena", $this->dispatch($overload, ["arena"]));
	}
}
