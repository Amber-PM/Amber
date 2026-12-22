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
use pocketmine\utils\Utils;
use function openssl_pkey_new;
use function str_repeat;
use const OPENSSL_KEYTYPE_EC;

final class JwtUtilsTest extends TestCase{

	private static function createKey() : \OpenSSLAsymmetricKey{
		return Utils::assumeNotFalse(openssl_pkey_new([
			"private_key_type" => OPENSSL_KEYTYPE_EC,
			"curve_name" => JwtUtils::BEDROCK_SIGNING_KEY_CURVE_NAME,
			"config" => __DIR__ . "/nethernet/openssl.cnf"
		]));
	}

	public function testValidSignature() : void{
		$key = self::createKey();
		$jwt = JwtUtils::create(["alg" => "ES384"], [], $key);
		self::assertTrue(JwtUtils::verify($jwt, JwtUtils::emitDerPublicKey($key), ec: true));
	}

	/**
	 * @return \Generator<string, array{string}>
	 */
	public static function zeroSignatureProvider() : \Generator{
		$zero = str_repeat("\x00", 48);
		$nonZero = str_repeat("\x01", 48);
		yield "both" => [$zero . $zero];
		yield "R" => [$zero . $nonZero];
		yield "S" => [$nonZero . $zero];
	}

	#[DataProvider("zeroSignatureProvider")]
	public function testZeroSignatureIsRejected(string $signature) : void{
		$jwt = JwtUtils::b64UrlEncode('{"alg":"ES384"}') . "." . JwtUtils::b64UrlEncode("{}") . "." . JwtUtils::b64UrlEncode($signature);
		$this->expectException(JwtException::class);
		JwtUtils::verify($jwt, JwtUtils::emitDerPublicKey(self::createKey()), ec: true);
	}

	public function testParseHeaderIgnoresBody() : void{
		self::assertSame(["alg" => "ES384"], JwtUtils::parseHeader(JwtUtils::b64UrlEncode('{"alg":"ES384"}') . ".invalid.x"));
	}

	public function testOversizedHeaderIsRejected() : void{
		$this->expectException(JwtException::class);
		JwtUtils::parse(JwtUtils::b64UrlEncode('{"a":"' . str_repeat("a", 4096) . '"}') . "." . JwtUtils::b64UrlEncode("{}") . ".x");
	}
}
