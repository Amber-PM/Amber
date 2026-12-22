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

namespace pocketmine\network\mcpe\handler;

use PHPUnit\Framework\TestCase;
use pocketmine\entity\Entity;
use pocketmine\entity\InvalidSkinException;
use pocketmine\entity\Skin;
use pocketmine\inventory\SimpleInventory;
use pocketmine\network\mcpe\convert\LegacySkinAdapter;
use pocketmine\network\mcpe\convert\TypeConverter;
use pocketmine\network\mcpe\InventoryManager;
use pocketmine\network\mcpe\NetworkSession;
use pocketmine\network\mcpe\protocol\InventoryTransactionPacket;
use pocketmine\network\mcpe\protocol\PlayerAuthInputPacket;
use pocketmine\network\mcpe\protocol\PlayerSkinPacket;
use pocketmine\network\mcpe\protocol\ProtocolInfo;
use pocketmine\network\mcpe\protocol\types\inventory\ContainerIds;
use pocketmine\network\mcpe\protocol\types\inventory\ContainerUIIds;
use pocketmine\network\mcpe\protocol\types\inventory\InventoryTransactionChangedSlotsHack;
use pocketmine\network\mcpe\protocol\types\inventory\MismatchTransactionData;
use pocketmine\player\Player;
use pocketmine\Server;
use Ramsey\Uuid\Uuid;
use function array_fill;
use function json_encode;
use function str_repeat;
use const JSON_THROW_ON_ERROR;

final class InGamePacketHandlerLimitsTest extends TestCase{
	private int $tick = 1000;

	/**
	 * @phpstan-param list<string> $appliedSkins
	 */
	private function createHandler(InventoryManager $inventoryManager, array &$appliedSkins) : InGamePacketHandler{
		$server = $this->createMock(Server::class);
		$server->method("getTick")->willReturnCallback(fn() => $this->tick);
		$player = $this->createMock(Player::class);
		(new \ReflectionProperty(Entity::class, "closed"))->setValue($player, true);
		(new \ReflectionProperty(Player::class, "logger"))->setValue($player, $this->createMock(\Logger::class));
		$player->method("getServer")->willReturn($server);
		$player->method("changeSkin")->willReturnCallback(static function(Skin $skin) use (&$appliedSkins) : bool{
			$appliedSkins[] = $skin->getSkinId();
			return true;
		});
		$session = $this->createMock(NetworkSession::class);
		$session->method("getTypeConverter")->willReturn(TypeConverter::getInstance(ProtocolInfo::CURRENT_PROTOCOL));
		$session->method("getLogger")->willReturn($this->createMock(\Logger::class));
		return new InGamePacketHandler($player, $session, $inventoryManager);
	}

	private static function createSkin(string $id, string $geometry = "") : Skin{
		return new Skin($id, str_repeat("\x00", 64 * 64 * 4), "", "geometry.test", $geometry);
	}

	private static function skinPacket(string $id) : PlayerSkinPacket{
		return PlayerSkinPacket::create(Uuid::uuid4(), "", "", (new LegacySkinAdapter())->toSkinData(self::createSkin($id)));
	}

	public function testRepeatedChangedSlotIsSyncedOnce() : void{
		$inventory = new SimpleInventory(36);
		$manager = $this->createMock(InventoryManager::class);
		$manager->method("getCurrentWindowId")->willReturn(ContainerIds::INVENTORY);
		$manager->method("locateWindowAndSlot")->willReturnCallback(static fn(int $windowId, int $slot) => [$inventory, $slot]);
		$manager->expects(self::exactly(2))->method("onSlotChange");
		$skins = [];
		$changedSlots = [...array_fill(0, 9, new InventoryTransactionChangedSlotsHack(ContainerUIIds::HOTBAR, array_fill(0, 200, 3))), new InventoryTransactionChangedSlotsHack(ContainerUIIds::HOTBAR, [3, 4])];
		$this->createHandler($manager, $skins)->handleInventoryTransaction(InventoryTransactionPacket::create(0, $changedSlots, new MismatchTransactionData()));
	}

	public function testSkinChangesAreDelayed() : void{
		$skins = [];
		$handler = $this->createHandler($this->createMock(InventoryManager::class), $skins);
		$handler->handlePlayerSkin(self::skinPacket("a"));
		$handler->handlePlayerSkin(self::skinPacket("b"));
		$handler->handlePlayerSkin(self::skinPacket("c"));
		self::assertSame(["a"], $skins);

		$applyPending = function() use ($handler) : void{
			try{
				$handler->handlePlayerAuthInput((new \ReflectionClass(PlayerAuthInputPacket::class))->newInstanceWithoutConstructor());
			}catch(\Error){
			}
		};
		$this->tick += 99;
		$applyPending();
		self::assertSame(["a"], $skins);
		$this->tick += 1;
		$applyPending();
		self::assertSame(["a", "c"], $skins);
		$this->tick += 1000;
		$applyPending();
		self::assertSame(["a", "c"], $skins);
	}

	public function testOversizedGeometryIsRejected() : void{
		$adapter = new LegacySkinAdapter();
		$adapter->fromSkinData($adapter->toSkinData(self::createSkin("ok", json_encode(["a" => str_repeat("a", 200 * 1024)], JSON_THROW_ON_ERROR))));
		$this->expectException(InvalidSkinException::class);
		$adapter->fromSkinData($adapter->toSkinData(self::createSkin("big", json_encode(["a" => str_repeat("a", 300 * 1024)], JSON_THROW_ON_ERROR))));
	}
}
