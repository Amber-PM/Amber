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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use function hrtime;
use function str_repeat;

final class SkinTest extends TestCase{

	private static function createSkin(string $geometryData) : Skin{
		return new Skin("test", str_repeat("\x00", 64 * 64 * 4), "", "geometry.test", $geometryData);
	}

	/**
	 * @return \Generator<string, array{string, string}>
	 */
	public static function validGeometryProvider() : \Generator{
		yield "pretty printed" => ["{\n\t\"a\": [1, 2.5]\n}", '{"a":[1,2.5]}'];
		yield "comments" => ["{ // line\n \"a\": /* block ** */ 1 }", '{"a":1}'];
		yield "trailing commas" => ['{"a":[1,2, ],}', '{"a":[1,2]}'];
		yield "comment after trailing comma" => ["{\"a\":[1, /* x */ ], // y\n}", '{"a":[1]}'];
		yield "comment syntax in string" => ['{"a":"/* x */ ,] , }",}', '{"a":"\/* x *\/ ,] , }"}'];
		yield "escaped quotes in string" => ['{"a":"\\"// x","b":"\\\\",}', '{"a":"\\"\/\/ x","b":"\\\\"}'];
	}

	#[DataProvider("validGeometryProvider")]
	public function testValidGeometry(string $input, string $expected) : void{
		self::assertSame($expected, self::createSkin($input)->getGeometryData());
	}

	/**
	 * @return \Generator<string, array{string}>
	 */
	public static function invalidGeometryProvider() : \Generator{
		yield "syntax error" => ["{bad"];
		yield "infinite number" => ['{"a":1e999}'];
		yield "infinite number with comment" => ['{"a":1e999} // x'];
		yield "unterminated string" => ['{"a":"b'];
	}

	#[DataProvider("invalidGeometryProvider")]
	public function testInvalidGeometry(string $input) : void{
		$this->expectException(InvalidSkinException::class);
		self::createSkin($input);
	}

	/**
	 * @return \Generator<string, array{string}>
	 */
	public static function slowGeometryProvider() : \Generator{
		yield "trailing commas" => ['[' . str_repeat("[1,],", 400_000) . ']'];
		yield "line comments" => ['[' . str_repeat("1,//\n", 400_000) . ']'];
		yield "unterminated block comments" => ['[' . str_repeat("/*", 1_000_000)];
		yield "unterminated string" => ['["' . str_repeat('\\"', 1_000_000)];
		yield "commas and spaces" => ['[' . str_repeat(", ", 1_000_000)];
	}

	#[DataProvider("slowGeometryProvider")]
	public function testLargeGeometryIsProcessedInLinearTime(string $input) : void{
		$start = hrtime(true);
		try{
			self::createSkin($input);
		}catch(InvalidSkinException){
		}
		self::assertLessThan(3_000_000_000, hrtime(true) - $start);
	}
}