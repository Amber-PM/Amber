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

namespace pocketmine\world;

use PHPUnit\Framework\TestCase;
use pocketmine\block\Block;
use pocketmine\block\BlockTypeIds;
use pocketmine\block\DragonEgg;
use pocketmine\block\VanillaBlocks;
use pocketmine\lang\Language;
use pocketmine\scheduler\AsyncPool;
use pocketmine\Server;
use pocketmine\ServerConfigGroup;
use pocketmine\thread\log\AttachableThreadSafeLogger;
use pocketmine\utils\Config;
use pocketmine\utils\Filesystem;
use pocketmine\world\format\Chunk;
use pocketmine\world\format\io\ChunkData;
use pocketmine\world\format\io\leveldb\LevelDB;
use pocketmine\world\format\PalettedBlockArray;
use pocketmine\world\format\SubChunk;
use pocketmine\world\light\LightArrayCache;
use pocketmine\world\light\LightPopulationTask;
use Symfony\Component\Filesystem\Path;
use function array_map;
use function array_shift;
use function file_put_contents;
use function is_dir;
use function md5;
use function mt_rand;
use function mt_srand;
use function serialize;
use function sys_get_temp_dir;
use function uniqid;

final class WorldStorageTest extends TestCase{
	private string $path;
	private World $world;
	/**
	 * @var LightPopulationTask[]
	 * @phpstan-var list<LightPopulationTask>
	 */
	private array $tasks = [];

	protected function setUp() : void{
		$this->path = Path::join(sys_get_temp_dir(), uniqid("world-storage-", true));
		LevelDB::generate($this->path, "test", WorldCreationOptions::create());
		$this->openWorld();
	}

	protected function tearDown() : void{
		if($this->world->isLoaded()){
			$this->world->onUnload();
		}
		Filesystem::recursiveUnlink($this->path);
	}

	private function openWorld() : void{
		$server = $this->createMock(Server::class);
		$server->method("getLogger")->willReturn(new class extends AttachableThreadSafeLogger{
			public function emergency($message){}

			public function alert($message){}

			public function critical($message){}

			public function error($message){}

			public function warning($message){}

			public function notice($message){}

			public function info($message){}

			public function debug($message){}

			public function log($level, $message){}

			public function logException(\Throwable $e, $trace = null){}
		});
		$server->method("getConfigGroup")->willReturn(new ServerConfigGroup(
			new Config(Path::join($this->path, "pocketmine.yml"), Config::YAML, ["chunk-ticking" => ["disable-block-ticking" => []]]),
			new Config(Path::join($this->path, "server.properties"), Config::PROPERTIES)
		));
		$server->method("getLanguage")->willReturn($this->createMock(Language::class));
		$pool = $this->createMock(AsyncPool::class);
		$pool->method("submitTask")->willReturnCallback(function(LightPopulationTask $task) : int{
			$task->onRun();
			$this->tasks[] = $task;
			return 0;
		});
		$this->world = new World($server, "test", new LevelDB($this->path, $this->createMock(\Logger::class)), $pool);
	}

	private function reopenWorld() : void{
		$this->world->onUnload();
		$this->openWorld();
	}

	private function setTerrain(int $chunkX, int $chunkZ) : Chunk{
		$subChunks = [];
		$stone = VanillaBlocks::STONE()->getStateId();
		$air = VanillaBlocks::AIR()->getStateId();
		for($y = Chunk::MIN_SUBCHUNK_INDEX; $y <= Chunk::MAX_SUBCHUNK_INDEX; ++$y){
			$subChunks[$y] = new SubChunk($air, $y < 4 ? [new PalettedBlockArray($stone)] : [], new PalettedBlockArray(1));
		}
		$chunk = new Chunk($subChunks, true);
		$this->world->setChunk($chunkX, $chunkZ, $chunk);
		return $chunk;
	}

