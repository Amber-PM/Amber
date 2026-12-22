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

namespace pocketmine\network\mcpe;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use pocketmine\entity\Entity;
use pocketmine\inventory\SimpleInventory;
use pocketmine\item\VanillaItems;
use pocketmine\network\mcpe\convert\TypeConverter;
use pocketmine\network\mcpe\handler\InGamePacketHandler;
use pocketmine\network\mcpe\handler\PacketHandlerAction;
use pocketmine\network\mcpe\protocol\BlockActorDataPacket;
use pocketmine\network\mcpe\protocol\CommandRequestPacket;
use pocketmine\network\mcpe\protocol\EmotePacket;
use pocketmine\network\mcpe\protocol\Packet;
use pocketmine\network\mcpe\protocol\ProtocolInfo;
use pocketmine\network\mcpe\protocol\ServerboundPacket;
use pocketmine\network\mcpe\protocol\types\inventory\ContainerIds;
use pocketmine\network\mcpe\protocol\types\inventory\ItemStack;
use pocketmine\network\mcpe\protocol\types\inventory\ItemStackWrapper;
use pocketmine\network\mcpe\protocol\types\inventory\NetworkInventoryAction;
use pocketmine\network\PacketHandlingException;
use pocketmine\player\Player;
use function hex2bin;
use function str_repeat;

final class InvalidPacketDataTest extends TestCase{

	/**
	 * @return \Generator<string, array{Packet&ServerboundPacket, string, int}>
	 */
	public static function invalidPackets() : \Generator{
		yield "NBT" => [new BlockActorDataPacket(), "380000000a00030161ffffffff7f00", ProtocolInfo::CURRENT_PROTOCOL];
		yield "command origin" => [new CommandRequestPacket(), "4d003215", ProtocolInfo::ACCEPTED_PROTOCOL[0]];
	}

	#[DataProvider("invalidPackets")]
	public function testInvalidPacketIsRejected(Packet&ServerboundPacket $packet, string $data, int $protocolId) : void{
		$session = (new \ReflectionClass(NetworkSession::class))->newInstanceWithoutConstructor();
		(new \ReflectionProperty(NetworkSession::class, "handlerActions"))->setValue($session, [$packet::class => PacketHandlerAction::HANDLED]);
		(new \ReflectionProperty(NetworkSession::class, "protocolId"))->setValue($session, $protocolId);
		$this->expectException(PacketHandlingException::class);
		$session->handleDataPacket($packet, (string) hex2bin($data));
	}

	public function testInvalidPredictedItemIsAMismatch() : void{
		$session = $this->createMock(NetworkSession::class);
		$typeConverter = TypeConverter::getInstance(ProtocolInfo::CURRENT_PROTOCOL);
		$session->method("getTypeConverter")->willReturn($typeConverter);
		$session->method("getLogger")->willReturn($this->createMock(\Logger::class));
		$inventory = new SimpleInventory(9);
		$manager = (new \ReflectionClass(InventoryManager::class))->newInstanceWithoutConstructor();
		(new \ReflectionProperty(InventoryManager::class, "session"))->setValue($manager, $session);
		(new \ReflectionMethod(InventoryManager::class, "add"))->invoke($manager, ContainerIds::INVENTORY, $inventory);

		$item = $typeConverter->coreItemStackToNet(VanillaItems::DIAMOND());
		$action = new NetworkInventoryAction();
		$action->sourceType = NetworkInventoryAction::SOURCE_CONTAINER;
		$action->windowId = ContainerIds::INVENTORY;
		$action->inventorySlot = 0;
		$action->oldItem = ItemStackWrapper::legacy(ItemStack::null());
		foreach(["", "\xff", "\xff\xff\x01\x0a\x00\x00\x0c\x01\x00a\x00"] as $extraData){
			$action->newItem = ItemStackWrapper::legacy(new ItemStack($item->getId(), $item->getMeta(), $item->getCount(), $item->getBlockRuntimeId(), $extraData));
			$manager->addRawPredictedSlotChanges([$action]);
			$inventory->clear(0);
			$inventory->setItem(0, VanillaItems::DIAMOND());
			$manager->onSlotChange($inventory, 0);
		}
		$entries = (new \ReflectionProperty(InventoryManager::class, "inventories"))->getValue($manager);
		foreach($entries as $entry){
			self::assertArrayHasKey(0, $entry->pendingSyncs);
			self::assertSame([], $entry->predictions);
		}
	}

	public function testEmoteIdLength() : void{
		$player = $this->createMock(Player::class);
		(new \ReflectionProperty(Entity::class, "closed"))->setValue($player, true);
		(new \ReflectionProperty(Player::class, "logger"))->setValue($player, $this->createMock(\Logger::class));
		$id = "4c8ae710-df2e-47cd-814d-cc7bf21a3d67";
		$player->expects(self::once())->method("emote")->with($id);
		$handler = new InGamePacketHandler($player, $this->createMock(NetworkSession::class), $this->createMock(InventoryManager::class));
		$packet = (new \ReflectionClass(EmotePacket::class))->newInstanceWithoutConstructor();
		(new \ReflectionProperty(EmotePacket::class, "emoteId"))->setValue($packet, $id);
		self::assertTrue($handler->handleEmote($packet));
		(new \ReflectionProperty(EmotePacket::class, "emoteId"))->setValue($packet, str_repeat("a", 1000));
		$this->expectException(PacketHandlingException::class);
		$handler->handleEmote($packet);
	}
}
