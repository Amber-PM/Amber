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

use Logger;
use PHPUnit\Framework\TestCase;
use pocketmine\block\Block;
use pocketmine\entity\AttributeMap;
use pocketmine\entity\effect\EffectManager;
use pocketmine\entity\Entity;
use pocketmine\entity\EntitySizeInfo;
use pocketmine\entity\ExperienceManager;
use pocketmine\entity\Human;
use pocketmine\entity\HungerManager;
use pocketmine\entity\Living;
use pocketmine\entity\Location;
use pocketmine\event\Cancellable;
use pocketmine\event\EventPriority;
use pocketmine\event\HandlerListManager;
use pocketmine\event\player\PlayerClickEvent;
use pocketmine\event\player\PlayerInteractEvent;
use pocketmine\event\player\PlayerMissSwingEvent;
use pocketmine\inventory\ArmorInventory;
use pocketmine\inventory\PlayerCraftingInventory;
use pocketmine\inventory\PlayerCursorInventory;
use pocketmine\inventory\PlayerEnderInventory;
use pocketmine\inventory\PlayerInventory;
use pocketmine\inventory\PlayerOffHandInventory;
use pocketmine\item\VanillaItems;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\NetworkSession;
use pocketmine\plugin\Plugin;
use pocketmine\plugin\PluginManager;
use pocketmine\Server;
use pocketmine\world\World;
use ReflectionClass;
use ReflectionProperty;
use Ramsey\Uuid\Uuid;

final class PlayerClickEventTest extends TestCase{

	private Plugin $plugin;
	private PluginManager $pluginManager;
	private bool $connected = true;
	private World $world;
	/** @var string[] */
	private array $log = [];

	public static function setUpBeforeClass() : void{
		\pocketmine\timings\Timings::init();
	}

	protected function setUp() : void{
		HandlerListManager::global()->unregisterAll();
		$this->connected = true;
		$this->log = [];
		$this->plugin = self::createStub(Plugin::class);
		$this->plugin->method('isEnabled')->willReturn(true);
		$this->pluginManager = new PluginManager($this->createMock(Server::class), null);
	}

	protected function tearDown() : void{
		//destroying a connected player tries to disconnect it
		$this->connected = false;
	}

	public static function tearDownAfterClass() : void{
		HandlerListManager::global()->unregisterAll();
	}

	private function listen(string $event, string $name, int $priority = EventPriority::NORMAL, ?\Closure $then = null) : void{
		$this->pluginManager->registerEvent($event, function($e) use ($name, $then) : void{
			$this->log[] = $name;
			if($then !== null){
				$then($e);
			}
		}, $priority, $this->plugin, true);
	}

