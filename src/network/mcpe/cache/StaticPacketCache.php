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

namespace pocketmine\network\mcpe\cache;

use pocketmine\color\Color;
use pocketmine\data\bedrock\BedrockDataFiles;
use pocketmine\data\SavedDataLoadingException;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\network\mcpe\protocol\AvailableActorIdentifiersPacket;
use pocketmine\network\mcpe\protocol\BiomeDefinitionListPacket;
use pocketmine\network\mcpe\protocol\ItemRegistryPacket;
use pocketmine\network\mcpe\protocol\JigsawStructureDataPacket;
use pocketmine\network\mcpe\protocol\ProtocolInfo;
use pocketmine\network\mcpe\protocol\serializer\ItemTypeDictionary;
use pocketmine\network\mcpe\protocol\serializer\NetworkNbtSerializer;
use pocketmine\network\mcpe\protocol\types\biome\BiomeDefinitionEntry;
use pocketmine\network\mcpe\protocol\types\BlockPaletteEntry;
use pocketmine\network\mcpe\protocol\types\CacheableNbt;
use pocketmine\network\mcpe\protocol\types\SerializableVoxelCells;
use pocketmine\network\mcpe\protocol\types\SerializableVoxelShape;
use pocketmine\network\mcpe\protocol\VoxelShapesPacket;
use pocketmine\utils\Filesystem;
use pocketmine\utils\SingletonTrait;
use pocketmine\utils\Utils;
use pocketmine\world\biome\model\BiomeDefinitionEntryData;
use function count;
use function get_debug_type;
use function is_array;
use function json_decode;
use const JSON_THROW_ON_ERROR;
use const pocketmine\BEDROCK_DATA_PATH;

class StaticPacketCache{
	use SingletonTrait;

	private ?BiomeDefinitionListPacket $biomeDefs2670 = null;
	private ?AvailableActorIdentifiersPacket $actors2670 = null;
	private ?JigsawStructureDataPacket $jigsaw2670 = null;
	private ?VoxelShapesPacket $voxelShapes2670 = null;
	/** @var list<BlockPaletteEntry>|null */
	private ?array $blockPalette2670 = null;
	/** @phpstan-var \WeakMap<ItemTypeDictionary, ItemRegistryPacket>|null */
	private ?\WeakMap $itemRegistries = null;

	/**
	 * @phpstan-return CacheableNbt<\pocketmine\nbt\tag\CompoundTag>
	 */
	protected static function loadCompoundFromFile(string $filePath) : CacheableNbt{
		return new CacheableNbt((new NetworkNbtSerializer())->read(Filesystem::fileGetContents($filePath))->mustGetCompoundTag());
	}

	/**
	 * @return list<BiomeDefinitionEntry>
	 */
	private static function loadBiomeDefinitionModel(string $filePath) : array{
		$biomeEntries = json_decode(Filesystem::fileGetContents($filePath), associative: true);
		if(!is_array($biomeEntries)){
			throw new SavedDataLoadingException("$filePath root should be an array, got " . get_debug_type($biomeEntries));
		}

		$jsonMapper = new \JsonMapper();
		$jsonMapper->bExceptionOnMissingData = true;
		$jsonMapper->bStrictObjectTypeChecking = true;
		$jsonMapper->bEnforceMapType = false;

		$entries = [];
		foreach(Utils::promoteKeys($biomeEntries) as $biomeName => $entry){
			if(!is_array($entry)){
				throw new SavedDataLoadingException("$filePath should be an array of objects, got " . get_debug_type($entry));
			}

			try{
				$biomeDefinition = $jsonMapper->map($entry, new BiomeDefinitionEntryData());

				$mapWaterColour = $biomeDefinition->mapWaterColour;
				$entries[] = new BiomeDefinitionEntry(
					(string) $biomeName,
					$biomeDefinition->id,
					$biomeDefinition->temperature,
					$biomeDefinition->downfall,
					$biomeDefinition->redSporeDensity,
					$biomeDefinition->blueSporeDensity,
					$biomeDefinition->ashDensity,
					$biomeDefinition->whiteAshDensity,
					$biomeDefinition->foliageSnow,
					$biomeDefinition->depth,
					$biomeDefinition->scale,
					new Color(
						$mapWaterColour->r,
						$mapWaterColour->g,
						$mapWaterColour->b,
						$mapWaterColour->a
					),
					$biomeDefinition->rain,
					count($biomeDefinition->tags) > 0 ? $biomeDefinition->tags : null,
				);
			}catch(\JsonMapper_Exception $e){
				throw new \RuntimeException($e->getMessage(), 0, $e);
			}
		}

		return $entries;
	}

