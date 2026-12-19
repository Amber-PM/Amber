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

namespace pocketmine\network\mcpe;

use PHPUnit\Framework\TestCase;
use pmmp\encoding\ByteBufferReader;
use pocketmine\network\mcpe\compression\CompressBatchPromise;
use pocketmine\network\mcpe\compression\Compressor;
use pocketmine\network\mcpe\protocol\serializer\PacketBatch;
use pocketmine\network\mcpe\protocol\TextPacket;
use pocketmine\Server;
use pocketmine\timings\Timings;
use pocketmine\utils\ObjectSet;
use function array_shift;
use function spl_object_id;

final class OrderingRecordingSender implements PacketSender{
	/** @var list<array{string, bool}> */
	public array $sent = [];
	public function send(string $payload, bool $immediate, ?int $receiptId) : void{ $this->sent[] = [$payload, $immediate]; }
	public function close(string $reason = "unknown reason") : void{}
}

// guards the per session send order during async compression
final class SendOrderingTest extends TestCase{
	/** @var list<CompressBatchPromise|null> */
	private array $plannedBatches = [];
	/** @var array<int, string> */
	private array $plannedBuffers = [];
	private OrderingRecordingSender $sender;
	private NetworkSession $session;

	protected function setUp() : void{
		Timings::init();
		$this->sender = new OrderingRecordingSender();
		$server = $this->getMockBuilder(Server::class)->disableOriginalConstructor()->onlyMethods(['prepareBatch'])->getMock();
		// null in the plan means compress synchronously, the batch is passed through
		$server->method('prepareBatch')->willReturnCallback(function(string $buffer) : CompressBatchPromise|string{
			$planned = array_shift($this->plannedBatches);
			if($planned === null){
				return $buffer;
			}
			$this->plannedBuffers[spl_object_id($planned)] = $buffer;
			return $planned;
		});
		$session = (new \ReflectionClass(NetworkSession::class))->newInstanceWithoutConstructor();
		foreach([
			'server' => $server,
			'sender' => $this->sender,
			'transportPolicy' => null,
			'logger' => new \PrefixedLogger($this->createMock(\Logger::class), 'test'),
			'compressedQueue' => new \SplQueue(),
			'disposeHooks' => new ObjectSet(),
			'loggedIn' => true,
			'enableCompression' => true,
			'compressor' => $this->createMock(Compressor::class),
		] as $name => $value){
			(new \ReflectionProperty(NetworkSession::class, $name))->setValue($session, $value);
		}
		$this->session = $session;
	}

	private static function text(string $message) : TextPacket{
		return TextPacket::raw($message);
	}

	private function pending() : CompressBatchPromise{
		$promise = new CompressBatchPromise();
		$this->plannedBatches[] = $promise;
		return $promise;
	}

	private function complete(CompressBatchPromise $promise) : void{
		$promise->resolve($this->plannedBuffers[spl_object_id($promise)]);
	}

	private function sync() : void{
		$this->plannedBatches[] = null;
	}

	private function flushTick() : void{
		(new \ReflectionMethod(NetworkSession::class, 'flushGamePacketQueue'))->invoke($this->session);
	}

	/**
	 * @return list<string>
	 */
	private function sentMessages() : array{
		$out = [];
		foreach($this->sender->sent as [$payload]){
			foreach(PacketBatch::decodeRaw(new ByteBufferReader($payload)) as $buffer){
				$packet = new TextPacket();
				$packet->decode(new ByteBufferReader($buffer), $this->session->getProtocolId());
				$out[] = $packet->message;
			}
		}
		return $out;
	}

	public function testImmediateSendWaitsBehindPendingAsyncBatch() : void{
		$slow = $this->pending();
		$this->session->sendDataPacket(self::text('bulk'));
		$this->flushTick();

		$this->sync();
		$this->session->sendDataPacket(self::text('hit'), true);
		self::assertSame([], $this->sender->sent, 'nothing may overtake the pending batch');

		$this->complete($slow);
		self::assertSame(['bulk', 'hit'], $this->sentMessages());
	}

	public function testOutOfOrderResolutionKeepsSubmitOrder() : void{
		$first = $this->pending();
		$this->session->sendDataPacket(self::text('a'));
		$this->flushTick();
		$second = $this->pending();
		$this->session->sendDataPacket(self::text('b'));
		$this->flushTick();
		$this->sync();
		$this->session->sendDataPacket(self::text('c'));
		$this->flushTick();

		$this->complete($second);
		self::assertSame([], $this->sender->sent);
		$this->complete($first);
		self::assertSame(['a', 'b', 'c'], $this->sentMessages());
	}

	public function testImmediateSendFlushesEarlierBufferedPacketsFirst() : void{
		$this->sync();
		$this->session->sendDataPacket(self::text('move'));
		$this->session->sendDataPacket(self::text('motion'), true);
		self::assertCount(1, $this->sender->sent, 'buffered and immediate packets share one batch');
		self::assertSame(['move', 'motion'], $this->sentMessages());
		self::assertTrue($this->sender->sent[0][1]);
	}

	public function testTickFlushIsMarkedForNetworkFlush() : void{
		$this->sync();
		$this->session->sendDataPacket(self::text('x'));
		self::assertSame([], $this->sender->sent, 'non immediate packets wait for the tick flush');
		$this->flushTick();
		self::assertSame(['x'], $this->sentMessages());
		self::assertTrue($this->sender->sent[0][1]);
	}
}
