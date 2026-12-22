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

namespace pocketmine\world\light;

use pocketmine\block\RuntimeBlockStateRegistry;
use pocketmine\utils\Binary;
use pocketmine\utils\BinaryDataException;
use pocketmine\utils\BinaryStream;
use pocketmine\utils\Filesystem;
use pocketmine\world\format\Chunk;
use pocketmine\world\format\LightArray;
use function array_values;
use function chr;
use function count;
use function hash_final;
use function hash_init;
use function hash_update;
use function is_dir;
use function pack;
use function str_starts_with;
use function strlen;
use function substr;
use function unpack;
use const LEVELDB_ZLIB_RAW_COMPRESSION;

/**
 * Keeps the light of unloaded chunks on disk, so that it doesn't have to be computed again every time a chunk is loaded.
 *
 * Entries are removed when their chunk is loaded and written back when it is unloaded. If the server dies in between,
 * the light is simply computed again. It's always safe to delete the whole cache.
 *
 * Based on the light cache of Altay (https://github.com/AltayOfficial/Altay).
 *
 * @internal
 */
final class LightArrayCache{
	public const DIRECTORY = "light_cache";

	private const ENTRY_VERSION = 1;
	private const FINGERPRINT_SIZE = 16;
	private const HEADER_SIZE = 1 + self::FINGERPRINT_SIZE;

	/** Used in place of a light level when the light is not the same in the whole subchunk */
	private const FULL_ARRAY = 16;
	private const ARRAY_SIZE = 2048;
	private const HEIGHT_MAP_BYTES = Chunk::EDGE_LENGTH * Chunk::EDGE_LENGTH * 2;

	private const WRITE_BUFFER_SIZE = 4 * 1024 * 1024;
	private const BLOCK_CACHE_SIZE = 1024 * 1024;

	private \LevelDB $db;

	/**
	 * @throws \LevelDBException
	 */
	private function __construct(string $path){
		$this->db = new \LevelDB($path, [
			"compression" => LEVELDB_ZLIB_RAW_COMPRESSION,
			"block_size" => 16 * 1024,
			"write_buffer_size" => self::WRITE_BUFFER_SIZE,
			"block_cache_size" => self::BLOCK_CACHE_SIZE
		]);
	}

	/**
	 * Returns null if the cache can't be used. A damaged cache is replaced by an empty one.
	 */
	public static function open(string $path, \Logger $logger) : ?self{
		try{
			return new self($path);
		}catch(\LevelDBException $e){
			if(str_starts_with($e->getMessage(), "IO error: lock ")){
				$logger->error("Light cache is in use by another process, light will be computed on every chunk load: " . $e->getMessage());
				return null;
			}
			$logger->warning("Light cache could not be opened and will be rebuilt: " . $e->getMessage());
		}
		try{
			if(is_dir($path)){
				Filesystem::recursiveUnlink($path);
			}
			return new self($path);
		}catch(\LevelDBException | \RuntimeException | \ErrorException $e){
			$logger->error("Light cache is unavailable, light will be computed on every chunk load: " . $e->getMessage());
			return null;
		}
	}

	/**
	 * Moves the stored light onto the chunk, if it was computed for the same terrain.
	 *
	 * @return bool|null null if there was no light stored, false if it didn't belong to this terrain
	 */
	public function restore(int $chunkX, int $chunkZ, Chunk $chunk) : ?bool{
		$key = self::key($chunkX, $chunkZ);
		try{
			$data = $this->db->get($key);
			if($data === false){
				return null;
			}
			$this->db->delete($key);
		}catch(\LevelDBException){
			return null;
		}
		return strlen($data) >= self::HEADER_SIZE + self::HEIGHT_MAP_BYTES &&
			$data[0] === chr(self::ENTRY_VERSION) &&
			substr($data, 1, self::FINGERPRINT_SIZE) === self::fingerprint($chunk) &&
			self::apply($data, $chunk);
	}