	private function createTestPlayer() : Player{
		$session = $this->getMockBuilder(NetworkSession::class)->disableOriginalConstructor()->getMock();
		$player = $this->getMockBuilder(Player::class)
			->disableOriginalConstructor()
			->onlyMethods(["getName", "getUniqueId", "isCreative", "isSpectator", "getViewers", "broadcastSound", "broadcastAnimation", "getNetworkSession", "isConnected"])
			->getMock();

		(new ReflectionProperty(Entity::class, "closed"))->setValue($player, false);
		(new ReflectionProperty(Entity::class, "id"))->setValue($player, 100);
		(new ReflectionProperty(Player::class, "logger"))->setValue($player, $this->createMock(Logger::class));
		(new ReflectionProperty(Player::class, "networkSession"))->setValue($player, $session);
		(new ReflectionProperty(Living::class, "effectManager"))->setValue($player, new EffectManager($player));
		(new ReflectionProperty(Entity::class, "attributeMap"))->setValue($player, new AttributeMap());
		(new ReflectionClass(Player::class))->getMethod("addAttributes")->invoke($player);
		(new ReflectionProperty(Living::class, "armorInventory"))->setValue($player, new ArmorInventory($player));
		(new ReflectionProperty(Entity::class, "size"))->setValue($player, new EntitySizeInfo(1.8, 0.6, 1.62));

		$this->world = $this->createMock(World::class);
		$this->world->method("isLoaded")->willReturn(true);
		$this->world->method("isInLoadedTerrain")->willReturn(true);
		$location = new Location(0.0, 10.0, 0.0, $this->world, 0.0, 0.0);
		(new ReflectionProperty(Entity::class, "location"))->setValue($player, $location);
		(new ReflectionProperty(Entity::class, "boundingBox"))->setValue($player, new AxisAlignedBB(-0.3, 10, -0.3, 0.3, 11.8, 0.3));
		(new ReflectionProperty(Human::class, "inventory"))->setValue($player, new PlayerInventory($player));
		(new ReflectionProperty(Human::class, "offHandInventory"))->setValue($player, new PlayerOffHandInventory($player));
		(new ReflectionProperty(Human::class, "enderInventory"))->setValue($player, new PlayerEnderInventory($player));
		(new ReflectionProperty(Player::class, "cursorInventory"))->setValue($player, new PlayerCursorInventory($player));
		(new ReflectionProperty(Player::class, "craftingGrid"))->setValue($player, new PlayerCraftingInventory($player));
		(new ReflectionProperty(Human::class, "hungerManager"))->setValue($player, new HungerManager($player));
		(new ReflectionProperty(Human::class, "xpManager"))->setValue($player, new ExperienceManager($player));
		(new ReflectionProperty(Player::class, "gamemode"))->setValue($player, GameMode::SURVIVAL);

		$player->method("getName")->willReturn("Clicker");
		$player->method("getUniqueId")->willReturn(Uuid::uuid4());
		$player->method("isCreative")->willReturn(false);
		$player->method("isSpectator")->willReturn(false);
		$player->method("getViewers")->willReturn([]);
		$player->method("getNetworkSession")->willReturn($session);
		$player->method("isConnected")->willReturnCallback(fn() : bool => $this->connected);

		return $player;
	}

	private function createBlock() : Block{
		$block = $this->createMock(Block::class);
		$block->method("onAttack")->willReturn(true);
		return $block;
	}

	private function createEntity(bool $alive = true) : Entity{
		$entity = $this->createMock(Entity::class);
		//a mock must not try to close itself on destruct
		(new ReflectionProperty(Entity::class, "closed"))->setValue($entity, true);
		$entity->method("isAlive")->willReturn($alive);
		$entity->method("getId")->willReturn(200);
		$location = new Location(0.0, 10.0, 1.0, $this->world, 0.0, 0.0);
		$entity->method("getLocation")->willReturn($location);
		$entity->method("getPosition")->willReturn($location->asPosition());
		(new ReflectionProperty(Entity::class, "size"))->setValue($entity, new EntitySizeInfo(1.8, 0.6, 1.62));
		return $entity;
	}

	public function testEventDescribesAnAirClick() : void{
		$player = $this->createTestPlayer();
		$event = PlayerClickEvent::air($player);

		self::assertSame($player, $event->getPlayer());
		self::assertSame(PlayerClickEvent::TARGET_AIR, $event->getTargetType());
		self::assertNull($event->getBlock());
		self::assertNull($event->getEntity());
	}

	public function testEventDescribesABlockClick() : void{
		$player = $this->createTestPlayer();
		$block = $this->createBlock();
		$event = PlayerClickEvent::block($player, $block);

		self::assertSame(PlayerClickEvent::TARGET_BLOCK, $event->getTargetType());
		self::assertSame($block, $event->getBlock());
		self::assertNull($event->getEntity());
	}

	public function testEventDescribesAnEntityClick() : void{
		$player = $this->createTestPlayer();
		$entity = $this->createEntity();
		$event = PlayerClickEvent::entity($player, $entity);

		self::assertSame(PlayerClickEvent::TARGET_ENTITY, $event->getTargetType());
		self::assertSame($entity, $event->getEntity());
		self::assertNull($event->getBlock());
	}

