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

namespace pocketmine\network\mcpe\cache;

use pmmp\encoding\ByteBufferWriter;
use pocketmine\network\mcpe\NetworkSession;
use pocketmine\network\mcpe\protocol\ClientboundPacket;

/**
 * @internal
 */
final class EncodedPacketCache{
	/** @phpstan-var \WeakMap<ClientboundPacket, array<int, string>>|null */
	private static ?\WeakMap $buffers = null;

	private function __construct(){}

	// the weak key drops stale bytes when the packet cache is rebuilt
	// callers must never mutate a packet after its first encode
	public static function encode(ByteBufferWriter $writer, int $protocolId, ClientboundPacket $packet) : string{
		$buffers = self::$buffers ??= new \WeakMap();
		$byProtocol = $buffers[$packet] ?? [];
		if(!isset($byProtocol[$protocolId])){
			$writer->clear();
			$byProtocol[$protocolId] = NetworkSession::encodePacketTimed($writer, $protocolId, $packet);
			$buffers[$packet] = $byProtocol;
		}
		return $byProtocol[$protocolId];
	}
}
