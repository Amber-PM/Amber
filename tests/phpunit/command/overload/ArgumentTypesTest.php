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
use pocketmine\item\Item;

final class ArgumentTypesTest extends TestCase{

	public function testRegisteredTypeIsUsedWithoutExplicitParsers() : void{
		ArgumentTypes::register(ArgumentTypesTestArena::class, fn() => new ArgumentTypesTestArenaParser());

		$overload = new CommandOverload(fn(CommandSender $sender, ?ArgumentTypesTestArena $arena = null) => $arena?->name);
		$sender = $this->createStub(CommandSender::class);
		$attempt = $overload->tryParse($sender, ["sky"]);

		self::assertTrue($attempt->isOk());
		self::assertSame("sky", $overload->call($sender, $attempt->getValues()));

		$hint = $overload->getParameterDefinitions()[0]["parser"]->getHint();
		self::assertSame(ParameterHintType::OPTIONS, $hint->getType());
		self::assertSame(["sky", "lava"], $hint->getOptions());
	}

	public function testItemParametersNeedNoExplicitParser() : void{
		$overload = new CommandOverload(fn(CommandSender $sender, Item $item) => $item);

		self::assertInstanceOf(ItemArgumentParser::class, $overload->getParameterDefinitions()[0]["parser"]);
	}

	public function testExplicitParserWinsOverTheRegistry() : void{
		$overload = new CommandOverload(
			fn(CommandSender $sender, string $text) => $text,
			explicitParsers: ["text" => new GreedyStringArgumentParser()]
		);

		self::assertSame(ParameterHintType::TEXT, $overload->getParameterDefinitions()[0]["parser"]->getHint()->getType());
	}

	public function testBuiltInTypesCannotBeReplaced() : void{
		$this->expectException(\InvalidArgumentException::class);

		ArgumentTypes::register("INT", fn() => new StringArgumentParser());
	}

	public function testUnknownTypeIsRejected() : void{
		$this->expectException(\RuntimeException::class);

		new CommandOverload(fn(CommandSender $sender, \DateTime $date) => null);
	}
}

final class ArgumentTypesTestArena{
	public function __construct(public readonly string $name){}
}

final class ArgumentTypesTestArenaParser implements ArgumentParser{
	public function getConsumedTokens() : int{
		return 1;
	}

	public function getTypeHint() : string{
		return "arena";
	}

	public function getHint() : ParameterHint{
		return ParameterHint::options(["sky", "lava"]);
	}

	public function parse(array $tokens, CommandSender $sender, array $previousValues) : ParseResult{
		return ParseResult::ok(new ArgumentTypesTestArena($tokens[0]));
	}
}