	public function testTargetTypesAreDistinct() : void{
		self::assertCount(3, array_unique([PlayerClickEvent::TARGET_AIR, PlayerClickEvent::TARGET_BLOCK, PlayerClickEvent::TARGET_ENTITY]));
	}

	public function testEventReportsACopyOfTheHeldItem() : void{
		$player = $this->createTestPlayer();
		$player->getInventory()->setItemInHand(VanillaItems::DIAMOND_SWORD());
		$event = PlayerClickEvent::air($player);

		$first = $event->getItem();
		$first->setCount(5);
		$player->getInventory()->setItemInHand(VanillaItems::APPLE());

		self::assertTrue($event->getItem()->equals(VanillaItems::DIAMOND_SWORD()), "The item is the one held at the time of the click");
		self::assertSame(1, $event->getItem()->getCount(), "A handler changing the returned item must not change the event");
	}

	public function testEventCannotBeCancelled() : void{
		self::assertNotInstanceOf(Cancellable::class, PlayerClickEvent::air($this->createTestPlayer()));
		self::assertFalse((new ReflectionClass(PlayerClickEvent::class))->getConstructor()?->isPublic(), "Events are built with the named constructors");
	}

	public function testMissSwingCallsTheClickBeforeTheMissSwingEvent() : void{
		$player = $this->createTestPlayer();
		$this->listen(PlayerClickEvent::class, "click", EventPriority::MONITOR, function(PlayerClickEvent $e) use ($player) : void{
			self::assertSame($player, $e->getPlayer());
			self::assertSame(PlayerClickEvent::TARGET_AIR, $e->getTargetType());
		});
		$this->listen(PlayerMissSwingEvent::class, "missSwing", EventPriority::MONITOR);

		$player->missSwing();

		self::assertSame(["click", "missSwing"], $this->log);
	}

	public function testMissSwingClickIsCalledEvenWhenTheSwingIsCancelled() : void{
		$player = $this->createTestPlayer();
		$this->listen(PlayerClickEvent::class, "click", EventPriority::MONITOR);
		$this->listen(PlayerMissSwingEvent::class, "cancel", EventPriority::LOWEST, static fn(PlayerMissSwingEvent $e) => $e->cancel());

		$player->missSwing();

		self::assertSame(["click", "cancel"], $this->log, "The click is called before the swing event even though the swing ends up cancelled");
	}

	public function testBlockClickIsCalledBeforeTheInteractEventAndCarriesTheBlock() : void{
		$player = $this->createTestPlayer();
		$block = $this->createBlock();
		$this->world->method("getBlock")->willReturn($block);
		$this->listen(PlayerClickEvent::class, "click", EventPriority::MONITOR, function(PlayerClickEvent $e) use ($block) : void{
			self::assertSame(PlayerClickEvent::TARGET_BLOCK, $e->getTargetType());
			self::assertSame($block, $e->getBlock());
		});
		$this->listen(PlayerInteractEvent::class, "interact", EventPriority::MONITOR);

		self::assertTrue($player->attackBlock(new Vector3(1, 10, 1), 1));

		self::assertSame(["click", "interact"], $this->log);
	}

	public function testBlockClickIsCalledEvenWhenTheInteractionIsCancelled() : void{
		$player = $this->createTestPlayer();
		$this->world->method("getBlock")->willReturn($this->createBlock());
		$this->listen(PlayerClickEvent::class, "click", EventPriority::MONITOR);
		$this->listen(PlayerInteractEvent::class, "cancel", EventPriority::LOWEST, static fn(PlayerInteractEvent $e) => $e->cancel());

		self::assertFalse($player->attackBlock(new Vector3(1, 10, 1), 1));

		self::assertSame(["click", "cancel"], $this->log);
	}

