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

namespace pocketmine\network\query;

use PHPUnit\Framework\TestCase;

final class DedicatedQueryNetworkInterfaceTest extends TestCase{

	public function testFailedReplyDoesNotThrow() : void{
		$logger = $this->createMock(\Logger::class);
		$logger->expects(self::once())->method("debug");
		$interface = new DedicatedQueryNetworkInterface("127.0.0.1", 0, false, $logger);
		$interface->start();
		try{
			$interface->sendRawPacket("255.255.255.255", 5, "x");
		}finally{
			$interface->shutdown();
		}
	}
}