	private static function make() : self{
		return new self(
			BiomeDefinitionListPacket::fromDefinitions(self::loadBiomeDefinitionModel(BedrockDataFiles::BIOME_DEFINITIONS_JSON)),
			BiomeDefinitionListPacket::createLegacy(self::loadCompoundFromFile(BedrockDataFiles::BIOME_DEFINITIONS_NBT)),
			AvailableActorIdentifiersPacket::create(self::loadCompoundFromFile(BedrockDataFiles::ENTITY_IDENTIFIERS_NBT))
		);
	}

	public function __construct(
		private BiomeDefinitionListPacket $biomeDefs,
		private BiomeDefinitionListPacket $legacyBiomeDefs,
		private AvailableActorIdentifiersPacket $availableActorIdentifiers
	){}

	public function getBiomeDefs(int $protocolId) : BiomeDefinitionListPacket{
		if($protocolId >= ProtocolInfo::PROTOCOL_1_26_70){
			return $this->biomeDefs2670 ??= BiomeDefinitionListPacket::fromDefinitions(self::loadBiomeDefinitionModel(BEDROCK_DATA_PATH . 'biome_definitions-1.26.70.json'));
		}
		return $protocolId >= ProtocolInfo::PROTOCOL_1_21_80 ? $this->biomeDefs : $this->legacyBiomeDefs;
	}

	/** @return list<BlockPaletteEntry> */
	public function getDataDrivenBlockPalette(int $protocolId) : array{
		if($protocolId < ProtocolInfo::PROTOCOL_1_26_70){
			return [];
		}
		if($this->blockPalette2670 === null){
			$path = BEDROCK_DATA_PATH . 'data_driven_blocks-1.26.70.nbt';
			$compound = (new NetworkNbtSerializer())->read(Filesystem::fileGetContents($path))->mustGetCompoundTag();
			$entries = $compound->getListTag('blockPalette', CompoundTag::class) ??
				throw new SavedDataLoadingException("Missing blockPalette in $path");
			$palette = [];
			foreach($entries as $entry){
				$name = $entry->getString('name');
				$states = $entry->getCompoundTag('states') ??
					throw new SavedDataLoadingException("Missing states for $name in $path");
				$palette[] = new BlockPaletteEntry($name, new CacheableNbt($states));
			}
			$this->blockPalette2670 = $palette;
		}
		return $this->blockPalette2670;
	}

	public function getJigsawStructures2670() : JigsawStructureDataPacket{
		return $this->jigsaw2670 ??= JigsawStructureDataPacket::create(self::loadCompoundFromFile(BEDROCK_DATA_PATH . 'jigsaw_structures_data-1.26.70.nbt'));
	}

	public function getVoxelShapes2670() : VoxelShapesPacket{
		if($this->voxelShapes2670 === null){
			/** @var array{shapes: list<array{cells: array{xSize: int, ySize: int, zSize: int, storage: list<int>}, x: list<float>, y: list<float>, z: list<float>}>, nameMap: array<string, int>} $data */
			$data = json_decode(Filesystem::fileGetContents(BEDROCK_DATA_PATH . 'voxel_shapes-1.26.70.json'), true, flags: JSON_THROW_ON_ERROR);
			$shapes = [];
			foreach($data['shapes'] as $entry){
				$cells = $entry['cells'];
				$shapes[] = new SerializableVoxelShape(
					new SerializableVoxelCells($cells['xSize'], $cells['ySize'], $cells['zSize'], $cells['storage']),
					$entry['x'],
					$entry['y'],
					$entry['z']
				);
			}
			$this->voxelShapes2670 = VoxelShapesPacket::create($shapes, $data['nameMap'], 0);
		}
		return $this->voxelShapes2670;
	}

	public function getItemRegistry(ItemTypeDictionary $dictionary) : ItemRegistryPacket{
		$this->itemRegistries ??= new \WeakMap();
		return $this->itemRegistries[$dictionary] ??= ItemRegistryPacket::create($dictionary->getEntries());
	}

	public function getAvailableActorIdentifiers(int $protocolId = ProtocolInfo::PROTOCOL_1_26_60) : AvailableActorIdentifiersPacket{
		if($protocolId >= ProtocolInfo::PROTOCOL_1_26_70){
			return $this->actors2670 ??= AvailableActorIdentifiersPacket::create(self::loadCompoundFromFile(BEDROCK_DATA_PATH . 'entity_identifiers-1.26.70.nbt'));
		}
		return $this->availableActorIdentifiers;
	}
}
