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

use pocketmine\item\Item;
use pocketmine\math\Vector3;
use pocketmine\player\Player;
use function ltrim;
use function strtolower;

final class ArgumentTypes{

	/**
	 * @var \Closure[]|null
	 * @phpstan-var array<string, \Closure() : ArgumentParser>|null
	 */
	private static ?array $factories = null;

	private function __construct(){}

	/**
	 * @phpstan-param \Closure() : ArgumentParser $factory
	 * @throws \InvalidArgumentException
	 */
	public static function register(string $type, \Closure $factory) : void{
		$key = self::key($type);
		if(isset(self::factories()[$key])){
			throw new \InvalidArgumentException("An argument parser is already registered for type $type");
		}
		self::$factories[$key] = $factory;
	}

	public static function isRegistered(string $type) : bool{
		return isset(self::factories()[self::key($type)]);
	}

	public static function create(string $type) : ?ArgumentParser{
		$factory = self::factories()[self::key($type)] ?? null;
		return $factory !== null ? $factory() : null;
	}

	private static function key(string $type) : string{
		return strtolower(ltrim($type, "\\"));
	}

	/**
	 * @return \Closure[]
	 * @phpstan-return array<string, \Closure() : ArgumentParser>
	 */
	private static function factories() : array{
		return self::$factories ??= [
			"int" => fn() => new IntegerArgumentParser(),
			"float" => fn() => new FloatArgumentParser(),
			"string" => fn() => new StringArgumentParser(),
			"bool" => fn() => new BoolArgumentParser(),
			self::key(Player::class) => fn() => new PlayerArgumentParser(),
			self::key(Vector3::class) => fn() => new Vector3ArgumentParser(),
			self::key(Item::class) => fn() => new ItemArgumentParser(),
		];
	}
}
