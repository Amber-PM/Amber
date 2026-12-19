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

namespace pocketmine\data\bedrock;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use pocketmine\data\bedrock\block\BlockStateData;
use pocketmine\nbt\tag\ByteTag;
use pocketmine\nbt\tag\IntTag;
use pocketmine\nbt\tag\ShortTag;
use pocketmine\nbt\tag\StringTag;
use pocketmine\nbt\tag\Tag;
use pocketmine\network\mcpe\convert\BlockStateDictionary;
use pocketmine\network\mcpe\convert\BlockTranslator;
use pocketmine\network\mcpe\convert\ItemTypeDictionaryFromDataHelper;
use pocketmine\network\mcpe\protocol\ProtocolInfo;
use pocketmine\utils\Filesystem;
use function array_map;
use function array_unique;
use function count;
use function get_debug_type;
use function hash;
use function hexdec;
use function is_array;
use function is_file;
use function is_int;
use function json_decode;
use function ksort;
use function pack;
use function preg_replace;
use function serialize;
use function str_replace;
use function strcmp;
use function strlen;
use function strtoupper;
use const JSON_THROW_ON_ERROR;
use const SORT_STRING;

// checks BedrockData against rules the client applies, not against what Amber happens to load
final class BedrockDataIntegrityTest extends TestCase{

	/** @return array<string, string> */
	private static function paletteSuffixes() : array{
		$paths = (new \ReflectionClassConstant(BlockTranslator::class, 'PATHS'))->getValue();
		$suffixes = [];
		foreach(ProtocolInfo::ACCEPTED_PROTOCOL as $protocolId){
			self::assertIsArray($paths[$protocolId] ?? null, "BlockTranslator has no palette for protocol $protocolId");
			[$states, $meta] = [$paths[$protocolId][BlockTranslator::CANONICAL_BLOCK_STATES_PATH], $paths[$protocolId][BlockTranslator::BLOCK_STATE_META_MAP_PATH]];
			self::assertSame($states, $meta, "protocol $protocolId mixes palette and meta map versions");
			$suffixes[$states === '' ? 'default' : $states] = $states;
		}
		return $suffixes;
	}

	/** @return \Generator<string, array{string}> */
	public static function palettes() : \Generator{
		foreach(self::paletteSuffixes() as $label => $suffix){
			yield $label => [$suffix];
		}
	}

	/**
	 * @return string[]
	 * @phpstan-return array<string, string>
	 */
	private static function tables() : array{
		return [
			'canonical_block_states' => BedrockDataFiles::CANONICAL_BLOCK_STATES_NBT,
			'required_item_list' => BedrockDataFiles::REQUIRED_ITEM_LIST_JSON,
			'item_tags' => BedrockDataFiles::ITEM_TAGS_JSON,
		];
	}

	public function testEveryAcceptedProtocolHasExistingData() : void{
		$sources = [
			'canonical_block_states' => fn(int $p) : string => (new \ReflectionClassConstant(BlockTranslator::class, 'PATHS'))->getValue()[$p][BlockTranslator::CANONICAL_BLOCK_STATES_PATH],
			'required_item_list' => fn(int $p) : string => (new \ReflectionClassConstant(ItemTypeDictionaryFromDataHelper::class, 'PATHS'))->getValue()[$p],
			'item_tags' => fn(int $p) : string => (new \ReflectionClassConstant(ItemTagToIdMap::class, 'PATHS'))->getValue()[$p],
		];
		foreach(self::tables() as $name => $base){
			foreach(ProtocolInfo::ACCEPTED_PROTOCOL as $protocolId){
				$file = self::versioned($base, $sources[$name]($protocolId));
				self::assertFileExists($file, "$name for protocol $protocolId");
			}
		}
	}

	private static function versioned(string $base, string $suffix) : string{
		return str_replace(['.nbt', '.json'], [$suffix . '.nbt', $suffix . '.json'], $base);
	}

	/** @return list<BlockStateData> */
	private static function palette(string $suffix) : array{
		return BlockStateDictionary::loadPaletteFromString(Filesystem::fileGetContents(self::versioned(BedrockDataFiles::CANONICAL_BLOCK_STATES_NBT, $suffix)));
	}

	#[DataProvider('palettes')]
	public function testPaletteIsWellFormed(string $suffix) : void{
		$palette = self::palette($suffix);
		$meta = json_decode(Filesystem::fileGetContents(self::versioned(BedrockDataFiles::BLOCK_STATE_META_MAP_JSON, $suffix)), true, flags: JSON_THROW_ON_ERROR);
		self::assertIsArray($meta);
		self::assertCount(count($palette), $meta, "meta map length");

		$seen = [];
		$duplicates = [];
		$unordered = [];
		$previous = null;
		foreach($palette as $i => $state){
			$key = $state->getName() . serialize(array_map(fn(Tag $t) => $t->getValue(), $state->getStates()));
			if(isset($seen[$key])){
				$duplicates[] = "$i={$seen[$key]}";
			}
			$seen[$key] = $i;

			// indexed runtime ids only line up with the client if the palette is stably sorted by fnv1-64 of the name
			$hash = hash('fnv164', $state->getName());
			if($previous !== null && strcmp($previous, $hash) > 0){
				$unordered[] = "$i:{$state->getName()}";
			}
			$previous = $hash;
		}
		self::assertSame([], $duplicates, "duplicate states");
		self::assertSame([], $unordered, "states breaking fnv1-64 name order");
	}

