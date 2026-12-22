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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use pocketmine\network\mcpe\JwtUtils;
use pocketmine\network\mcpe\protocol\LoginPacket;
use pocketmine\network\PacketHandlingException;
use function array_fill;
use function json_encode;
use function str_repeat;
use const JSON_THROW_ON_ERROR;

final class LoginPacketHandlerTest extends TestCase{

	private static function createHandler() : LoginPacketHandler{
		return (new \ReflectionClass(LoginPacketHandler::class))->newInstanceWithoutConstructor();
	}

	public function testOversizedAuthInfoIsRejected() : void{
		$packet = LoginPacket::create(0, str_repeat("a", 256 * 1024 + 1), "");
		$this->expectException(PacketHandlingException::class);
		$this->expectExceptionMessage("Auth info must be at most");
		self::createHandler()->handleLogin($packet);
	}

	/**
	 * @return \Generator<string, array{array<string, mixed>, string}>
	 */
	public static function clientDataProvider() : \Generator{
		foreach(["AnimatedImageData", "PersonaPieces", "PieceTintColors"] as $name){
			yield $name => [[$name => array_fill(0, 257, [])], "Too many elements in $name"];
		}
		yield "tint colors" => [["PieceTintColors" => [["Colors" => array_fill(0, 17, "#0")]]], "Too many elements in PieceTintColors.Colors"];
		yield "within limits" => [["PieceTintColors" => [["PieceType" => "persona_eyes", "Colors" => array_fill(0, 4, "#0")]]], "Required property"];
		yield "malformed tint" => [["PieceTintColors" => ["text", 1]], "JSON"];
	}

	/**
	 * @param array<string, mixed> $claims
	 */
	#[DataProvider("clientDataProvider")]
	public function testClientDataLists(array $claims, string $message) : void{
		$jwt = JwtUtils::b64UrlEncode("{}") . "." . JwtUtils::b64UrlEncode(json_encode($claims, JSON_THROW_ON_ERROR)) . "." . JwtUtils::b64UrlEncode("x");
		$this->expectException(PacketHandlingException::class);
		$this->expectExceptionMessage($message);
		(new \ReflectionMethod(LoginPacketHandler::class, "parseClientData"))->invoke(self::createHandler(), $jwt);
	}
}