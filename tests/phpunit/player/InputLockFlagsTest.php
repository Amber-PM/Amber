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

use PHPUnit\Framework\TestCase;
use pocketmine\network\mcpe\protocol\ProtocolInfo;

final class InputLockFlagsTest extends TestCase{

	public function testValuesMatchTheClientBits() : void{
		$values = [];
		foreach(InputLockFlags::cases() as $flag){
			$values[$flag->name] = $flag->value;
		}

		self::assertSame([
			"ROTATION" => 2,
			"MOVEMENT" => 4,
			"LATERAL_MOVEMENT" => 16,
			"SNEAK" => 32,
			"JUMP" => 64,
			"MOUNT" => 128,
			"DISMOUNT" => 256,
			"MOVE_FORWARD" => 512,
			"MOVE_BACKWARD" => 1024,
			"MOVE_LEFT" => 2048,
			"MOVE_RIGHT" => 4096
		], $values);
		self::assertSame(8182, InputLockFlags::all());
	}

	public function testOlderClientsOnlyGetCameraAndMovement() : void{
		foreach(ProtocolInfo::ACCEPTED_PROTOCOL as $protocol){
			self::assertSame($protocol >= ProtocolInfo::PROTOCOL_1_21_50 ? InputLockFlags::all() : 6, InputLockFlags::supportedBy($protocol));
		}
	}
}