	private static function apply(string $data, Chunk $chunk) : bool{
		$stream = new BinaryStream($data, self::HEADER_SIZE);
		try{
			/** @phpstan-var non-empty-array<int, int> $heightMap */
			$heightMap = unpack("s*", $stream->get(self::HEIGHT_MAP_BYTES));
			$blockLight = self::readArrays($stream);
			$skyLight = self::readArrays($stream);
		}catch(BinaryDataException){
			return false;
		}
		foreach($chunk->getSubChunks() as $y => $_){
			if(!isset($blockLight[$y], $skyLight[$y])){
				return false;
			}
		}
		foreach($chunk->getSubChunks() as $y => $subChunk){
			$subChunk->setBlockLightArray($blockLight[$y]);
			$subChunk->setBlockSkyLightArray($skyLight[$y]);
		}
		$chunk->setHeightMapArray(array_values($heightMap));
		$chunk->setLightPopulated(true);
		return true;
	}

	/**
	 * The light of the chunk must be complete.
	 */
	public function store(int $chunkX, int $chunkZ, Chunk $chunk) : void{
		$blockLight = [];
		$skyLight = [];
		foreach($chunk->getSubChunks() as $y => $subChunk){
			$blockLight[$y] = $subChunk->getBlockLightArray();
			$skyLight[$y] = $subChunk->getBlockSkyLightArray();
		}
		try{
			$this->db->put(
				self::key($chunkX, $chunkZ),
				chr(self::ENTRY_VERSION) . self::fingerprint($chunk) .
				pack("s*", ...$chunk->getHeightMapArray()) .
				self::writeArrays($blockLight) .
				self::writeArrays($skyLight)
			);
		}catch(\LevelDBException){
			$this->drop($chunkX, $chunkZ);
		}
	}

	public function drop(int $chunkX, int $chunkZ) : void{
		try{
			$this->db->delete(self::key($chunkX, $chunkZ));
		}catch(\LevelDBException){
		}
	}

	public function close() : void{
		unset($this->db);
	}

	/**
	 * @return LightArray[]
	 * @phpstan-return array<int, LightArray>
	 * @throws BinaryDataException
	 */
	private static function readArrays(BinaryStream $stream) : array{
		$result = [];
		for($i = 0, $count = $stream->getByte(); $i < $count; ++$i){
			$y = Binary::signByte($stream->getByte());
			$level = $stream->getByte();
			if($level > self::FULL_ARRAY){
				throw new BinaryDataException("Invalid light level $level");
			}
			$result[$y] = $level === self::FULL_ARRAY ? new LightArray($stream->get(self::ARRAY_SIZE)) : LightArray::fill($level);
		}
		return $result;
	}

	/**
	 * @param LightArray[] $arrays
	 * @phpstan-param array<int, LightArray> $arrays
	 */
	private static function writeArrays(array $arrays) : string{
		$result = chr(count($arrays));
		foreach($arrays as $y => $light){
			$level = $light->get(0, 0, 0);
			$result .= chr($y & 0xff) . ($light->isUniform($level) ? chr($level) : chr(self::FULL_ARRAY) . $light->getData());
		}
		return $result;
	}

	/**
	 * Identifies everything about the terrain which its light depends on. State IDs are not included because they aren't
	 * the same on every run, and a block may give a different light after an update.
	 */
	private static function fingerprint(Chunk $chunk) : string{
		$registry = RuntimeBlockStateRegistry::getInstance();
		$context = hash_init("xxh128");
		foreach($chunk->getSubChunks() as $y => $subChunk){
			$layer = $subChunk->getBlockLayers()[0] ?? null;
			$light = "";
			foreach($layer?->getPalette() ?? [$subChunk->getEmptyBlockId()] as $stateId){
				$light .= chr($registry->light[$stateId] ?? 0) . chr($registry->lightFilter[$stateId] ?? LightUpdate::BASE_LIGHT_FILTER) . (isset($registry->blocksDirectSkyLight[$stateId]) ? "\x01" : "\x00");
			}
			hash_update($context, pack("cCV", $y, $layer?->getBitsPerBlock() ?? 0, strlen($light)) . $light . ($layer?->getWordArray() ?? ""));
		}
		return hash_final($context, true);
	}

	private static function key(int $chunkX, int $chunkZ) : string{
		return pack("ll", $chunkX, $chunkZ);
	}
}
