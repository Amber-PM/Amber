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

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use pocketmine\command\CommandSender;
use pocketmine\entity\Entity;
use pocketmine\math\Vector3;
use pocketmine\player\GameMode;
use pocketmine\player\Player;
use pocketmine\Server;
use pocketmine\world\Position;
use pocketmine\world\World;

final class PlayerSelectorTest extends TestCase{

	private World $world;

	protected function setUp() : void{
		$this->world = $this->createStub(World::class);
		$this->world->method("isLoaded")->willReturn(true);
	}

	/**
	 * @phpstan-return Player&MockObject
	 */
	private function player(string $name, float $x, GameMode $mode = GameMode::SURVIVAL) : Player{
		$player = $this->getMockBuilder(Player::class)->disableOriginalConstructor()->onlyMethods(["getName", "getGamemode", "isConnected", "getWorld", "getPosition", "getServer"])->getMock();
		(new \ReflectionProperty(Entity::class, "closed"))->setValue($player, true);
		(new \ReflectionProperty(Player::class, "logger"))->setValue($player, $this->createStub(\Logger::class));
		$player->method("getName")->willReturn($name);
		$player->method("getGamemode")->willReturn($mode);
		$player->method("isConnected")->willReturn(true);
		$player->method("getWorld")->willReturn($this->world);
		$player->method("getPosition")->willReturn(new Position($x, 0, 0, $this->world));
		return $player;
	}

	/**
	 * @param Player[] $online
	 * @phpstan-param (Player&MockObject)|null $self
	 */
	private function sender(array $online, ?Player $self = null) : CommandSender{
		$server = $this->createStub(Server::class);
		$server->method("getOnlinePlayers")->willReturn($online);
		$sender = $self ?? $this->createStub(CommandSender::class);
		if($self === null){
			$sender->method("getServer")->willReturn($server);
		}else{
			$self->method("getServer")->willReturn($server);
		}
		return $sender;
	}

	public function testAllSelectorReturnsEveryPlayer() : void{
		$a = $this->player("A", 0);
		$b = $this->player("B", 5);
		$result = PlayerSelector::resolve("@a", $this->sender([$a, $b]), true);

		self::assertTrue($result->isOk());
		self::assertSame([$a, $b], $result->getValue()->getPlayers());
	}

	public function testSingleTargetRejectsMoreThanOnePlayer() : void{
		$sender = $this->sender([$this->player("A", 0), $this->player("B", 5)]);

		self::assertFalse(PlayerSelector::resolve("@a", $sender, false)->isOk());
	}

	public function testSingleTargetReturnsThePlayerWhenOnlyOneMatches() : void{
		$a = $this->player("A", 0);
		$result = PlayerSelector::resolve("@a[name=a]", $this->sender([$a, $this->player("B", 5)]), false);

		self::assertSame($a, $result->getValue());
	}

	public function testSelfSelectorNeedsAPlayerSender() : void{
		self::assertFalse(PlayerSelector::resolve("@s", $this->sender([]), false)->isOk());

		$self = $this->player("Me", 0);
		self::assertSame($self, PlayerSelector::resolve("@s", $this->sender([$self], $self), false)->getValue());
	}

	public function testNearestSelectorPicksTheClosestPlayer() : void{
		$self = $this->player("Me", 0);
		$near = $this->player("Near", 2);
		$far = $this->player("Far", 9);
		$sender = $this->sender([$far, $near], $self);

		self::assertSame($near, PlayerSelector::resolve("@p", $sender, false)->getValue());
		self::assertFalse(PlayerSelector::resolve("@p", $this->sender([$near]), false)->isOk());
	}

	public function testDistanceFiltersUseTheSenderPosition() : void{
		$self = $this->player("Me", 0);
		$near = $this->player("Near", 2);
		$far = $this->player("Far", 9);
		$sender = $this->sender([$near, $far], $self);

		self::assertSame([$near], PlayerSelector::resolve("@a[r=5]", $sender, true)->getValue()->getPlayers());
		self::assertSame([$far], PlayerSelector::resolve("@a[rm=5]", $sender, true)->getValue()->getPlayers());
		self::assertFalse(PlayerSelector::resolve("@a[r=5]", $this->sender([$near]), true)->isOk());
	}

	public function testGameModeNameAndCountFilters() : void{
		$a = $this->player("A", 0);
		$b = $this->player("B", 1, GameMode::CREATIVE);
		$c = $this->player("C", 2, GameMode::CREATIVE);
		$sender = $this->sender([$a, $b, $c]);

		self::assertSame([$b, $c], PlayerSelector::resolve("@a[m=creative]", $sender, true)->getValue()->getPlayers());
		self::assertSame([$a, $c], PlayerSelector::resolve("@a[name=!b]", $sender, true)->getValue()->getPlayers());
		self::assertSame([$a], PlayerSelector::resolve("@a[c=1]", $sender, true)->getValue()->getPlayers());
		self::assertSame([$c], PlayerSelector::resolve("@a[c=-1]", $sender, true)->getValue()->getPlayers());
	}

