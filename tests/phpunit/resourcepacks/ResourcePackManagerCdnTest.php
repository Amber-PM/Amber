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

namespace pocketmine\resourcepacks;

use PHPUnit\Framework\TestCase;
use pocketmine\utils\Filesystem;
use Symfony\Component\Filesystem\Path;
use function file_put_contents;
use function json_encode;
use function mkdir;
use function sys_get_temp_dir;
use function uniqid;
use const JSON_THROW_ON_ERROR;

final class ResourcePackManagerCdnTest extends TestCase{
	private const PACK_ID = "0fba4063-dba1-4281-9b89-ff9390653531";

	private string $path;

	protected function setUp() : void{
		$this->path = Path::join(sys_get_temp_dir(), uniqid("packs-", true));
		mkdir($this->path);
		$zip = new \ZipArchive();
		$zip->open(Path::join($this->path, "test.zip"), \ZipArchive::CREATE);
		$zip->addFromString("manifest.json", json_encode([
			"format_version" => 2,
			"header" => ["description" => "", "name" => "test", "uuid" => self::PACK_ID, "version" => [1, 0, 0], "min_engine_version" => [1, 20, 0]],
			"modules" => [["description" => "", "type" => "resources", "uuid" => "0fba4063-dba1-4281-9b89-ff9390653532", "version" => [1, 0, 0]]]
		], JSON_THROW_ON_ERROR));
		$zip->close();
	}

	protected function tearDown() : void{
		Filesystem::recursiveUnlink($this->path);
	}

	private function load(string $cdnUrls) : ResourcePackManager{
		file_put_contents(Path::join($this->path, "resource_packs.yml"), "resource_stack:\n  - test.zip\n$cdnUrls");
		$manager = new ResourcePackManager($this->path, $this->createMock(\Logger::class));
		self::assertCount(1, $manager->getResourceStack());
		return $manager;
	}

	public function testUrlFromConfig() : void{
		$manager = $this->load("cdn_urls:\n  test.zip: https://cdn.example.com/test.zip?v=1\n");
		self::assertSame("https://cdn.example.com/test.zip?v=1", $manager->getPackCdnUrl(self::PACK_ID));
		$manager->setPackCdnUrl(self::PACK_ID, null);
		self::assertNull($manager->getPackCdnUrl(self::PACK_ID));
	}

	public function testMissingAndInvalidUrls() : void{
		foreach(["", "cdn_urls: {}\n", "cdn_urls: []\n", "cdn_urls:\n", "cdn_urls:\n  test.zip: file:///etc/passwd\n", "cdn_urls:\n  test.zip: 5\n", "cdn_urls:\n  test.zip: cdn.example.com/a.zip\n"] as $config){
			self::assertNull($this->load($config)->getPackCdnUrl(self::PACK_ID));
		}
	}

	public function testSetInvalidUrl() : void{
		$manager = $this->load("");
		$this->expectException(\InvalidArgumentException::class);
		$manager->setPackCdnUrl(self::PACK_ID, "ftp://example.com/a.zip");
	}
}
