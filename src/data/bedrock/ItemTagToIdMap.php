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

use pocketmine\network\mcpe\protocol\ProtocolInfo;
use pocketmine\utils\AssumptionFailedError;
use pocketmine\utils\Filesystem;
use pocketmine\utils\ProtocolSingletonTrait;
use pocketmine\utils\Utils;
use function array_keys;
use function gettype;
use function is_array;
use function is_string;
use function json_decode;
use function str_replace;
use const JSON_THROW_ON_ERROR;

/**
 * Tracks Minecraft Bedrock item tags, and the item IDs which belong to them
 *
 * @internal
 */
final class ItemTagToIdMap{
	use ProtocolSingletonTrait;

	private const PATHS = [
		ProtocolInfo::PROTOCOL_1_26_70 => "-1.26.70",
		ProtocolInfo::PROTOCOL_1_26_60 => "",
		ProtocolInfo::PROTOCOL_1_26_51 => "",
		ProtocolInfo::PROTOCOL_1_26_50 => "",
		ProtocolInfo::PROTOCOL_1_26_44 => "",
		ProtocolInfo::PROTOCOL_1_26_40 => "",
		ProtocolInfo::PROTOCOL_1_26_30 => "",
		ProtocolInfo::PROTOCOL_1_26_20 => "-1.26.20",
		ProtocolInfo::PROTOCOL_1_26_10 => "-1.26.0",
		ProtocolInfo::PROTOCOL_1_26_0 => "-1.26.0",
		ProtocolInfo::PROTOCOL_1_21_130 => "-1.21.130",
		ProtocolInfo::PROTOCOL_1_21_124 => "-1.21.111",
		ProtocolInfo::PROTOCOL_1_21_120 => "-1.21.111",
		ProtocolInfo::PROTOCOL_1_21_111 => "-1.21.111",
		ProtocolInfo::PROTOCOL_1_21_100 => "-1.21.100",
		ProtocolInfo::PROTOCOL_1_21_93 => "-1.21.90",
		ProtocolInfo::PROTOCOL_1_21_90 => "-1.21.90",
		ProtocolInfo::PROTOCOL_1_21_80 => "-1.21.80",
		ProtocolInfo::PROTOCOL_1_21_70 => "-1.21.70",
		ProtocolInfo::PROTOCOL_1_21_60 => "-1.21.50",
		ProtocolInfo::PROTOCOL_1_21_50 => "-1.21.50",
		ProtocolInfo::PROTOCOL_1_21_40 => "-1.21.20",
		ProtocolInfo::PROTOCOL_1_21_30 => "-1.21.30",
		ProtocolInfo::PROTOCOL_1_21_20 => "-1.21.20",
		ProtocolInfo::PROTOCOL_1_21_2 => "-1.21.0",
		ProtocolInfo::PROTOCOL_1_21_0 => "-1.21.0",
		ProtocolInfo::PROTOCOL_1_20_80 => "-1.20.80",
		ProtocolInfo::PROTOCOL_1_20_70 => "-1.20.70",
		ProtocolInfo::PROTOCOL_1_20_60 => "-1.20.60",
		ProtocolInfo::PROTOCOL_1_20_50 => "-1.20.50",
		ProtocolInfo::PROTOCOL_1_20_40 => "-1.20.0",
		ProtocolInfo::PROTOCOL_1_20_30 => "-1.20.0",
		ProtocolInfo::PROTOCOL_1_20_10 => "-1.20.0",
		ProtocolInfo::PROTOCOL_1_20_0 => "-1.20.0",
	];

	private static function make(int $protocolId) : self{
		$map = json_decode(Filesystem::fileGetContents(str_replace(".json", self::PATHS[$protocolId] . ".json", BedrockDataFiles::ITEM_TAGS_JSON)), true, flags: JSON_THROW_ON_ERROR);
		if(!is_array($map)){
			throw new AssumptionFailedError("Invalid item tag map, expected array");
		}
		$cleanMap = [];
		foreach(Utils::promoteKeys($map) as $tagName => $ids){
			if(!is_string($tagName)){
				throw new AssumptionFailedError("Invalid item tag name $tagName, expected string as key");
			}
			if(!is_array($ids)){
				throw new AssumptionFailedError("Invalid item tag $tagName, expected array of IDs as value");
			}
			$cleanIds = [];
			foreach($ids as $id){
				if(!is_string($id)){
					throw new AssumptionFailedError("Invalid item tag $tagName, expected string as ID, got " . gettype($id));
				}
				$cleanIds[] = $id;
			}
			$cleanMap[$tagName] = $cleanIds;
		}

		return new self($cleanMap);
	}

	/**
	 * @var true[][]
	 * @phpstan-var array<string, array<string, true>>
	 */
	private array $tagToIdsMap = [];

	/**
	 * @param string[][] $tagToIds
	 * @phpstan-param array<string, list<string>> $tagToIds
	 */
	public function __construct(
		array $tagToIds
	){
		foreach(Utils::stringifyKeys($tagToIds) as $tag => $ids){
			foreach($ids as $id){
				$this->tagToIdsMap[$tag][$id] = true;
			}
		}
	}

	/**
	 * @return string[]
	 * @phpstan-return list<string>
	 */
	public function getIdsForTag(string $tag) : array{
		return array_keys($this->tagToIdsMap[$tag] ?? []);
	}

	public function tagContainsId(string $tag, string $id) : bool{
		return isset($this->tagToIdsMap[$tag][$id]);
	}

	public function addIdToTag(string $tag, string $id) : void{
		$this->tagToIdsMap[$tag][$id] = true;
	}

	/**
	 * $this - $other
	 *
	 * @return array<string, list<string>>
	 */
	public function diff(ItemTagToIdMap $other) : array{
		$diff = [];
		foreach(Utils::stringifyKeys($this->tagToIdsMap) as $tag => $ids){
			foreach(Utils::stringifyKeys($ids) as $id => $_){
				if(!$other->tagContainsId($tag, $id)){
					$diff[$tag][] = $id;
				}
			}
		}
		return $diff;
	}
}
