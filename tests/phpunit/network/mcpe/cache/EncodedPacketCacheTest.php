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

use PHPUnit\Framework\TestCase;
use pmmp\encoding\ByteBufferReader;
use pmmp\encoding\ByteBufferWriter;
use pocketmine\event\EventPriority;
use pocketmine\event\HandlerListManager;
use pocketmine\event\RegisteredListener;
use pocketmine\event\server\DataPacketSendEvent;
use pocketmine\network\mcpe\NetworkSession;
use pocketmine\network\mcpe\PacketSender;
use pocketmine\network\mcpe\protocol\BiomeDefinitionListPacket;
use pocketmine\network\mcpe\protocol\ItemRegistryPacket;
use pocketmine\network\mcpe\protocol\ProtocolInfo;
use pocketmine\network\mcpe\protocol\serializer\ItemTypeDictionary;
use pocketmine\network\mcpe\protocol\serializer\PacketBatch;
use pocketmine\network\mcpe\protocol\TextPacket;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\network\mcpe\protocol\types\CacheableNbt;
use pocketmine\network\mcpe\protocol\types\ItemTypeEntry;
use pocketmine\plugin\Plugin;
use pocketmine\Server;
use pocketmine\timings\Timings;
use pocketmine\timings\TimingsHandler;
use pocketmine\utils\ObjectSet;
use function gc_collect_cycles;

final class CountingTextPacket extends TextPacket{
	public static int $encodes = 0;

	protected function encodePayload(ByteBufferWriter $out, int $protocolId) : void{
		++self::$encodes;
		parent::encodePayload($out, $protocolId);
	}
}

final class EncodedCacheRecordingSender implements PacketSender{
	/** @var list<string> */
	public array $sent = [];
	public function send(string $payload, bool $immediate, ?int $receiptId) : void{ $this->sent[] = $payload; }
	public function close(string $reason = "unknown reason") : void{}
}

final class EncodedPacketCacheTest extends TestCase{
	/** @var list<RegisteredListener> */
	private array $listeners = [];

	protected function setUp() : void{
		Timings::init();
		CountingTextPacket::$encodes = 0;
	}

	protected function tearDown() : void{
		foreach($this->listeners as $listener){
			HandlerListManager::global()->getListFor(DataPacketSendEvent::class)->unregister($listener);
		}
	}

	private static function packet(string $message) : CountingTextPacket{
		$packet = new CountingTextPacket();
		$packet->type = TextPacket::TYPE_RAW;
		$packet->message = $message;
		$packet->needsTranslation = false;
		return $packet;
	}

	private static function fresh(TextPacket $packet, int $protocolId) : string{
		$writer = new ByteBufferWriter();
		$packet->encode($writer, $protocolId);
		return $writer->getData();
	}

	public function testEncodesOncePerExactProtocol() : void{
		$packet = self::packet('static');
		$writer = new ByteBufferWriter();
		$protocols = [ProtocolInfo::PROTOCOL_1_26_50, ProtocolInfo::PROTOCOL_1_26_51, ProtocolInfo::PROTOCOL_1_21_90];
		foreach($protocols as $protocolId){
			$first = EncodedPacketCache::encode($writer, $protocolId, $packet);
			$second = EncodedPacketCache::encode($writer, $protocolId, $packet);
			self::assertSame($first, $second);
		}
		// 2192 and 2193 share a wire format but stay separate keys
		self::assertSame(3, CountingTextPacket::$encodes);

		foreach($protocols as $protocolId){
			self::assertSame(self::fresh(self::packet('static'), $protocolId), EncodedPacketCache::encode($writer, $protocolId, $packet), "protocol $protocolId");
		}
	}

	public function testDistinctObjectsDoNotShareEntries() : void{
		$writer = new ByteBufferWriter();
		$a = EncodedPacketCache::encode($writer, ProtocolInfo::CURRENT_PROTOCOL, self::packet('a'));
		$b = EncodedPacketCache::encode($writer, ProtocolInfo::CURRENT_PROTOCOL, self::packet('b'));
		self::assertNotSame($a, $b);
		self::assertSame(2, CountingTextPacket::$encodes);
	}