	private static function networkIdsFile(string $suffix) : string{
		return self::versioned(str_replace('block_state_meta_map', 'block_network_ids', BedrockDataFiles::BLOCK_STATE_META_MAP_JSON), $suffix);
	}

	/** @return \Generator<string, array{string}> */
	public static function hashedPalettes() : \Generator{
		foreach(self::paletteSuffixes() as $label => $suffix){
			if(is_file(self::networkIdsFile($suffix))){
				yield $label => [$suffix];
			}
		}
	}

	#[DataProvider('hashedPalettes')]
	public function testHashedNetworkIdsMatchStateHashes(string $suffix) : void{
		$file = self::networkIdsFile($suffix);
		$ids = json_decode(Filesystem::fileGetContents($file), true, flags: JSON_THROW_ON_ERROR);
		self::assertIsArray($ids);
		$palette = self::palette($suffix);
		self::assertCount(count($palette), $ids);
		self::assertCount(count($ids), array_unique($ids), "network ids are not unique");
		$mismatches = [];
		foreach($palette as $i => $state){
			if(self::networkHash($state) !== $ids[$i]){
				$mismatches[] = "$i:{$state->getName()}";
			}
		}
		self::assertSame([], $mismatches, "network ids differing from the state hash");
	}

	// fnv1a-32 of the little endian nbt {name, states} with sorted state keys, unknown is fixed to -2
	private static function networkHash(BlockStateData $state) : int{
		if($state->getName() === 'minecraft:unknown'){
			return -2;
		}
		$str = static fn(string $s) : string => pack('v', strlen($s)) . $s;
		$states = $state->getStates();
		ksort($states, SORT_STRING);
		$bytes = "\x0a\x00\x00\x08" . $str('name') . $str($state->getName()) . "\x0a" . $str('states');
		foreach($states as $name => $tag){
			$bytes .= match(true){
				$tag instanceof StringTag => "\x08" . $str($name) . $str($tag->getValue()),
				$tag instanceof ByteTag => "\x01" . $str($name) . pack('C', $tag->getValue() & 0xff),
				$tag instanceof ShortTag => "\x02" . $str($name) . pack('v', $tag->getValue() & 0xffff),
				$tag instanceof IntTag => "\x03" . $str($name) . pack('V', $tag->getValue() & 0xffffffff),
				default => throw new \UnexpectedValueException("unexpected state tag " . get_debug_type($tag)),
			};
		}
		$hash = (int) hexdec(hash('fnv1a32', $bytes . "\x00\x00"));
		return $hash >= 0x80000000 ? $hash - 0x100000000 : $hash;
	}

	/** @return \Generator<string, array{int}> */
	public static function protocols() : \Generator{
		foreach(ProtocolInfo::ACCEPTED_PROTOCOL as $protocolId){
			yield "protocol $protocolId" => [$protocolId];
		}
	}

	#[DataProvider('protocols')]
	public function testItemListAndTagsAreConsistent(int $protocolId) : void{
		$dictionary = ItemTypeDictionaryFromDataHelper::loadFromProtocolId($protocolId);
		$runtimeIds = [];
		$shared = [];
		foreach($dictionary->getEntries() as $entry){
			if(isset($runtimeIds[$entry->getNumericId()])){
				$shared[] = "{$entry->getNumericId()}:{$entry->getStringId()}";
			}
			$runtimeIds[$entry->getNumericId()] = $entry->getStringId();
		}
		self::assertSame([], $shared, "item runtime ids used twice");

		$tagSuffix = (new \ReflectionClassConstant(ItemTagToIdMap::class, 'PATHS'))->getValue()[$protocolId];
		$tags = json_decode(Filesystem::fileGetContents(self::versioned(BedrockDataFiles::ITEM_TAGS_JSON, $tagSuffix)), true, flags: JSON_THROW_ON_ERROR);
		self::assertIsArray($tags);
		$missing = [];
		foreach($tags as $tag => $members){
			self::assertIsArray($members);
			foreach($members as $id){
				try{
					$dictionary->fromStringId($id);
				}catch(\InvalidArgumentException){
					$missing[] = "$tag:$id";
				}
			}
		}
		self::assertSame([], $missing, "tag members unknown to the item list of protocol $protocolId");
	}

	public function testPacketIdsMatchBedrockData() : void{
		$info = json_decode(Filesystem::fileGetContents(BedrockDataFiles::PROTOCOL_INFO_JSON), true, flags: JSON_THROW_ON_ERROR);
		self::assertIsArray($info);
		self::assertSame(ProtocolInfo::CURRENT_PROTOCOL, $info['version']['protocol_version']);
		$constants = (new \ReflectionClass(ProtocolInfo::class))->getConstants();
		self::assertIsArray($info['packets']);
		foreach($info['packets'] as $name => $id){
			$constant = strtoupper((string) preg_replace('/(?<=[a-z0-9])(?=[A-Z])|(?<=[A-Z])(?=[A-Z][a-z])/', '_', $name));
			self::assertArrayHasKey($constant, $constants, "no ProtocolInfo constant for $name");
			self::assertTrue(is_int($id) && $constants[$constant] === $id, "$name id $id differs from ProtocolInfo::$constant");
		}
	}
}
