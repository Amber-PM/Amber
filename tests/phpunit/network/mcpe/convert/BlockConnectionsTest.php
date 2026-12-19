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

use PHPUnit\Framework\TestCase;
use pmmp\encoding\ByteBufferReader;
use pmmp\encoding\VarInt;
use pocketmine\block\Block;
use pocketmine\block\RuntimeBlockStateRegistry;
use pocketmine\block\utils\StairShape;
use pocketmine\block\VanillaBlocks;
use pocketmine\math\Facing;
use pocketmine\nbt\tag\Tag;
use pocketmine\network\mcpe\protocol\ProtocolInfo;
use pocketmine\network\mcpe\protocol\types\DimensionIds;
use pocketmine\network\mcpe\serializer\ChunkSerializer;
use pocketmine\world\format\Chunk;
use pocketmine\world\World;
use function array_map;
use function ord;

class BlockConnectionsTest extends TestCase{

	/**
	 * @phpstan-param array<string, int> $blocks
	 * @phpstan-return \Closure(int, int) : int
	 */
	private static function around(array $blocks) : \Closure{
		return fn(int $x, int $z) : int => $blocks["$x:$z"] ?? Block::EMPTY_STATE_ID;
	}

	/**
	 * @phpstan-return array<string, int|string>
	 */
	private static function properties(int $protocolId, int $stateId, int $variant) : array{
		$translator = TypeConverter::getInstance($protocolId)->getBlockTranslator();
		$dictionary = $translator->getBlockStateDictionary();
		$networkId = $dictionary->lookupVariantStateId($translator->internalIdToNetworkId($stateId), $variant);
		$data = $dictionary->generateDataFromStateId($networkId);
		self::assertNotNull($data);
		return array_map(fn(Tag $tag) => $tag->getValue(), $data->getStates());
	}

	public function testFenceJoinsFencesAndFullBlocks() : void{
		$fence = VanillaBlocks::OAK_FENCE()->getStateId();
		$variant = BlockConnections::getVariant($fence, self::around([
			"0:-1" => $fence,
			"1:0" => VanillaBlocks::STONE()->getStateId(),
			"-1:0" => VanillaBlocks::GLASS_PANE()->getStateId(),
		]));
		self::assertSame(BlockConnections::NORTH | BlockConnections::EAST, $variant);

		$properties = self::properties(ProtocolInfo::PROTOCOL_1_26_50, $fence, $variant);
		self::assertSame(1, $properties["minecraft:connection_north"]);
		self::assertSame(1, $properties["minecraft:connection_east"]);
		self::assertSame(0, $properties["minecraft:connection_south"]);
		self::assertSame(0, $properties["minecraft:connection_west"]);
	}

	public function testStairCorner() : void{
		$stair = VanillaBlocks::OAK_STAIRS()->setFacing(Facing::NORTH);
		$variant = BlockConnections::getVariant($stair->getStateId(), self::around([
			"0:-1" => VanillaBlocks::OAK_STAIRS()->setFacing(Facing::EAST)->getStateId()
		]));
		self::assertSame(BlockConnections::CORNER_OUTER_RIGHT, $variant);
		self::assertSame("outer_right", self::properties(ProtocolInfo::PROTOCOL_1_26_50, $stair->getStateId(), $variant)["minecraft:corner"]);
		self::assertSame(StairShape::STRAIGHT, $stair->getShape());
	}

	public function testOlderPalettesHaveNoVariants() : void{
		self::assertFalse(TypeConverter::getInstance(ProtocolInfo::PROTOCOL_1_26_30)->getBlockTranslator()->getBlockStateDictionary()->hasVariants());
		self::assertTrue(TypeConverter::getInstance(ProtocolInfo::PROTOCOL_1_26_50)->getBlockTranslator()->getBlockStateDictionary()->hasVariants());
	}

	public function testEveryStateCanBeANeighbour() : void{
		$pane = VanillaBlocks::GLASS_PANE()->getStateId();
		foreach(RuntimeBlockStateRegistry::getInstance()->getAllKnownStates() as $state){
			BlockConnections::getVariant($pane, self::around(["0:-1" => $state->getStateId()]));
		}
		$this->addToAssertionCount(1);
	}

	public function testSubChunkReadsTheAdjacentChunk() : void{
		$fence = VanillaBlocks::OAK_FENCE()->getStateId();
		$chunk = new Chunk([], false);
		$chunk->setBlockStateId(0, 0, 0, $fence);
		$west = new Chunk([], false);
		$west->setBlockStateId(15, 0, 0, $fence);

		$converter = TypeConverter::getInstance(ProtocolInfo::PROTOCOL_1_26_50);
		$translator = $converter->getBlockTranslator();
		$expected = $translator->getBlockStateDictionary()->lookupVariantStateId($translator->internalIdToNetworkId($fence), BlockConnections::WEST);

		$subChunks = ChunkSerializer::serializeSubChunks($chunk, DimensionIds::OVERWORLD, $converter, [World::chunkHash(-1, 0) => $west]);
		$data = $subChunks[4];
		$bits = ord($data[2]) >> 1;
		self::assertGreaterThan(0, $bits);
		$perWord = (int) (32 / $bits);
		$reader = new ByteBufferReader($data);
		$reader->setOffset(3 + (int) (($perWord - 1 + 4096) / $perWord) * 4);
		$ids = [];
		for($i = 0, $count = VarInt::readSignedInt($reader); $i < $count; ++$i){
			$ids[] = VarInt::readSignedInt($reader);
		}
		self::assertContains($expected, $ids);
	}
}