	private function orderLight(int $chunkX, int $chunkZ) : void{
		(new \ReflectionMethod(World::class, "orderLightPopulation"))->invoke($this->world, $chunkX, $chunkZ);
	}

	private function completeLight() : void{
		while(($task = array_shift($this->tasks)) !== null){
			$task->onCompletion();
		}
		$this->executeLightUpdates();
	}

	private function executeLightUpdates() : void{
		(new \ReflectionMethod(World::class, "executeQueuedLightUpdates"))->invoke($this->world);
	}

	private function writeQueue() : void{
		$queue = new \ReflectionProperty(World::class, "autoSaveQueue");
		while($queue->getValue($this->world) !== []){
			(new \ReflectionMethod(World::class, "writeQueuedChunks"))->invoke($this->world);
		}
	}

	private function setBlock(int $x, int $y, int $z, Block $block, bool $update = true) : void{
		$this->world->setBlockAt($x, $y, $z, $block, $update);
	}

	private static function describeLight(Chunk $chunk) : string{
		return md5(serialize([
			$chunk->getHeightMapArray(),
			array_map(fn(SubChunk $s) => [$s->getBlockLightArray()->getData(), $s->getBlockSkyLightArray()->getData()], $chunk->getSubChunks())
		]));
	}

	private static function computeLight(Chunk $chunk) : string{
		$fresh = clone $chunk;
		$task = new LightPopulationTask($fresh, function(array $blockLight, array $skyLight, array $heightMap) use ($fresh) : void{
			$fresh->setHeightMapArray($heightMap);
			foreach($fresh->getSubChunks() as $y => $subChunk){
				$subChunk->setBlockLightArray($blockLight[$y]);
				$subChunk->setBlockSkyLightArray($skyLight[$y]);
			}
		});
		$task->onRun();
		$task->onCompletion();
		return self::describeLight($fresh);
	}

	private function getSavedTypeId(int $x, int $y, int $z) : int{
		$data = (new \ReflectionProperty(World::class, "provider"))->getValue($this->world)->loadChunk($x >> 4, $z >> 4);
		self::assertNotNull($data);
		$chunk = new Chunk($data->getData()->getSubChunks(), true);
		return $chunk->getBlockStateId($x & 15, $y, $z & 15) >> Block::INTERNAL_STATE_DATA_BITS;
	}

	public function testLightIsRestoredAfterReload() : void{
		$chunk = $this->setTerrain(0, 0);
		$this->orderLight(0, 0);
		$this->completeLight();
		self::assertSame(self::computeLight($chunk), self::describeLight($chunk));

		$this->setBlock(3, 64, 4, VanillaBlocks::GLOWSTONE());
		$this->setBlock(8, 70, 8, VanillaBlocks::STONE());
		$this->setBlock(5, 63, 5, VanillaBlocks::AIR());
		$this->reopenWorld();

		$loaded = $this->world->loadChunk(0, 0);
		self::assertNotNull($loaded);
		self::assertNotSame($chunk, $loaded);
		self::assertTrue($loaded->isLightPopulated());
		self::assertSame(self::computeLight($loaded), self::describeLight($loaded));
		self::assertSame(15, $this->world->getBlockLightAt(3, 64, 4));

		$this->reopenWorld();
		$again = $this->world->loadChunk(0, 0);
		self::assertNotNull($again);
		self::assertTrue($again->isLightPopulated());
		self::assertSame(self::describeLight($loaded), self::describeLight($again));
	}

