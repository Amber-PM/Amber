<?php

declare(strict_types=1);

namespace pocketmine\player;

use pocketmine\network\mcpe\protocol\ProtocolInfo;

enum InputLockFlags : int {

	case ROTATION         = 1 << 1;
	case MOVEMENT         = 1 << 2;
	case LATERAL_MOVEMENT = 1 << 4;
	case SNEAK            = 1 << 5;
	case JUMP             = 1 << 6;
	case MOUNT            = 1 << 7;
	case DISMOUNT         = 1 << 8;
	case MOVE_FORWARD     = 1 << 9;
	case MOVE_BACKWARD    = 1 << 10;
	case MOVE_LEFT        = 1 << 11;
	case MOVE_RIGHT       = 1 << 12;

	public static function all() : int{
		$mask = 0;
		foreach(self::cases() as $case){
			$mask |= $case->value;
		}
		return $mask;
	}

	public static function supportedBy(int $protocolId) : int{
		return $protocolId >= ProtocolInfo::PROTOCOL_1_21_50 ? self::all() : self::ROTATION->value | self::MOVEMENT->value;
	}
}