	public function testEntriesDieWithThePacket() : void{
		$property = new \ReflectionProperty(EncodedPacketCache::class, 'buffers');
		$writer = new ByteBufferWriter();
		$packet = self::packet('short lived');
		EncodedPacketCache::encode($writer, ProtocolInfo::CURRENT_PROTOCOL, $packet);
		/** @var \WeakMap<object, mixed> $map */
		$map = $property->getValue();
		$before = $map->count();
		unset($packet);
		gc_collect_cycles();
		self::assertSame($before - 1, $map->count());
	}

	public function testItemRegistryIsReusedPerDictionary() : void{
		$cache = (new \ReflectionClass(StaticPacketCache::class))->newInstanceWithoutConstructor();
		$entry = new ItemTypeEntry('minecraft:stick', 1, false, 0, new CacheableNbt(CompoundTag::create()));
		$dictionary = new ItemTypeDictionary([$entry]);
		$other = new ItemTypeDictionary([$entry]);

		$packet = $cache->getItemRegistry($dictionary);
		self::assertSame($packet, $cache->getItemRegistry($dictionary));
		self::assertNotSame($packet, $cache->getItemRegistry($other));
		self::assertSame([$entry], $packet->getEntries());
	}

	private function makeSession(EncodedCacheRecordingSender $sender) : NetworkSession{
		$server = $this->getMockBuilder(Server::class)->disableOriginalConstructor()->onlyMethods(['prepareBatch'])->getMock();
		$server->method('prepareBatch')->willReturnArgument(0);
		$session = (new \ReflectionClass(NetworkSession::class))->newInstanceWithoutConstructor();
		foreach([
			'server' => $server,
			'sender' => $sender,
			'transportPolicy' => null,
			'logger' => new \PrefixedLogger($this->createMock(\Logger::class), 'test'),
			'compressedQueue' => new \SplQueue(),
			'disposeHooks' => new ObjectSet(),
			'loggedIn' => true,
			'enableCompression' => false,
		] as $name => $value){
			(new \ReflectionProperty(NetworkSession::class, $name))->setValue($session, $value);
		}
		return $session;
	}

	/**
	 * @param \Closure(DataPacketSendEvent) : void $callback
	 */
	private function onSend(\Closure $callback) : void{
		$listener = new RegisteredListener($callback, EventPriority::NORMAL, $this->createMock(Plugin::class), false, new TimingsHandler('encoded cache send event'));
		$this->listeners[] = $listener;
		HandlerListManager::global()->getListFor(DataPacketSendEvent::class)->register($listener);
	}

	/**
	 * @return list<string>
	 */
	private static function sentMessages(EncodedCacheRecordingSender $sender, int $protocolId) : array{
		$out = [];
		foreach($sender->sent as $payload){
			foreach(PacketBatch::decodeRaw(new ByteBufferReader($payload)) as $buffer){
				$packet = new TextPacket();
				$packet->decode(new ByteBufferReader($buffer), $protocolId);
				$out[] = $packet->message;
			}
		}
		return $out;
	}

	private static function flush(NetworkSession $session) : void{
		(new \ReflectionMethod(NetworkSession::class, 'flushGamePacketQueue'))->invoke($session);
	}

	public function testStaticSendReusesBytesAcrossSessions() : void{
		$packet = self::packet('crafting');
		$senders = [];
		for($i = 0; $i < 3; ++$i){
			$sender = $senders[] = new EncodedCacheRecordingSender();
			$session = $this->makeSession($sender);
			self::assertTrue($session->sendStaticDataPacket($packet));
			self::flush($session);
		}
		self::assertSame(1, CountingTextPacket::$encodes);
		foreach($senders as $sender){
			self::assertSame(['crafting'], self::sentMessages($sender, ProtocolInfo::CURRENT_PROTOCOL));
		}
	}

	public function testPacketReplacedByEventIsEncodedFresh() : void{
		$packet = self::packet('original');
		$writer = new ByteBufferWriter();
		EncodedPacketCache::encode($writer, ProtocolInfo::CURRENT_PROTOCOL, $packet);
		$this->onSend(function(DataPacketSendEvent $event) : void{
			$event->setPackets([self::packet('replaced')]);
		});
		$sender = new EncodedCacheRecordingSender();
		$session = $this->makeSession($sender);
		self::assertTrue($session->sendStaticDataPacket($packet));
		self::flush($session);
		self::assertSame(['replaced'], self::sentMessages($sender, ProtocolInfo::CURRENT_PROTOCOL));
	}

