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

namespace pocketmine\entity;

use PHPUnit\Framework\TestCase;
use pocketmine\entity\effect\EffectManager;
use pocketmine\entity\effect\VanillaEffects;
use pocketmine\inventory\ArmorInventory;
use pocketmine\inventory\CallbackInventoryListener;
use pocketmine\inventory\PlayerEnderInventory;
use pocketmine\inventory\PlayerInventory;
use pocketmine\inventory\PlayerOffHandInventory;
use pocketmine\item\enchantment\EnchantmentInstance;
use pocketmine\item\enchantment\VanillaEnchantments;
use pocketmine\item\Item;
use pocketmine\item\ItemIdentifier;
use pocketmine\item\ItemTypeIds;
use pocketmine\item\VanillaItems;
use pocketmine\math\Vector3;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataCollection;
use PHPUnit\Framework\MockObject\MockObject;
use pocketmine\timings\Timings;
use pocketmine\world\World;
use pocketmine\world\WorldManager;
use ReflectionMethod;
use ReflectionProperty;
use function array_key_exists;

final class ArmorTickSyncTest extends TestCase{

	/** @var array<int, Entity> */
	private static array $entities = [];
	private World $world;
	private static int $nextId = 1;

	protected function setUp() : void{
		Timings::init();
		self::$entities = [];
		$worldManager = $this->createMock(WorldManager::class);
		$worldManager->method("findEntity")->willReturnCallback(fn(int $id) : ?Entity => array_key_exists($id, self::$entities) ? self::$entities[$id] : null);
		$server = $this->createMock(\pocketmine\Server::class);
		$server->method("getWorldManager")->willReturn($worldManager);
		$world = $this->createMock(World::class);
		$world->method("isLoaded")->willReturn(true);
		$world->method("getServer")->willReturn($server);
		$this->world = $world;
	}

	protected function tearDown() : void{
		\pocketmine\event\HandlerListManager::global()->unregisterAll();
	}

	/**
	 * @param list<string> $mocked
	 */
	private function human(array $mocked = []) : Human&MockObject{
		$human = $this->getMockBuilder(Human::class)->disableOriginalConstructor()->onlyMethods(["broadcastSound", "isUnderwater", "getViewers", ...$mocked])->getMock();
		$human->method("isUnderwater")->willReturn(false);
		$id = self::$nextId++;
		(new ReflectionProperty(Entity::class, "id"))->setValue($human, $id);
		self::$entities[$id] = $human;
		(new ReflectionProperty(Entity::class, "networkProperties"))->setValue($human, new EntityMetadataCollection());
		(new ReflectionProperty(Entity::class, "size"))->setValue($human, new EntitySizeInfo(1.8, 0.6, 1.62));
		(new ReflectionProperty(Entity::class, "scale"))->setValue($human, 1.0);
		(new ReflectionProperty(Entity::class, "location"))->setValue($human, new Location(0, 0, 0, $this->world, 0.0, 0.0));
		(new ReflectionProperty(Entity::class, "attributeMap"))->setValue($human, new AttributeMap());
		(new \ReflectionClass(Human::class))->getMethod("addAttributes")->invoke($human);
		(new ReflectionMethod(Living::class, "initEntity"))->invoke($human, new CompoundTag());
		(new ReflectionProperty(Human::class, "inventory"))->setValue($human, new PlayerInventory($human));
		(new ReflectionProperty(Human::class, "offHandInventory"))->setValue($human, new PlayerOffHandInventory($human));
		(new ReflectionProperty(Human::class, "enderInventory"))->setValue($human, new PlayerEnderInventory($human));
		(new ReflectionProperty(Entity::class, "motion"))->setValue($human, Vector3::zero());
		(new ReflectionProperty(Entity::class, "closed"))->setValue($human, false);
		return $human;
	}

	private function wearFullSet(Human $human, ?EnchantmentInstance $enchantment = null) : void{
		$pieces = [VanillaItems::DIAMOND_HELMET(), VanillaItems::DIAMOND_CHESTPLATE(), VanillaItems::DIAMOND_LEGGINGS(), VanillaItems::DIAMOND_BOOTS()];
		foreach($pieces as $slot => $item){
			if($enchantment !== null){
				$item->addEnchantment($enchantment);
			}
			$human->getArmorInventory()->setItem($slot, $item);
		}
	}

	private function countChanges(Human $human) : \stdClass{
		$counter = new \stdClass();
		$counter->n = 0;
		$human->getArmorInventory()->getListeners()->add(CallbackInventoryListener::onAnyChange(function() use ($counter) : void{
			++$counter->n;
		}));
		return $counter;
	}

	public function testCustomTickedArmorIsDetectedAndApplied() : void{
		$human = $this->human();
		$helmet = new class(new ItemIdentifier(ItemTypeIds::newId()), "ticked helmet") extends Item{
			public function onTickWorn(Living $entity) : bool{
				$this->setCount($this->getCount() + 1);
				return true;
			}
		};
		(new ReflectionMethod(Entity::class, "recalculateBoundingBox"))->invoke($human);
		$tick = new ReflectionMethod(Living::class, "entityBaseTick");
		$flag = new ReflectionProperty(Living::class, "wearsTickedArmor");

		$human->getArmorInventory()->setHelmet(VanillaItems::DIAMOND_HELMET());
		$tick->invoke($human, 1);
		self::assertFalse($flag->getValue($human));

		$human->getArmorInventory()->setHelmet($helmet);
		self::assertNull($flag->getValue($human));
		$tick->invoke($human, 1);
		$tick->invoke($human, 1);
		self::assertSame(3, $human->getArmorInventory()->getHelmet()->getCount());

		$human->getArmorInventory()->setHelmet(VanillaItems::TURTLE_HELMET());
		$tick->invoke($human, 1);
		self::assertTrue($flag->getValue($human));
		self::assertNotNull($human->getEffects()->get(VanillaEffects::WATER_BREATHING()));

		$human->getArmorInventory()->setContents([]);
		self::assertNull($flag->getValue($human));
		$tick->invoke($human, 1);
		self::assertFalse($flag->getValue($human));
	}

	public function testPlainArmorTickDoesNotTouchInventory() : void{
		$human = $this->human();
		$this->wearFullSet($human, new EnchantmentInstance(VanillaEnchantments::PROTECTION(), 4));
		$before = $human->getArmorInventory()->getContents();
		$changes = $this->countChanges($human);
		foreach($human->getArmorInventory()->getContents() as $item){
			self::assertFalse($item->onTickWorn($human));
		}
		self::assertSame(0, $changes->n);
		foreach($human->getArmorInventory()->getContents() as $slot => $item){
			self::assertTrue($item->equalsExact($before[$slot]));
		}
	}

	public function testTurtleHelmetRefreshesWaterBreathingEveryTick() : void{
		$human = $this->human();
		$adds = new \stdClass();
		$adds->n = 0;
		$human->getEffects()->getEffectAddHooks()->add(function() use ($adds) : void{
			++$adds->n;
		});
		$helmet = VanillaItems::TURTLE_HELMET();
		for($tick = 0; $tick < 20; ++$tick){
			$human->getEffects()->tick();
			self::assertTrue($helmet->onTickWorn($human));
		}
		self::assertSame(20, $adds->n);
		self::assertSame(200, $human->getEffects()->get(VanillaEffects::WATER_BREATHING())?->getDuration());
	}
}