	public function testBlockClickIsNotCalledForABlockFarOutOfRange() : void{
		$player = $this->createTestPlayer();
		$this->world->expects(self::never())->method("getBlock");
		$this->listen(PlayerClickEvent::class, "click");

		self::assertFalse($player->attackBlock(new Vector3(1000, 10, 0), 1));

		self::assertSame([], $this->log);
	}

	public function testEntityClickIsCalledForADeadEntity() : void{
		$player = $this->createTestPlayer();
		$entity = $this->createEntity(false);
		$this->listen(PlayerClickEvent::class, "click", EventPriority::MONITOR, function(PlayerClickEvent $e) use ($entity) : void{
			self::assertSame(PlayerClickEvent::TARGET_ENTITY, $e->getTargetType());
			self::assertSame($entity, $e->getEntity());
		});

		self::assertFalse($player->attackEntity($entity));

		self::assertSame(["click"], $this->log, "A click the server rejects still counts as a click");
	}

	public function testEntityClickIsCalledBeforeTheDamageEvent() : void{
		$player = $this->createTestPlayer();
		$entity = $this->createEntity();
		$entity->method("attack")->willReturnCallback(function() : void{ $this->log[] = "attack"; });
		$this->listen(PlayerClickEvent::class, "click", EventPriority::MONITOR);

		$player->attackEntity($entity);

		self::assertSame("click", $this->log[0]);
		self::assertContains("attack", $this->log);
	}

	public function testAKickedPlayerDoesNotSwingAfterTheClick() : void{
		$player = $this->createTestPlayer();
		$this->listen(PlayerClickEvent::class, "click", EventPriority::NORMAL, function() : void{ $this->connected = false; });
		$this->listen(PlayerMissSwingEvent::class, "missSwing");

		$player->missSwing();

		self::assertSame(["click"], $this->log);
	}

	public function testAKickedPlayerDoesNotBreakABlockAfterTheClick() : void{
		$player = $this->createTestPlayer();
		$block = $this->createBlock();
		$block->expects(self::never())->method("onAttack");
		$this->world->method("getBlock")->willReturn($block);
		$this->listen(PlayerClickEvent::class, "click", EventPriority::NORMAL, function() : void{ $this->connected = false; });
		$this->listen(PlayerInteractEvent::class, "interact");

		self::assertFalse($player->attackBlock(new Vector3(1, 10, 1), 1));

		self::assertSame(["click"], $this->log);
	}

	public function testAKickedPlayerDoesNotHitAnEntityAfterTheClick() : void{
		$player = $this->createTestPlayer();
		$entity = $this->createEntity();
		$entity->expects(self::never())->method("attack");
		$this->listen(PlayerClickEvent::class, "click", EventPriority::NORMAL, function() : void{ $this->connected = false; });

		self::assertFalse($player->attackEntity($entity));

		self::assertSame(["click"], $this->log);
	}

	public function testEveryClickIsCounted() : void{
		$player = $this->createTestPlayer();
		$this->world->method("getBlock")->willReturn($this->createBlock());
		$counts = [];
		$this->pluginManager->registerEvent(PlayerClickEvent::class, function(PlayerClickEvent $e) use (&$counts) : void{
			$counts[$e->getTargetType()] = ($counts[$e->getTargetType()] ?? 0) + 1;
		}, EventPriority::MONITOR, $this->plugin);

		for($i = 0; $i < 3; ++$i){
			$player->missSwing();
		}
		$player->attackBlock(new Vector3(1, 10, 1), 1);
		$player->attackEntity($this->createEntity(false));
		$player->attackEntity($this->createEntity(false));

		self::assertSame([
			PlayerClickEvent::TARGET_AIR => 3,
			PlayerClickEvent::TARGET_BLOCK => 1,
			PlayerClickEvent::TARGET_ENTITY => 2
		], $counts);
	}
}