	public function testChangesDuringLightPopulation() : void{
		$blocks = [VanillaBlocks::AIR(), VanillaBlocks::STONE(), VanillaBlocks::GLOWSTONE(), VanillaBlocks::GLASS(), VanillaBlocks::WATER()->setStill()];
		for($seed = 0; $seed < 25; ++$seed){
			mt_srand($seed);
			$chunk = $this->setTerrain(0, 0);
			for($i = 0; $i < 60; ++$i){
				$this->setBlock(mt_rand(2, 5), mt_rand(60, 72), mt_rand(2, 5), $blocks[mt_rand(0, 4)]);
			}
			$this->orderLight(0, 0);
			for($i = 0; $i < 60; ++$i){
				$this->setBlock(mt_rand(2, 5), mt_rand(60, 72), mt_rand(2, 5), $blocks[mt_rand(0, 4)]);
			}
			$this->completeLight();
			self::assertTrue($chunk->isLightPopulated());
			self::assertSame(self::computeLight($chunk), self::describeLight($chunk), "seed $seed");
		}
	}

	public function testLightOfReplacedChunkIsNotUsed() : void{
		$this->setTerrain(0, 0);
		$this->orderLight(0, 0);
		$chunk = $this->setTerrain(0, 0);
		$this->completeLight();
		self::assertFalse($chunk->isLightPopulated());
	}

	public function testNeighbourChangeDropsCachedLight() : void{
		foreach([0, 1, 2] as $chunkX){
			$this->setTerrain($chunkX, 0);
			$this->orderLight($chunkX, 0);
		}
		$this->completeLight();
		self::assertTrue($this->world->unloadChunk(0, 0));
		$this->setBlock(16, 70, 5, VanillaBlocks::GLOWSTONE());
		self::assertFalse($this->world->loadChunk(0, 0)?->isLightPopulated());
		self::assertTrue($this->world->unloadChunk(1, 0));
		self::assertTrue($this->world->unloadChunk(2, 0));
		$this->reopenWorld();
		self::assertTrue($this->world->loadChunk(1, 0)?->isLightPopulated());
		self::assertTrue($this->world->loadChunk(2, 0)?->isLightPopulated());
	}

	public function testChangeWithoutLightUpdateIsNotCached() : void{
		foreach([0, 1, 2] as $chunkX){
			$this->setTerrain($chunkX, 0);
			$this->orderLight($chunkX, 0);
		}
		$this->completeLight();
		$this->setBlock(1, 70, 5, VanillaBlocks::GLOWSTONE(), false);
		$this->reopenWorld();
		self::assertFalse($this->world->loadChunk(0, 0)?->isLightPopulated());
		self::assertFalse($this->world->loadChunk(1, 0)?->isLightPopulated());
		self::assertTrue($this->world->loadChunk(2, 0)?->isLightPopulated());
	}

	public function testTerrainEditedOutsideTheServer() : void{
		$chunk = $this->setTerrain(0, 0);
		$this->orderLight(0, 0);
		$this->completeLight();
		$this->world->onUnload();

		$edited = clone $chunk;
		$edited->setBlockStateId(5, 64, 5, VanillaBlocks::GLOWSTONE()->getStateId());
		$provider = new LevelDB($this->path, $this->createMock(\Logger::class));
		$provider->saveChunk(0, 0, new ChunkData($edited->getSubChunks(), true, [], []), Chunk::DIRTY_FLAGS_ALL);
		$provider->close();

		$this->openWorld();
		self::assertFalse($this->world->loadChunk(0, 0)?->isLightPopulated());
	}

	public function testDamagedCacheIsRebuilt() : void{
		$this->setTerrain(0, 0);
		$this->orderLight(0, 0);
		$this->completeLight();
		$this->world->onUnload();
		file_put_contents(Path::join($this->path, LightArrayCache::DIRECTORY, "CURRENT"), "MANIFEST-999999\n");

		$this->openWorld();
		self::assertFalse($this->world->loadChunk(0, 0)?->isLightPopulated());
		$this->orderLight(0, 0);
		$this->completeLight();
		$this->reopenWorld();
		self::assertTrue($this->world->loadChunk(0, 0)?->isLightPopulated());
	}

