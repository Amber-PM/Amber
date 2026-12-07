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

namespace pocketmine\network\mcpe\convert;

use pocketmine\data\bedrock\block\BlockStateData;
use pocketmine\data\bedrock\block\BlockTypeNames;
use pocketmine\nbt\NbtDataException;
use pocketmine\nbt\tag\Tag;
use pocketmine\nbt\TreeRoot;
use pocketmine\network\mcpe\protocol\serializer\NetworkNbtSerializer;
use pocketmine\utils\Utils;
use pocketmine\world\format\io\GlobalBlockStateHandlers;
use function array_key_first;
use function array_map;
use function count;
use function get_debug_type;
use function is_array;
use function is_int;
use function is_string;
use function json_decode;
use const JSON_THROW_ON_ERROR;

/**
 * Handles translation of network block runtime IDs into blockstate data, and vice versa
 */
final class BlockStateDictionary{
	/** Blockstate properties clients have from 1.26.50 that the server's block model does not. */
	private const NETWORK_ONLY_PROPERTIES = [
		"minecraft:corner" => true,
		"minecraft:connection_north" => true,
		"minecraft:connection_south" => true,
		"minecraft:connection_east" => true,
		"minecraft:connection_west" => true,
	];

	/**
	 * @var int[][]|int[]
	 * @phpstan-var array<string, array<string, int>|int>
	 */
	private array $stateDataToStateIdLookup = [];

	/**
	 * @var int[][]
	 * @phpstan-var array<int, array<int, int>>
	 */
	private array $variants = [];

	/**
	 * @var int[][]|null
	 * @phpstan-var array<string, array<int, int>|int>|null
	 */
	private ?array $idMetaToStateIdLookupCache = null;

	/**
	 * @param BlockStateDictionaryEntry[] $states
	 *
	 * @phpstan-param list<BlockStateDictionaryEntry> $states
	 */
	public function __construct(
		private array $states
	){
		$table = [];
		foreach($this->states as $stateId => $stateNbt){
			$raw = $stateNbt->getRawStateProperties();
			if($stateNbt->hasStrippedProperties() && isset($table[$stateNbt->getStateName()][$raw])){
				continue; //keep the default state (listed first) for server lookups
			}
			$table[$stateNbt->getStateName()][$raw] = $stateId;
		}

		foreach($this->states as $stateId => $stateNbt){
			if($stateNbt->hasStrippedProperties()){
				$baseId = $table[$stateNbt->getStateName()][$stateNbt->getRawStateProperties()];
				$this->variants[$baseId][self::encodeVariant($stateNbt->generateStateData())] = $stateId;
			}
		}

		//setup fast path for stateless blocks
		foreach(Utils::stringifyKeys($table) as $name => $stateIds){
			if(count($stateIds) === 1){
				$this->stateDataToStateIdLookup[$name] = $stateIds[array_key_first($stateIds)];
			}else{
				$this->stateDataToStateIdLookup[$name] = $stateIds;
			}
		}

		$standardSkull = $this->stateDataToStateIdLookup[BlockTypeNames::SKELETON_SKULL];
		foreach([
			BlockTypeNames::WITHER_SKELETON_SKULL,
			BlockTypeNames::ZOMBIE_HEAD,
			BlockTypeNames::PLAYER_HEAD,
			BlockTypeNames::CREEPER_HEAD,
			BlockTypeNames::DRAGON_HEAD,
			BlockTypeNames::PIGLIN_HEAD
		] as $skull){
			if(!isset($this->stateDataToStateIdLookup[$skull])){
				$this->stateDataToStateIdLookup[$skull] = $standardSkull;
			}
		}
	}

	private static function encodeVariant(BlockStateData $data) : int{
		$states = $data->getStates();
		$corner = $states["minecraft:corner"] ?? null;
		if($corner !== null){
			return match($corner->getValue()){
				"inner_left" => BlockConnections::CORNER_INNER_LEFT,
				"inner_right" => BlockConnections::CORNER_INNER_RIGHT,
				"outer_left" => BlockConnections::CORNER_OUTER_LEFT,
				"outer_right" => BlockConnections::CORNER_OUTER_RIGHT,
				default => BlockConnections::CORNER_NONE
			};
		}

		$variant = 0;
		foreach([
			"minecraft:connection_north" => BlockConnections::NORTH,
			"minecraft:connection_south" => BlockConnections::SOUTH,
			"minecraft:connection_east" => BlockConnections::EAST,
			"minecraft:connection_west" => BlockConnections::WEST,
		] as $property => $bit){
			if(($states[$property] ?? null)?->getValue() === 1){
				$variant |= $bit;
			}
		}
		return $variant;
	}

	public function hasVariants() : bool{ return count($this->variants) > 0; }

	public function lookupVariantStateId(int $baseStateId, int $variant) : int{
		return $this->variants[$baseStateId][$variant] ?? $baseStateId;
	}

	/**
	 * @return int[][]
	 * @phpstan-return array<string, array<int, int>|int>
	 */
	private function getIdMetaToStateIdLookup() : array{
		if($this->idMetaToStateIdLookupCache === null){
			$table = [];
			//TODO: if we ever allow mutating the dictionary, this would need to be rebuilt on modification

			foreach($this->states as $i => $state){
				$table[$state->getStateName()][$state->getMeta()] = $i;
			}

			$this->idMetaToStateIdLookupCache = [];
			foreach(Utils::stringifyKeys($table) as $name => $metaToStateId){
				//if only one meta value exists
				if(count($metaToStateId) === 1){
					$this->idMetaToStateIdLookupCache[$name] = $metaToStateId[array_key_first($metaToStateId)];
				}else{
					$this->idMetaToStateIdLookupCache[$name] = $metaToStateId;
				}
			}
		}

		return $this->idMetaToStateIdLookupCache;
	}

