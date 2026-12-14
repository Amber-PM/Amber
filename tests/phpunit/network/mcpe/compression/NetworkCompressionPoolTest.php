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

namespace pocketmine\network\mcpe\compression;

use PHPUnit\Framework\TestCase;
use pocketmine\network\mcpe\protocol\ProtocolInfo;
use pocketmine\network\mcpe\protocol\types\CompressionAlgorithm;
use pocketmine\scheduler\AsyncPool;
use pocketmine\Server;
use pocketmine\snooze\SleeperHandler;
use pocketmine\thread\ThreadSafeClassLoader;
use pocketmine\timings\Timings;
use pocketmine\utils\MainLogger;
use function chr;
use function define;
use function dirname;
use function microtime;
use function ord;
use function str_repeat;
use function substr;
use function usleep;

final class NetworkCompressionPoolTest extends TestCase{
	private const ASYNC_THRESHOLD = 10_000;

	protected function setUp() : void{
		Timings::init();
	}

	private function makeServer(AsyncPool $shared, AsyncPool $compression, bool $async = true) : Server{
		$server = (new \ReflectionClass(Server::class))->newInstanceWithoutConstructor();
		foreach([
			'asyncPool' => $shared,
			'networkCompressionPool' => $compression,
			'networkCompressionAsync' => $async,
			'networkCompressionAsyncThreshold' => self::ASYNC_THRESHOLD,
		] as $name => $value){
			(new \ReflectionProperty(Server::class, $name))->setValue($server, $value);
		}
		return $server;
	}

	public function testLargeBatchesGoToTheCompressionPool() : void{
		$shared = $this->createMock(AsyncPool::class);
		$shared->expects(self::never())->method('submitTask');
		$compression = $this->createMock(AsyncPool::class);
		$compression->expects(self::once())->method('submitTask')->with(self::isInstanceOf(CompressBatchTask::class));

		$result = $this->makeServer($shared, $compression)->prepareBatch(str_repeat('x', self::ASYNC_THRESHOLD), ProtocolInfo::CURRENT_PROTOCOL, ZlibCompressor::getInstance());
		self::assertInstanceOf(CompressBatchPromise::class, $result);
	}

	public function testForcedAsyncStillUsesTheCompressionPoolWhenAsyncIsOff() : void{
		$shared = $this->createMock(AsyncPool::class);
		$shared->expects(self::never())->method('submitTask');
		$compression = $this->createMock(AsyncPool::class);
		$compression->expects(self::once())->method('submitTask');

		$server = $this->makeServer($shared, $compression, async: false);
		self::assertIsString($server->prepareBatch(str_repeat('x', self::ASYNC_THRESHOLD), ProtocolInfo::CURRENT_PROTOCOL, ZlibCompressor::getInstance()));
		self::assertInstanceOf(CompressBatchPromise::class, $server->prepareBatch(str_repeat('x', self::ASYNC_THRESHOLD), ProtocolInfo::CURRENT_PROTOCOL, ZlibCompressor::getInstance(), sync: false));
	}

	public function testSmallBatchesStayOnTheMainThread() : void{
		$shared = $this->createMock(AsyncPool::class);
		$shared->expects(self::never())->method('submitTask');
		$compression = $this->createMock(AsyncPool::class);
		$compression->expects(self::never())->method('submitTask');

		$compressor = ZlibCompressor::getInstance();
		$payload = str_repeat('y', self::ASYNC_THRESHOLD - 1);
		$result = $this->makeServer($shared, $compression)->prepareBatch($payload, ProtocolInfo::CURRENT_PROTOCOL, $compressor);
		self::assertIsString($result);
		self::assertSame($compressor->getNetworkId(), ord($result[0]));
		self::assertSame($payload, $compressor->decompress(substr($result, 1)));
	}

	public function testWorkerOutputMatchesMainThreadOutput() : void{
		if(!defined('pocketmine\\COMPOSER_AUTOLOADER_PATH')){
			define('pocketmine\\COMPOSER_AUTOLOADER_PATH', dirname(__DIR__, 5) . '/vendor/autoload.php');
		}
		$sleeper = new SleeperHandler();
		$pool = new AsyncPool(1, 256, new ThreadSafeClassLoader(), new MainLogger(null, false, 'test', new \DateTimeZone('UTC')), $sleeper);
		try{
			$compressor = ZlibCompressor::getInstance();
			$payload = str_repeat('amber compression pool ', 1000);
			$promise = new CompressBatchPromise();
			$pool->submitTask(new CompressBatchTask($payload, $promise, $compressor, ProtocolInfo::CURRENT_PROTOCOL));
			$deadline = microtime(true) + 10;
			while(!$promise->hasResult() && microtime(true) < $deadline){
				usleep(1000);
				$pool->collectTasks();
			}
			self::assertTrue($promise->hasResult());
			$result = $promise->getResult();
			self::assertSame(chr($compressor->getNetworkId()), $result[0]);
			self::assertSame($payload, $compressor->decompress(substr($result, 1)));
		}finally{
			$pool->shutdown();
		}
	}

	public function testBelowCompressionThresholdIsSentUncompressed() : void{
		$shared = $this->createMock(AsyncPool::class);
		$compression = $this->createMock(AsyncPool::class);
		$compression->expects(self::never())->method('submitTask');
		$result = $this->makeServer($shared, $compression)->prepareBatch('tiny', ProtocolInfo::CURRENT_PROTOCOL, ZlibCompressor::getInstance(), sync: false);
		self::assertSame(chr(CompressionAlgorithm::NONE) . 'tiny', $result);
	}
}
