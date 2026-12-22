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

use PHPUnit\Framework\TestCase;
use pmmp\encoding\ByteBufferWriter;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\network\mcpe\handler\PacketHandler;
use pocketmine\network\mcpe\handler\PacketHandlerAction;
use pocketmine\network\mcpe\protocol\BlockActorDataPacket;
use pocketmine\network\mcpe\protocol\ProtocolInfo;
use pocketmine\network\mcpe\protocol\types\BlockPosition;
use pocketmine\network\mcpe\protocol\types\CacheableNbt;
use pocketmine\network\PacketHandlingException;
use function str_repeat;

final class BlockActorDataLimitTest extends TestCase{

	private function receive(string $text) : int{
		$session = (new \ReflectionClass(NetworkSession::class))->newInstanceWithoutConstructor();
		$handler = new class extends PacketHandler{
			public int $handled = 0;

			public function handleBlockActorData(BlockActorDataPacket $packet) : bool{
				++$this->handled;
				return true;
			}
		};
		$set = static fn(string $name, mixed $value) => (new \ReflectionProperty(NetworkSession::class, $name))->setValue($session, $value);
		$set("handler", $handler);
		$set("handlerActions", [BlockActorDataPacket::class => PacketHandlerAction::HANDLED]);
		$set("protocolId", ProtocolInfo::CURRENT_PROTOCOL);

		$nbt = CompoundTag::create()
			->setTag("FrontText", CompoundTag::create()->setString("Text", $text))
			->setTag("BackText", CompoundTag::create()->setString("Text", $text));
		$out = new ByteBufferWriter();
		BlockActorDataPacket::create(new BlockPosition(0, 0, 0), new CacheableNbt($nbt))->encode($out, ProtocolInfo::CURRENT_PROTOCOL);
		$session->handleDataPacket(new BlockActorDataPacket(), $out->getData());
		return $handler->handled;
	}

	public function testFullSignIsAccepted() : void{
		self::assertSame(1, $this->receive(str_repeat("a", 1000)));
	}

	public function testOversizedDataIsRejectedBeforeDecoding() : void{
		$this->expectException(PacketHandlingException::class);
		$this->expectExceptionMessage("BlockActorDataPacket must be at most");
		$this->receive(str_repeat("a", 10_000));
	}
}