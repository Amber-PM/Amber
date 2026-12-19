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

namespace pocketmine\event;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use pocketmine\event\fixtures\TestAttributedListener;
use pocketmine\event\fixtures\TestCancellableEvent;
use pocketmine\event\fixtures\TestConcreteEvent;
use pocketmine\plugin\Plugin;
use pocketmine\plugin\PluginException;
use pocketmine\plugin\PluginManager;
use pocketmine\Server;
use function array_map;
use function count;

final class EventHandlerAttributeTest extends TestCase{

	private Plugin $plugin;
	private PluginManager $pluginManager;

	protected function setUp() : void{
		HandlerListManager::global()->unregisterAll();

		$this->plugin = self::createStub(Plugin::class);
		$this->plugin->method('isEnabled')->willReturn(true);
		$this->pluginManager = new PluginManager($this->createMock(Server::class), null);
	}

	public static function tearDownAfterClass() : void{
		HandlerListManager::global()->unregisterAll();
	}

	private function register(Listener $listener) : void{
		$this->pluginManager->registerEvents($listener, $this->plugin);
	}

	/**
	 * @return int[]
	 */
	private static function countHandlers(string ...$events) : array{
		return array_map(static fn(string $event) : int => count(HandlerListManager::global()->getListFor($event)->getListenerList()), $events);
	}

	public function testAttributeSetsThePriority() : void{
		$calls = [];
		$this->register(new class($calls) implements Listener{
			/** @param string[] $calls */
			public function __construct(private array &$calls){}

			#[EventHandler(priority: EventPriority::HIGHEST)]
			public function last(TestConcreteEvent $event) : void{ $this->calls[] = "highest"; }

			#[EventHandler(priority: EventPriority::LOWEST)]
			public function first(TestConcreteEvent $event) : void{ $this->calls[] = "lowest"; }

			#[EventHandler]
			public function middle(TestConcreteEvent $event) : void{ $this->calls[] = "normal"; }
		});

		(new TestConcreteEvent())->call();

		self::assertSame(["lowest", "normal", "highest"], $calls);
	}

	public function testAttributeDefaultsMatchTheUntaggedDefaults() : void{
		$calls = [];
		$this->register(new class($calls) implements Listener{
			/** @param string[] $calls */
			public function __construct(private array &$calls){}

			#[EventHandler]
			public function attributed(TestCancellableEvent $event) : void{ $this->calls[] = "attributed"; }

			public function untagged(TestCancellableEvent $event) : void{ $this->calls[] = "untagged"; }
		});

		$cancelFirst = new class implements Listener{
			#[EventHandler(priority: EventPriority::LOWEST)]
			public function cancel(TestCancellableEvent $event) : void{ $event->cancel(); }
		};
		$this->register($cancelFirst);

		$event = new TestCancellableEvent();
		$event->call();

		self::assertSame([], $calls, "A handler with the attribute defaults must skip cancelled events like an untagged one");
	}

	public function testHandleCancelledFromTheAttribute() : void{
		$calls = [];
		$this->register(new class($calls) implements Listener{
			/** @param string[] $calls */
			public function __construct(private array &$calls){}

			#[EventHandler(priority: EventPriority::LOWEST)]
			public function cancel(TestCancellableEvent $event) : void{ $event->cancel(); }

			#[EventHandler(handleCancelled: true)]
			public function sees(TestCancellableEvent $event) : void{ $this->calls[] = "sees"; }

			#[EventHandler(handleCancelled: false)]
			public function skips(TestCancellableEvent $event) : void{ $this->calls[] = "skips"; }
		});

		(new TestCancellableEvent())->call();

		self::assertSame(["sees"], $calls);
	}

	public function testPhpDocTagsStillWork() : void{
		$calls = [];
		$this->register(new class($calls) implements Listener{
			/** @param string[] $calls */
			public function __construct(private array &$calls){}

			/** @priority LOWEST */
			public function cancel(TestCancellableEvent $event) : void{ $event->cancel(); }

			/**
			 * @handleCancelled
			 * @priority HIGH
			 */
			public function tagged(TestCancellableEvent $event) : void{ $this->calls[] = "tagged"; }

			public function plain(TestCancellableEvent $event) : void{ $this->calls[] = "plain"; }
		});

		(new TestCancellableEvent())->call();

		self::assertSame(["tagged"], $calls);
	}

	public function testAttributedAndTaggedHandlersShareOnePriorityOrder() : void{
		$calls = [];
		$this->register(new class($calls) implements Listener{
			/** @param string[] $calls */
			public function __construct(private array &$calls){}

			#[EventHandler(priority: EventPriority::HIGH)]
			public function attributed(TestConcreteEvent $event) : void{ $this->calls[] = "attribute high"; }

			/** @priority LOW */
			public function tagged(TestConcreteEvent $event) : void{ $this->calls[] = "tag low"; }
		});

		(new TestConcreteEvent())->call();

		self::assertSame(["tag low", "attribute high"], $calls);
	}

	public function testNotHandlerAttributeAndTag() : void{
		$calls = [];
		$this->register(new class($calls) implements Listener{
			/** @param string[] $calls */
			public function __construct(private array &$calls){}

			public function handler(TestConcreteEvent $event) : void{ $this->calls[] = "handler"; }

			#[NotHandler]
			public function byAttribute(TestConcreteEvent $event) : void{ $this->calls[] = "attribute"; }

			/** @notHandler */
			public function byTag(TestConcreteEvent $event) : void{ $this->calls[] = "tag"; }
		});

		(new TestConcreteEvent())->call();

		self::assertSame(["handler"], $calls);
	}