	/**
	 * @return string[][]
	 */
	public static function invalidSelectorProvider() : array{
		return [["@a[foo=1]"], ["@a[r=x]"], ["@a[m=nope]"], ["@a[c=0]"], ["@a[r]"], ["@a[name=nobody]"]];
	}

	/**
	 * @dataProvider invalidSelectorProvider
	 */
	public function testInvalidFiltersAreRejected(string $selector) : void{
		$sender = $this->sender([$this->player("A", 0)]);

		self::assertFalse(PlayerSelector::resolve($selector, $sender, true)->isOk());
	}

	public function testQuotedNamesAreAccepted() : void{
		$steve = $this->player("Steve", 0);
		$jobs = $this->player("Steve Jobs", 5);
		$sender = $this->sender([$steve, $jobs]);

		self::assertSame([$steve], PlayerSelector::resolve('@a[name="Steve"]', $sender, true)->getValue()->getPlayers());
		self::assertSame([$jobs], PlayerSelector::resolve('@a[c=1,name="steve jobs"]', $sender, true)->getValue()->getPlayers());
		self::assertSame([$jobs], PlayerSelector::resolve('@a[name=!"Steve"]', $sender, true)->getValue()->getPlayers());
		self::assertFalse(PlayerSelector::resolve('@a[name="Steve,c=1"]', $sender, true)->isOk());
		self::assertFalse(PlayerSelector::resolve('@a[name=""]', $sender, true)->isOk());
	}

	public function testDistanceFiltersIgnoreOtherWorlds() : void{
		$self = $this->player("Me", 0);
		$near = $this->player("Near", 10);
		$home = $this->world;
		$this->world = $this->createStub(World::class);
		$this->world->method("isLoaded")->willReturn(true);
		$other = $this->player("Other", 10);
		$this->world = $home;
		$sender = $this->sender([$self, $near, $other], $self);

		self::assertSame([$near], PlayerSelector::resolve("@a[rm=5]", $sender, true)->getValue()->getPlayers());
		self::assertSame([$self, $near], PlayerSelector::resolve("@a[r=50]", $sender, true)->getValue()->getPlayers());
	}

	public function testRelativeCoordinatesFollowEachSelectedPlayer() : void{
		$a = $this->player("A", 10);
		$b = $this->player("B", 20);
		$sender = $this->sender([$a, $b]);
		$calls = [];
		$overload = new CommandOverload(
			function(CommandSender $sender, Player $subject, Vector3 $position) use (&$calls) : void{
				$calls[] = [$subject->getName(), $position->x, $position->y, $position->z];
			},
			explicitParsers: ["subject" => new PlayerArgumentParser(true), "position" => new Vector3ArgumentParser(baseParamIndex: 0)]
		);

		$attempt = $overload->tryParse($sender, ["@a", "~1", "~5", "7"]);
		self::assertTrue($attempt->isOk());
		$overload->call($sender, $attempt->getValues());
		self::assertSame([["A", 11.0, 5.0, 7.0], ["B", 21.0, 5.0, 7.0]], $calls);

		$calls = [];
		$attempt = $overload->tryParse($sender, ["@a", "1", "2", "3"]);
		self::assertTrue($attempt->isOk());
		$overload->call($sender, $attempt->getValues());
		self::assertSame([["A", 1.0, 2.0, 3.0], ["B", 1.0, 2.0, 3.0]], $calls);

		self::assertFalse($overload->tryParse($sender, ["@a", "~29999985", "~", "~"])->isOk());
		self::assertFalse($overload->tryParse($sender, ["@a", "~x", "~", "~"])->isOk());
	}

	public function testOnlySelectorSyntaxIsRecognised() : void{
		self::assertTrue(PlayerSelector::isSelector("@a"));
		self::assertTrue(PlayerSelector::isSelector("@r[c=2]"));
		self::assertFalse(PlayerSelector::isSelector("@x"));
		self::assertFalse(PlayerSelector::isSelector("Steve"));
	}

	public function testHandlerRunsOncePerSelectedPlayer() : void{
		$a = $this->player("A", 0);
		$b = $this->player("B", 5);
		$sender = $this->sender([$a, $b]);
		$seen = [];
		$overload = new CommandOverload(function(CommandSender $sender, Player $target) use (&$seen){
			$seen[] = $target;
			return true;
		}, null, ["target" => new PlayerArgumentParser(true)]);

		$attempt = $overload->tryParse($sender, ["@a"]);
		self::assertTrue($attempt->isOk());
		self::assertTrue($overload->call($sender, $attempt->getValues()));
		self::assertSame([$a, $b], $seen);
	}
}