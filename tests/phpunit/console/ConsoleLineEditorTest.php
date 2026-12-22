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

namespace pocketmine\console;

use PHPUnit\Framework\TestCase;
use function array_filter;
use function array_shift;
use function array_values;
use function base64_decode;
use function base64_encode;
use function count;
use function explode;
use function file_get_contents;
use function file_put_contents;
use function json_encode;
use function str_repeat;
use function substr;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;
use const JSON_THROW_ON_ERROR;

final class ConsoleLineEditorTest extends TestCase{
	/**
	 * @var string[][]
	 * @phpstan-var list<array{string, string}>
	 */
	private array $input = [];
	private string $screen = "";
	/** @var string[] */
	private array $sent = [];
	private string $historyFile;
	private int $columns = 80;

	protected function setUp() : void{
		$this->historyFile = (string) tempnam(sys_get_temp_dir(), "history");
	}

	protected function tearDown() : void{
		unlink($this->historyFile);
	}

	private function createEditor() : ConsoleLineEditor{
		$terminal = $this->createMock(ConsoleTerminal::class);
		$terminal->method("getColumns")->willReturnCallback(fn() => $this->columns);
		$terminal->method("write")->willReturnCallback(function(string $data) : void{ $this->screen .= $data; });
		$terminal->method("poll")->willReturnCallback(fn() => array_shift($this->input));
		return new ConsoleLineEditor($terminal, function(string $message) : bool{
			$this->sent[] = $message;
			return true;
		}, $this->historyFile, false);
	}

	private function type(ConsoleLineEditor $editor, string $keys) : void{
		$this->input[] = [$keys, ""];
		self::assertTrue($editor->tick());
	}

	/**
	 * @param string[] $candidates
	 */
	private function answer(ConsoleLineEditor $editor, int $start, array $candidates, ?string $usage = null) : void{
		$request = $this->getSent(ConsoleReaderChildProcessUtils::MESSAGE_COMPLETE);
		$id = explode(" ", $request[count($request) - 1])[0];
		$reply = $id . " " . base64_encode(json_encode([$start, $candidates, $usage], JSON_THROW_ON_ERROR)) . "\n";
		$this->input[] = ["", substr($reply, 0, 5)];
		$this->input[] = ["", substr($reply, 5)];
		self::assertTrue($editor->tick());
		self::assertTrue($editor->tick());
	}

	/**
	 * @return string[]
	 * @phpstan-return list<string>
	 */
	private function getSent(string $type) : array{
		$result = [];
		foreach(array_values(array_filter($this->sent, fn(string $message) => $message !== "" && $message[0] === $type)) as $message){
			$result[] = substr($message, 1);
		}
		return $result;
	}

	/**
	 * @return string[]
	 * @phpstan-return list<string>
	 */
	private function getCommands() : array{
		return $this->getSent(ConsoleReaderChildProcessUtils::MESSAGE_COMMAND);
	}

	private function getPrompt() : string{
		$prompts = $this->getSent(ConsoleReaderChildProcessUtils::MESSAGE_PROMPT);
		return (string) base64_decode($prompts[count($prompts) - 1], true);
	}

	public function testEditing() : void{
		$editor = $this->createEditor();
		$this->type($editor, "say hexlo");
		$this->type($editor, "\x1b[D\x1b[D\x7fl\x1b[F ñ€😀\r");
		$this->type($editor, "one two three\x17\x1b[1;5D\x0b\x01x\x1b[3~\r");
		$this->type($editor, "a\r\nb\n\n");
		self::assertSame(["say hello ñ€😀", "xne ", "a", "b"], $this->getCommands());
	}

	public function testSplitInput() : void{
		$editor = $this->createEditor();
		$this->type($editor, "ab\x1b[");
		$this->type($editor, "D\xe2\x82");
		$this->type($editor, "\xac\r");
		self::assertSame(["a€b"], $this->getCommands());
	}

	public function testHistory() : void{
		file_put_contents($this->historyFile, "first\nsecond\n");
		$editor = $this->createEditor();
		$this->type($editor, "draft\x1b[A\x1b[A\x1b[A\r");
		$this->type($editor, "draft\x1b[A\x1b[B!\r");
		$this->type($editor, "draft!\r");
		self::assertSame(["first", "draft!", "draft!"], $this->getCommands());
		self::assertSame("first\nsecond\nfirst\ndraft!\n", file_get_contents($this->historyFile));
	}

	public function testCompletion() : void{
		$editor = $this->createEditor();
		$this->type($editor, "ga");
		$this->answer($editor, 0, ["gamemode", "gamerule"]);
		self::assertSame("> gamemode\r\x1b[4C", $this->getPrompt());
		$this->type($editor, "\t");
		self::assertSame("> gamemode\r\x1b[6C", $this->getPrompt());
		$this->answer($editor, 0, ["gamemode", "gamerule"]);
		$this->screen = "";
		$this->type($editor, "\t\t");
		self::assertStringContainsString("gamemode  gamerule\r\n", $this->screen);
		$this->type($editor, "m\t");
		$this->answer($editor, 0, ["gamemode"]);
		$this->answer($editor, 9, [], "<mode> [player]");
		self::assertSame("> gamemode <mode> [player]\r\x1b[11C", $this->getPrompt());
		$this->type($editor, "\r");
		self::assertSame(["gamemode "], $this->getCommands());
	}

	public function testOutdatedCompletionIsIgnored() : void{
		$editor = $this->createEditor();
		$this->type($editor, "s");
		$request = $this->getSent(ConsoleReaderChildProcessUtils::MESSAGE_COMPLETE);
		$this->type($editor, "t\t");
		$this->input[] = ["", explode(" ", $request[0])[0] . " " . base64_encode(json_encode([0, ["say"], null], JSON_THROW_ON_ERROR)) . "\nnot a reply\n"];
		self::assertTrue($editor->tick());
		$this->type($editor, "\r");
		self::assertSame(["st"], $this->getCommands());
	}

	public function testLongLineIsScrolled() : void{
		$this->columns = 20;
		$editor = $this->createEditor();
		$this->type($editor, str_repeat("a", 30) . "bcd");
		self::assertSame("> " . str_repeat("a", 14) . "bcd\r\x1b[19C", $this->getPrompt());
		$this->type($editor, "\x01");
		self::assertSame("> " . str_repeat("a", 17) . "\r\x1b[2C", $this->getPrompt());
	}

	public function testManyCandidates() : void{
		$candidates = [];
		for($i = 100; $i < 300; ++$i){
			$candidates[] = "x$i";
		}
		$editor = $this->createEditor();
		$this->type($editor, "x");
		$this->answer($editor, 0, $candidates);
		$this->screen = "";
		$this->type($editor, "\t\t");
		self::assertStringContainsString("x199\r\n... +100\r\n", $this->screen);
		self::assertStringNotContainsString("x200", $this->screen);
	}

	public function testStopsWhenServerOrTerminalIsGone() : void{
		self::assertFalse($this->createEditor()->tick());
		$terminal = $this->createMock(ConsoleTerminal::class);
		$terminal->method("getColumns")->willReturn(80);
		$terminal->method("poll")->willReturn(["", ""]);
		$terminal->expects(self::once())->method("restore");
		(new ConsoleLineEditor($terminal, static fn(string $message) => false, null, false))->run();
	}
}