	public function testAttributeIsInheritedWithTheMethod() : void{
		$child = new class extends TestAttributedListener{};
		$this->register($child);

		(new TestConcreteEvent())->call();

		self::assertSame(1, $child->calls);
	}

	public function testOtherMethodsAndNonEventParametersAreStillIgnored() : void{
		$listener = new class implements Listener{
			public int $calls = 0;

			public function noParameters() : void{ ++$this->calls; }

			public function notAnEvent(string $value) : void{ ++$this->calls; }

			public function twoParameters(TestConcreteEvent $event, int $extra) : void{ ++$this->calls; }

			public static function staticMethod(TestConcreteEvent $event) : void{}

			protected function protectedMethod(TestConcreteEvent $event) : void{ ++$this->calls; }

			private function privateMethod(TestConcreteEvent $event) : void{ ++$this->calls; }
		};
		$this->register($listener);

		(new TestConcreteEvent())->call();

		self::assertSame(0, $listener->calls);
		self::assertSame([0], self::countHandlers(TestConcreteEvent::class));
	}

	/**
	 * @return iterable<string, array{Listener, string}>
	 */
	public static function invalidListenerProvider() : iterable{
		yield "attribute and @priority" => [new class implements Listener{
			/** @priority HIGH */
			#[EventHandler]
			public function handler(TestConcreteEvent $event) : void{}
		}, "both #[" . EventHandler::class . "] and @priority"];

		yield "attribute and @handleCancelled" => [new class implements Listener{
			/** @handleCancelled */
			#[EventHandler]
			public function handler(TestCancellableEvent $event) : void{}
		}, "both #[" . EventHandler::class . "] and @handleCancelled"];

		yield "attribute and @notHandler" => [new class implements Listener{
			/** @notHandler */
			#[EventHandler]
			public function handler(TestConcreteEvent $event) : void{}
		}, "can't be both"];

		yield "attribute and NotHandler" => [new class implements Listener{
			#[EventHandler]
			#[NotHandler]
			public function handler(TestConcreteEvent $event) : void{}
		}, "can't be both"];

		yield "handleCancelled on a non-cancellable event" => [new class implements Listener{
			#[EventHandler(handleCancelled: true)]
			public function handler(TestConcreteEvent $event) : void{}
		}, "non-cancellable"];

		yield "unknown priority" => [new class implements Listener{
			#[EventHandler(priority: 99)]
			public function handler(TestConcreteEvent $event) : void{}
		}, "Unknown event priority 99"];

		yield "priority of the wrong type" => [new class implements Listener{
			#[EventHandler(priority: "high")]
			public function handler(TestConcreteEvent $event) : void{}
		}, "invalid #[" . EventHandler::class . "]"];

		yield "misspelled argument" => [new class implements Listener{
			#[EventHandler(prioirty: EventPriority::HIGH)]
			public function handler(TestConcreteEvent $event) : void{}
		}, "prioirty"];

		yield "repeated attribute" => [new class implements Listener{
			#[EventHandler]
			#[EventHandler(priority: EventPriority::HIGH)]
			public function handler(TestConcreteEvent $event) : void{}
		}, "must not be repeated"];

		yield "no parameter" => [new class implements Listener{
			#[EventHandler]
			public function handler() : void{}
		}, "is not an event handler"];

		yield "parameter that is not an event" => [new class implements Listener{
			#[EventHandler]
			public function handler(string $value) : void{}
		}, "is not an event handler"];

		yield "two parameters" => [new class implements Listener{
			#[EventHandler]
			public function handler(TestConcreteEvent $event, int $extra) : void{}
		}, "is not an event handler"];

		yield "static method" => [new class implements Listener{
			#[EventHandler]
			public static function handler(TestConcreteEvent $event) : void{}
		}, "is not an event handler"];

		yield "protected method" => [new class implements Listener{
			#[EventHandler]
			protected function handler(TestConcreteEvent $event) : void{}
		}, "is not public"];

		yield "private method" => [new class implements Listener{
			#[EventHandler]
			private function handler(TestConcreteEvent $event) : void{}
		}, "is not public"];
	}

	#[DataProvider('invalidListenerProvider')]
	public function testInvalidHandlersAreRejected(Listener $listener, string $expectedMessage) : void{
		try{
			$this->register($listener);
			self::fail("Expected a PluginException");
		}catch(PluginException $e){
			self::assertStringContainsString($expectedMessage, $e->getMessage());
		}
	}

	public function testAnInvalidHandlerRegistersNoneOfTheListener() : void{
		$calls = 0;
		$listener = new class($calls) implements Listener{
			public function __construct(private int &$calls){}

			public function valid(TestConcreteEvent $event) : void{ ++$this->calls; }

			#[EventHandler(priority: 99)]
			public function invalid(TestCancellableEvent $event) : void{ ++$this->calls; }
		};

		try{
			$this->register($listener);
			self::fail("Expected a PluginException");
		}catch(PluginException){
			//expected
		}

		(new TestConcreteEvent())->call();
		(new TestCancellableEvent())->call();

		self::assertSame(0, $calls);
		self::assertSame([0, 0], self::countHandlers(TestConcreteEvent::class, TestCancellableEvent::class));
	}

	public function testPriorityMustBeOneOfTheKnownConstants() : void{
		foreach(EventPriority::ALL as $priority){
			self::assertSame($priority, (new EventHandler($priority))->priority);
		}
		foreach([-1, 6, 100, PHP_INT_MAX] as $invalid){
			try{
				new EventHandler($invalid);
				self::fail("Priority $invalid must be rejected");
			}catch(\InvalidArgumentException){
				//expected
			}
		}
	}
}