	public function generateDataFromStateId(int $networkRuntimeId) : ?BlockStateData{
		return ($this->states[$networkRuntimeId] ?? null)?->generateStateData();
	}

	public function generateCurrentDataFromStateId(int $networkRuntimeId) : ?BlockStateData{
		return ($this->states[$networkRuntimeId] ?? null)?->generateCurrentStateData();
	}

	/**
	 * Searches for the appropriate state ID which matches the given blockstate NBT.
	 * Returns null if there were no matches.
	 */
	public function lookupStateIdFromData(BlockStateData $data) : ?int{
		$name = $data->getName();

		$lookup = $this->stateDataToStateIdLookup[$name] ?? null;
		return match(true){
			$lookup === null => null,
			is_int($lookup) => $lookup,
			is_array($lookup) => $lookup[BlockStateDictionaryEntry::encodeStateProperties($data->getStates())] ?? null
		};
	}

	/**
	 * Returns the state of the named block whose properties best match the given ones (most properties with equal
	 * values), or null if the block does not exist in this palette.
	 *
	 * @param Tag[] $properties
	 * @phpstan-param array<string, Tag> $properties
	 */
	public function lookupClosestStateId(string $name, array $properties) : ?int{
		$lookup = $this->stateDataToStateIdLookup[$name] ?? null;
		if($lookup === null || is_int($lookup)){
			return $lookup;
		}
		$best = null;
		$bestScore = -1;
		foreach($lookup as $stateId){
			$score = 0;
			foreach($this->states[$stateId]->generateCurrentStateData()->getStates() as $property => $value){
				if(isset($properties[$property]) && $properties[$property]->equals($value)){
					++$score;
				}
			}
			if($score > $bestScore){
				$best = $stateId;
				$bestScore = $score;
			}
		}
		return $best;
	}

	/**
	 * Returns the blockstate meta value associated with the given blockstate runtime ID.
	 * This is used for serializing crafting recipe inputs.
	 */
	public function getMetaFromStateId(int $networkRuntimeId) : ?int{
		return ($this->states[$networkRuntimeId] ?? null)?->getMeta();
	}

	/**
	 * Returns the blockstate data associated with the given block ID and meta value.
	 * This is used for deserializing crafting recipe inputs.
	 */
	public function lookupStateIdFromIdMeta(string $id, int $meta) : ?int{
		$metas = $this->getIdMetaToStateIdLookup()[$id] ?? null;
		return match(true){
			$metas === null => null,
			is_int($metas) => $metas,
			is_array($metas) => $metas[$meta] ?? null
		};
	}

	/**
	 * Returns an array mapping runtime ID => blockstate data.
	 * @return BlockStateDictionaryEntry[]
	 * @phpstan-return array<int, BlockStateDictionaryEntry>
	 */
	public function getStates() : array{ return $this->states; }

	/**
	 * @return BlockStateData[]
	 * @phpstan-return list<BlockStateData>
	 *
	 * @throws NbtDataException
	 */
	public static function loadPaletteFromString(string $blockPaletteContents) : array{
		return array_map(
			fn(TreeRoot $root) => BlockStateData::fromNbt($root->mustGetCompoundTag()),
			(new NetworkNbtSerializer())->readMultiple($blockPaletteContents)
		);
	}

	/**
	 * @param int[]|null $networkIds when set, states are keyed by these (hashed) network ids instead of their index
	 */
	public static function loadFromString(string $blockPaletteContents, string $metaMapContents, ?array $networkIds = null) : self{
		$upgrader = GlobalBlockStateHandlers::getUpgrader()->getBlockStateUpgrader();
		$metaMap = json_decode($metaMapContents, flags: JSON_THROW_ON_ERROR);
		if(!is_array($metaMap)){
			throw new \InvalidArgumentException("Invalid metaMap, expected array for root type, got " . get_debug_type($metaMap));
		}

		$entries = [];

		$uniqueNames = [];

		//this hack allows the internal cache index to use interned strings which are already available in the
		//core code anyway, saving around 40 KB of memory
		foreach((new \ReflectionClass(BlockTypeNames::class))->getConstants() as $value){
			if(is_string($value)){
				$uniqueNames[$value] = $value;
			}
		}

		$palette = self::loadPaletteFromString($blockPaletteContents);
		foreach($palette as $i => $state){
			$meta = $metaMap[$i] ?? null;
			if($meta === null){
				throw new \InvalidArgumentException("Missing associated meta value for state $i (" . $state->toNbt() . ")");
			}
			if(!is_int($meta)){
				throw new \InvalidArgumentException("Invalid metaMap offset $i, expected int, got " . get_debug_type($meta));
			}
			$newState = $upgrader->upgrade($state);
			$uniqueName = $uniqueNames[$newState->getName()] ??= $newState->getName();
			$currentStates = $newState->getStates();
			$stripped = false;
			foreach($currentStates as $property => $_){
				if(isset(self::NETWORK_ONLY_PROPERTIES[$property])){
					unset($currentStates[$property]);
					$stripped = true;
				}
			}
			$entries[$networkIds === null ? $i : ($networkIds[$i] ?? throw new \InvalidArgumentException("Missing network id for state $i"))] = new BlockStateDictionaryEntry($uniqueName, $currentStates, $meta, $stripped || !$newState->equals($state) ? $state : null, $stripped);
		}

		return new self($entries);
	}
}