	public function testReusedEventPacketIsNeverCached() : void{
		// plugins may keep one packet object and change it between sends
		$reused = self::packet('first');
		$this->onSend(function(DataPacketSendEvent $event) use ($reused) : void{
			$event->setPackets([$reused]);
		});
		$sender = new EncodedCacheRecordingSender();
		$session = $this->makeSession($sender);
		self::assertTrue($session->sendStaticDataPacket(self::packet('static')));
		$reused->message = 'second';
		self::assertTrue($session->sendStaticDataPacket(self::packet('static')));
		self::flush($session);
		self::assertSame(['first', 'second'], self::sentMessages($sender, ProtocolInfo::CURRENT_PROTOCOL));
	}

	public function testInPlaceChangeCannotLeakToOtherSessions() : void{
		$shared = self::packet('shared');
		$mutate = true;
		$this->onSend(function(DataPacketSendEvent $event) use (&$mutate) : void{
			if($mutate){
				$packet = $event->getPackets()[0];
				self::assertInstanceOf(CountingTextPacket::class, $packet);
				$packet->message = 'mutated';
				$mutate = false;
			}
		});
		$first = new EncodedCacheRecordingSender();
		$second = new EncodedCacheRecordingSender();
		$firstSession = $this->makeSession($first);
		$secondSession = $this->makeSession($second);
		self::assertTrue($firstSession->sendStaticDataPacket($shared));
		self::assertTrue($secondSession->sendStaticDataPacket($shared));
		self::flush($firstSession);
		self::flush($secondSession);
		self::assertSame('shared', $shared->message);
		self::assertSame(['shared'], self::sentMessages($first, ProtocolInfo::CURRENT_PROTOCOL));
		self::assertSame(['shared'], self::sentMessages($second, ProtocolInfo::CURRENT_PROTOCOL));
	}

	public function testSetPacketsAppliesChangesToEventCopy() : void{
		$shared = self::packet('shared');
		$this->onSend(function(DataPacketSendEvent $event) : void{
			$packet = $event->getPackets()[0];
			self::assertInstanceOf(CountingTextPacket::class, $packet);
			$packet->message = 'changed';
			$event->setPackets([$packet]);
		});
		$sender = new EncodedCacheRecordingSender();
		$session = $this->makeSession($sender);
		self::assertTrue($session->sendStaticDataPacket($shared));
		self::flush($session);
		self::assertSame('shared', $shared->message);
		self::assertSame(['changed'], self::sentMessages($sender, ProtocolInfo::CURRENT_PROTOCOL));
	}

	public function testNestedNbtCannotLeakFromItemRegistryEvent() : void{
		$root = CompoundTag::create()->setString('test', 'original');
		$entry = new ItemTypeEntry('minecraft:stick', 1, false, 0, new CacheableNbt($root));
		$shared = ItemRegistryPacket::create([$entry]);
		$this->onSend(function(DataPacketSendEvent $event) : void{
			$packet = $event->getPackets()[0];
			self::assertInstanceOf(ItemRegistryPacket::class, $packet);
			$packet->getEntries()[0]->getComponentNbt()->getRoot()->setString('test', 'changed');
		});
		$sender = new EncodedCacheRecordingSender();
		self::assertTrue($this->makeSession($sender)->sendStaticDataPacket($shared));
		self::assertSame('original', $root->getString('test'));
	}

	public function testLegacyBiomeCloneIsolatesNbt() : void{
		$root = CompoundTag::create()->setString('test', 'original');
		$shared = BiomeDefinitionListPacket::createLegacy(new CacheableNbt($root));
		$copy = clone $shared;
		$definitions = $copy->getLegacyDefinitions();
		self::assertNotNull($definitions);
		$definitions->getRoot()->setString('test', 'changed');
		self::assertSame('original', $root->getString('test'));
	}

	public function testCancelledEventSendsNothing() : void{
		$this->onSend(function(DataPacketSendEvent $event) : void{
			$event->cancel();
		});
		$sender = new EncodedCacheRecordingSender();
		$session = $this->makeSession($sender);
		self::assertFalse($session->sendStaticDataPacket(self::packet('cancelled')));
		self::flush($session);
		self::assertSame([], $sender->sent);
		self::assertSame(0, CountingTextPacket::$encodes);
	}
}
