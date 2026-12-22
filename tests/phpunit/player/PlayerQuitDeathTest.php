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

namespace pocketmine\player;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use pocketmine\entity\Attribute;
use pocketmine\entity\AttributeFactory;
use pocketmine\entity\Entity;
use pocketmine\entity\Living;
use pocketmine\entity\Location;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\world\World;

final class PlayerQuitDeathTest extends TestCase{

	private static function createPlayer(bool $quit) : QuitDeathTestPlayer{
		$player = new QuitDeathTestPlayer();
		$world = (new \ReflectionClass(World::class))->newInstanceWithoutConstructor();
		(new \ReflectionProperty(Entity::class, "location"))->setValue($player, new Location(0, 64, 0, $world, 0, 0));
		(new \ReflectionProperty(Entity::class, "needsDespawn"))->setValue($player, $quit);
		(new \ReflectionProperty(Entity::class, "justCreated"))->setValue($player, false);
		(new \ReflectionProperty(Entity::class, "id"))->setValue($player, 1);
		(new \ReflectionProperty(Living::class, "healthAttr"))->setValue($player, AttributeFactory::getInstance()->mustGet(Attribute::HEALTH));
		return $player;
	}

	/**
	 * @return \Generator<string, array{\Closure(Player) : void}>
	 */
	public static function deathProvider() : \Generator{
		yield "kill" => [static fn(Player $player) => $player->kill()];
		yield "set health" => [static fn(Player $player) => $player->setHealth(0)];
		yield "damage" => [static fn(Player $player) => $player->attack(new EntityDamageEvent($player, EntityDamageEvent::CAUSE_SUICIDE, 1000))];
	}

	/**
	 * @phpstan-param \Closure(Player) : void $die
	 */
	#[DataProvider("deathProvider")]
	public function testPlayerCannotDieAfterQuitting(\Closure $die) : void{
		$player = self::createPlayer(true);
		$die($player);
		self::assertSame(0, $player->deaths);
		self::assertTrue($player->isAlive());
	}

	public function testPlayerCanDieBeforeQuitting() : void{
		$player = self::createPlayer(false);
		$player->kill();
		self::assertSame(1, $player->deaths);
		self::assertFalse($player->isAlive());
	}
}

final class QuitDeathTestPlayer extends Player{
	public int $deaths = 0;

	public function __construct(){}

	public function __destruct(){}

	protected function onDeath() : void{
		++$this->deaths;
	}
}