	public function testNothingIsCachedWithoutAutoSave() : void{
		$this->world->setAutoSave(false);
		$this->setTerrain(0, 0);
		$this->orderLight(0, 0);
		$this->completeLight();
		$this->reopenWorld();
		self::assertFalse(is_dir(Path::join($this->path, LightArrayCache::DIRECTORY)));
	}

	public function testAutoSaveWritesStateOfItsMoment() : void{
		$this->setTerrain(0, 0);
		$this->setBlock(1, 64, 1, VanillaBlocks::GOLD());
		$this->setBlock(2, 64, 2, VanillaBlocks::CHEST());
		$this->world->queueAutoSave();
		$this->setBlock(1, 64, 1, VanillaBlocks::DIAMOND());
		$this->setBlock(2, 64, 2, VanillaBlocks::AIR());
		$this->writeQueue();
		self::assertSame(BlockTypeIds::GOLD, $this->getSavedTypeId(1, 64, 1));

		$this->reopenWorld();
		self::assertSame(BlockTypeIds::DIAMOND, $this->getSavedTypeId(1, 64, 1));
		self::assertNotNull($this->world->loadChunk(0, 0));
		self::assertNull($this->world->getTileAt(2, 64, 2));
	}

	public function testSecondAutoSaveKeepsUnwrittenChanges() : void{
		$this->setTerrain(0, 0);
		$this->setBlock(1, 64, 1, VanillaBlocks::GOLD());
		$this->world->queueAutoSave();
		$this->world->queueAutoSave();
		$this->writeQueue();
		self::assertSame(BlockTypeIds::GOLD, $this->getSavedTypeId(1, 64, 1));
	}

	public function testUnloadWritesQueuedChunk() : void{
		$this->setTerrain(0, 0);
		$this->setBlock(1, 64, 1, VanillaBlocks::GOLD());
		$this->world->queueAutoSave();
		$this->world->setAutoSave(false);
		$this->setBlock(1, 64, 1, VanillaBlocks::DIAMOND());
		$this->reopenWorld();
		self::assertSame(BlockTypeIds::GOLD, $this->getSavedTypeId(1, 64, 1));
	}

	public function testManualSaveReplacesQueue() : void{
		$this->setTerrain(0, 0);
		$this->world->queueAutoSave();
		$this->setBlock(1, 64, 1, VanillaBlocks::DIAMOND());
		$this->world->save(true);
		$this->writeQueue();
		self::assertSame(BlockTypeIds::DIAMOND, $this->getSavedTypeId(1, 64, 1));
	}

	public function testDragonEggDoesNotTeleportIntoMissingTerrain() : void{
		$this->setTerrain(0, 0);
		for($i = 0; $i < 200; ++$i){
			$this->setBlock(0, 70, 0, VanillaBlocks::DRAGON_EGG(), false);
			$block = $this->world->getBlockAt(0, 70, 0);
			self::assertInstanceOf(DragonEgg::class, $block);
			$block->teleport();
		}
		$eggs = 0;
		for($x = 0; $x < 16; ++$x){
			for($z = 0; $z < 16; ++$z){
				for($y = 60; $y < 80; ++$y){
					$eggs += $this->world->getBlockAt($x, $y, $z) instanceof DragonEgg ? 1 : 0;
				}
			}
		}
		self::assertGreaterThan(20, $eggs);
	}

	public function testTntExplosionLimit() : void{
		$limit = new \ReflectionProperty(World::class, "maxTntExplosionsPerTick");
		self::assertTrue($this->world->reserveTntExplosion());
		$limit->setValue($this->world, 3);
		(new \ReflectionProperty(World::class, "tntExplosionsThisTick"))->setValue($this->world, 0);
		$allowed = 0;
		for($i = 0; $i < 10; ++$i){
			$allowed += $this->world->reserveTntExplosion() ? 1 : 0;
		}
		self::assertSame(3, $allowed);
		$this->world->doTick(1);
		self::assertTrue($this->world->reserveTntExplosion());
	}
}
