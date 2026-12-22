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

use function array_map;
use function array_merge;
use function array_pop;
use function array_slice;
use function array_sum;
use function base64_decode;
use function base64_encode;
use function count;
use function explode;
use function file;
use function file_put_contents;
use function implode;
use function intdiv;
use function is_array;
use function is_file;
use function is_int;
use function is_string;
use function json_decode;
use function max;
use function mb_check_encoding;
use function mb_str_split;
use function mb_strimwidth;
use function mb_strlen;
use function mb_strtolower;
use function mb_strwidth;
use function mb_substr;
use function microtime;
use function min;
use function ord;
use function str_repeat;
use function str_starts_with;
use function strlen;
use function substr;
use function trim;
use const FILE_APPEND;
use const FILE_IGNORE_NEW_LINES;
use const FILE_SKIP_EMPTY_LINES;

/**
 * Edits the line typed in the console, with history, tab completion and hints. Runs in the console reader process, which
 * asks the server for completions. Based on the one from Altay.
 *
 * @internal
 */
final class ConsoleLineEditor{
	private const PROMPT = "> ";
	private const PROMPT_WIDTH = 2;
	private const HISTORY_LIMIT = 500;
	private const MAX_LISTED_CANDIDATES = 100;
	private const KEEPALIVE_INTERVAL = 1.0;

	private const COLOR_COMMAND = "\x1b[36m";
	private const COLOR_HINT = "\x1b[90m";
	private const COLOR_RESET = "\x1b[0m";

	private const CTRL_A = 0x01;
	private const CTRL_B = 0x02;
	private const CTRL_D = 0x04;
	private const CTRL_E = 0x05;
	private const CTRL_F = 0x06;
	private const BACKSPACE = 0x08;
	private const TAB = 0x09;
	private const LINE_FEED = 0x0a;
	private const CTRL_K = 0x0b;
	private const CTRL_L = 0x0c;
	private const CARRIAGE_RETURN = 0x0d;
	private const CTRL_U = 0x15;
	private const CTRL_W = 0x17;
	private const ESCAPE = 0x1b;
	private const DELETE = 0x7f;

	private string $pendingInput = "";
	private string $pendingReply = "";
	private bool $skipNextLineFeed = false;

	/**
	 * @var string[]
	 * @phpstan-var list<string>
	 */
	private array $chars = [];
	private int $cursor = 0;
	private int $scroll = 0;
	private int $columns;

	/**
	 * @var string[]
	 * @phpstan-var list<string>
	 */
	private array $history = [];
	private int $historyIndex = 0;
	/**
	 * @var string[]
	 * @phpstan-var list<string>
	 */
	private array $historyDraft = [];

	private int $requestId = 0;
	private ?string $requestedText = null;
	/** @phpstan-var array{int, list<string>, ?string}|null */
	private ?array $completion = null;
	/** null if no tab is waiting for a completion, otherwise whether the key before it was also a tab */
	private ?bool $pendingTab = null;
	private bool $lastKeyWasTab = false;

	private string $lastSentPrompt = "";
	private float $lastSendTime = 0;
	private bool $serverConnected = true;

	/**
	 * @param \Closure $send sends a message to the server, returning false if it is gone
	 * @phpstan-param \Closure(string) : bool $send
	 */
	public function __construct(
		private ConsoleTerminal $terminal,
		private \Closure $send,
		private ?string $historyFile,
		private bool $colors
	){
		$this->loadHistory();
		$this->historyIndex = count($this->history);
		$this->columns = $terminal->getColumns();
	}

	/**
	 * Runs until the server or the terminal goes away.
	 */
	public function run() : void{
		$this->terminal->enterRawMode();
		try{
			$this->draw();
			$this->requestCompletion();
			while($this->tick());
			$this->terminal->write("\r\x1b[2K");
		}finally{
			$this->terminal->restore();
		}
	}

	/**
	 * Returns false if the server or the terminal is gone.
	 */
	public function tick() : bool{
		$received = $this->terminal->poll();
		if($received === null){
			return false;
		}
		[$keys, $data] = $received;

		$columns = $this->terminal->getColumns();
		if($columns !== $this->columns){
			$this->columns = $columns;
			$this->draw();
		}
		if($keys !== ""){
			$this->handleInput($keys);
		}
		if($data !== ""){
			$lines = explode("\n", $this->pendingReply . $data);
			$this->pendingReply = array_pop($lines);
			foreach($lines as $line){
				$this->handleReply($line);
			}
		}
		if(microtime(true) - $this->lastSendTime >= self::KEEPALIVE_INTERVAL){
			$this->send("");
		}
		return $this->serverConnected;
	}
	private function handleInput(string $data) : void{
		$this->pendingTab = null;
		$buffer = $this->pendingInput . $data;
		$length = strlen($buffer);
		$offset = 0;
		while($offset < $length){
			$byte = ord($buffer[$offset]);
			if($byte !== self::TAB){
				$this->pendingTab = null;
			}

			if($byte === self::ESCAPE){
				$sequenceLength = self::getEscapeSequenceLength($buffer, $offset);
				if($sequenceLength === 0){
					break;
				}
				$this->handleEscapeSequence(substr($buffer, $offset, $sequenceLength));
				$offset += $sequenceLength;
				continue;
			}

			if($byte < 0x20 || $byte === self::DELETE){
				$this->handleControlKey($byte);
				$offset++;
				continue;
			}

			$charLength = $byte >= 0xf0 ? 4 : ($byte >= 0xe0 ? 3 : ($byte >= 0xc0 ? 2 : 1));
			if($offset + $charLength > $length){
				break;
			}
			$char = substr($buffer, $offset, $charLength);
			$offset += $charLength;
			$this->lastKeyWasTab = false;
			$this->skipNextLineFeed = false;
			if(mb_check_encoding($char, 'UTF-8')){
				$this->insert([$char]);
			}
		}
		$this->pendingInput = substr($buffer, $offset);

		$this->draw();
		$this->requestCompletion();
	}

	/**
	 * Returns the length of the escape sequence starting at the given offset, or 0 if it's cut off and we need to wait
	 * for more input.
	 */
	private static function getEscapeSequenceLength(string $buffer, int $offset) : int{
		$length = strlen($buffer);
		if($offset + 1 >= $length){
			return 1;
		}
		$next = $buffer[$offset + 1];
		if($next !== "[" && $next !== "O"){
			return 2;
		}
		for($i = $offset + 2; $i < $length && $i < $offset + 16; $i++){
			$byte = ord($buffer[$i]);
			if($byte >= 0x40 && $byte <= 0x7e){
				return $i - $offset + 1;
			}
		}
		return $length - $offset >= 16 ? $length - $offset : 0;
	}

	private function handleEscapeSequence(string $sequence) : void{
		$this->lastKeyWasTab = false;
		$this->skipNextLineFeed = false;
		match($sequence){
			"\x1b[A", "\x1bOA" => $this->historyPrevious(),
			"\x1b[B", "\x1bOB" => $this->historyNext(),
			"\x1b[C", "\x1bOC" => $this->cursor = min(count($this->chars), $this->cursor + 1),
			"\x1b[D", "\x1bOD" => $this->cursor = max(0, $this->cursor - 1),
			"\x1b[H", "\x1bOH", "\x1b[1~", "\x1b[7~" => $this->cursor = 0,
			"\x1b[F", "\x1bOF", "\x1b[4~", "\x1b[8~" => $this->cursor = count($this->chars),
			"\x1b[3~" => $this->deleteRange($this->cursor, $this->cursor + 1),
			"\x1b[1;5C", "\x1b[1;3C", "\x1bf" => $this->cursor = $this->findWordEnd(),
			"\x1b[1;5D", "\x1b[1;3D", "\x1bb" => $this->cursor = $this->findWordStart(),
			default => null
		};
	}

	private function handleControlKey(int $byte) : void{
		$wasTab = $this->lastKeyWasTab;
		$this->lastKeyWasTab = false;
		if($byte !== self::LINE_FEED){
			$this->skipNextLineFeed = false;
		}
		match($byte){
			self::CTRL_A => $this->cursor = 0,
			self::CTRL_B => $this->cursor = max(0, $this->cursor - 1),
			self::CTRL_D => $this->deleteRange($this->cursor, $this->cursor + 1),
			self::CTRL_E => $this->cursor = count($this->chars),
			self::CTRL_F => $this->cursor = min(count($this->chars), $this->cursor + 1),
			self::BACKSPACE, self::DELETE => $this->deleteRange($this->cursor - 1, $this->cursor),
			self::TAB => $this->tab($wasTab),
			self::LINE_FEED, self::CARRIAGE_RETURN => $this->enter($byte),
			self::CTRL_K => $this->deleteRange($this->cursor, count($this->chars)),
			self::CTRL_L => $this->terminal->write("\x1b[H\x1b[2J"),
			self::CTRL_U => $this->deleteRange(0, $this->cursor),
			self::CTRL_W => $this->deleteRange($this->findWordStart(), $this->cursor),
			default => null
		};
	}

	/**
	 * @param string[] $chars
	 */
	private function insert(array $chars) : void{
		$this->chars = array_merge(array_slice($this->chars, 0, $this->cursor), $chars, array_slice($this->chars, $this->cursor));
		$this->cursor += count($chars);
	}

	private function deleteRange(int $start, int $end) : void{
		$start = max(0, $start);
		$end = min(count($this->chars), $end);
		if($start >= $end){
			return;
		}
		$this->chars = array_merge(array_slice($this->chars, 0, $start), array_slice($this->chars, $end));
		$this->cursor = $start;
	}

	private function findWordStart() : int{
		$i = $this->cursor;
		while($i > 0 && $this->chars[$i - 1] === " "){
			$i--;
		}
		while($i > 0 && $this->chars[$i - 1] !== " "){
			$i--;
		}
		return $i;
	}

	private function findWordEnd() : int{
		$i = $this->cursor;
		$count = count($this->chars);
		while($i < $count && $this->chars[$i] === " "){
			$i++;
		}
		while($i < $count && $this->chars[$i] !== " "){
			$i++;
		}
		return $i;
	}

	private function enter(int $byte) : void{
		if($byte === self::LINE_FEED && $this->skipNextLineFeed){
			$this->skipNextLineFeed = false;
			return;
		}
		$this->skipNextLineFeed = $byte === self::CARRIAGE_RETURN;

		$line = implode("", $this->chars);
		$this->terminal->write("\r\x1b[2K" . self::PROMPT . $this->highlight($this->chars) . "\r\n");

		$this->chars = [];
		$this->cursor = 0;
		$this->scroll = 0;
		$this->historyDraft = [];
		$this->pendingTab = null;

		if(trim($line) !== ""){
			$this->addHistory($line);
			$this->send(ConsoleReaderChildProcessUtils::MESSAGE_COMMAND . $line);
		}
		$this->historyIndex = count($this->history);
	}

	private function tab(bool $wasTab) : void{
		$this->requestCompletion();
		if($this->completion === null){
			$this->pendingTab = $wasTab;
			return;
		}
		$this->pendingTab = null;

		[$start, $candidates] = $this->completion;
		if(count($candidates) === 0 || $start > $this->cursor){
			return;
		}
		$word = implode("", array_slice($this->chars, $start, $this->cursor - $start));

		if(count($candidates) === 1){
			$suffix = ($this->chars[$this->cursor] ?? null) === " " ? "" : " ";
			$this->replaceWord($start, $candidates[0] . $suffix);
			return;
		}

		$prefix = self::getCommonPrefix($candidates);
		if(mb_strlen($prefix) > mb_strlen($word)){
			$this->replaceWord($start, $prefix);
		}elseif($wasTab){
			$this->listCandidates($candidates);
		}else{
			$this->lastKeyWasTab = true;
		}
	}

	/**
	 * @param string[] $candidates
	 */
	private static function getCommonPrefix(array $candidates) : string{
		$prefix = mb_str_split($candidates[0]);
		foreach($candidates as $candidate){
			$chars = mb_str_split($candidate);
			$length = 0;
			$max = min(count($prefix), count($chars));
			while($length < $max && mb_strtolower($prefix[$length]) === mb_strtolower($chars[$length])){
				$length++;
			}
			$prefix = array_slice($prefix, 0, $length);
		}
		return implode("", $prefix);
	}

	private function replaceWord(int $start, string $replacement) : void{
		$this->deleteRange($start, $this->cursor);
		$this->insert(mb_str_split($replacement));
	}

	/**
	 * @phpstan-param non-empty-list<string> $candidates
	 */
	private function listCandidates(array $candidates) : void{
		$listed = array_slice($candidates, 0, self::MAX_LISTED_CANDIDATES);
		$cellWidth = max(array_map(mb_strwidth(...), $listed)) + 2;
		$perRow = max(1, intdiv($this->columns, $cellWidth));

		$output = "\r\x1b[2K" . self::PROMPT . $this->highlight($this->chars) . "\r\n";
		foreach($listed as $i => $candidate){
			$output .= $candidate;
			if(($i + 1) % $perRow === 0 || $i === count($listed) - 1){
				$output .= "\r\n";
			}else{
				$output .= str_repeat(" ", $cellWidth - mb_strwidth($candidate));
			}
		}
		if(count($listed) < count($candidates)){
			$output .= "... +" . (count($candidates) - count($listed)) . "\r\n";
		}
		$this->terminal->write($output);
	}

	private function historyPrevious() : void{
		if($this->historyIndex === 0){
			return;
		}
		if($this->historyIndex === count($this->history)){
			$this->historyDraft = $this->chars;
		}
		$this->historyIndex--;
		$this->chars = mb_str_split($this->history[$this->historyIndex]);
		$this->cursor = count($this->chars);
	}

	private function historyNext() : void{
		if($this->historyIndex >= count($this->history)){
			return;
		}
		$this->historyIndex++;
		$this->chars = $this->historyIndex === count($this->history) ? $this->historyDraft : mb_str_split($this->history[$this->historyIndex]);
		$this->cursor = count($this->chars);
	}

	private function loadHistory() : void{
		if($this->historyFile === null || !is_file($this->historyFile)){
			return;
		}
		$lines = @file($this->historyFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
		if($lines === false){
			return;
		}
		$this->history = array_slice($lines, -self::HISTORY_LIMIT);
		if(count($lines) > self::HISTORY_LIMIT){
			@file_put_contents($this->historyFile, implode("\n", $this->history) . "\n");
		}
	}

	private function addHistory(string $line) : void{
		if(($this->history[count($this->history) - 1] ?? null) === $line){
			return;
		}
		$this->history[] = $line;
		if(count($this->history) > self::HISTORY_LIMIT){
			$this->history = array_slice($this->history, -self::HISTORY_LIMIT);
		}
		if($this->historyFile !== null){
			@file_put_contents($this->historyFile, $line . "\n", FILE_APPEND);
		}
	}

	private function requestCompletion() : void{
		$text = implode("", array_slice($this->chars, 0, $this->cursor));
		if($text === $this->requestedText){
			return;
		}
		$this->requestedText = $text;
		$this->completion = null;
		$this->requestId++;
		$this->send(ConsoleReaderChildProcessUtils::MESSAGE_COMPLETE . $this->requestId . " " . base64_encode($text));
	}

	private function handleReply(string $line) : void{
		$parts = explode(" ", $line, 2);
		if(count($parts) !== 2 || (int) $parts[0] !== $this->requestId){
			return;
		}
		$json = base64_decode($parts[1], true);
		$data = $json !== false ? json_decode($json, true) : null;
		if(!is_array($data) || !is_int($data[0] ?? null) || !is_array($data[1] ?? null)){
			return;
		}
		$usage = $data[2] ?? null;
		$candidates = [];
		foreach($data[1] as $candidate){
			if(is_string($candidate) && $candidate !== ""){
				$candidates[] = $candidate;
			}
		}
		$this->completion = [$data[0], $candidates, is_string($usage) ? $usage : null];

		if($this->pendingTab !== null){
			$this->tab($this->pendingTab);
			$this->requestCompletion();
		}
		$this->draw();
	}

	private function getHint() : string{
		if($this->completion === null || $this->cursor !== count($this->chars) || count($this->chars) === 0){
			return "";
		}
		[$start, $candidates, $usage] = $this->completion;
		$word = implode("", array_slice($this->chars, $start));

		if($word === ""){
			return $usage ?? "";
		}
		$first = $candidates[0] ?? null;
		if($first !== null && mb_strlen($first) > mb_strlen($word) && str_starts_with(mb_strtolower($first), mb_strtolower($word))){
			return mb_substr($first, mb_strlen($word));
		}
		return "";
	}

	/**
	 * @param string[] $chars
	 */
	private function highlight(array $chars, int $offset = 0) : string{
		if(!$this->colors){
			return implode("", $chars);
		}
		$output = "";
		$inCommand = true;
		for($i = 0; $i < $offset; $i++){
			if($this->chars[$i] === " "){
				$inCommand = false;
				break;
			}
		}
		if($inCommand){
			$output .= self::COLOR_COMMAND;
		}
		foreach($chars as $char){
			if($inCommand && $char === " "){
				$inCommand = false;
				$output .= self::COLOR_RESET;
			}
			$output .= $char;
		}
		return $inCommand ? $output . self::COLOR_RESET : $output;
	}

	private function draw() : void{
		$widths = array_map(mb_strwidth(...), $this->chars);
		$available = max(1, $this->columns - self::PROMPT_WIDTH - 1);

		if($this->cursor < $this->scroll){
			$this->scroll = $this->cursor;
		}
		while($this->scroll < $this->cursor && array_sum(array_slice($widths, $this->scroll, $this->cursor - $this->scroll)) > $available){
			$this->scroll++;
		}
		if($this->scroll > 0 && array_sum(array_slice($widths, $this->scroll)) < $available){
			while($this->scroll > 0 && array_sum(array_slice($widths, $this->scroll - 1)) <= $available){
				$this->scroll--;
			}
		}

		$used = 0;
		$end = $this->scroll;
		$count = count($this->chars);
		while($end < $count && $used + $widths[$end] <= $available){
			$used += $widths[$end];
			$end++;
		}

		$line = self::PROMPT . $this->highlight(array_slice($this->chars, $this->scroll, $end - $this->scroll), $this->scroll);
		if($end === $count){
			$hint = $this->getHint();
			if($hint !== "" && $available - $used > 0){
				$hint = mb_strimwidth($hint, 0, $available - $used);
				$line .= $this->colors ? self::COLOR_HINT . $hint . self::COLOR_RESET : $hint;
			}
		}

		$cursorColumn = self::PROMPT_WIDTH + array_sum(array_slice($widths, $this->scroll, $this->cursor - $this->scroll));
		$line .= "\r\x1b[{$cursorColumn}C";

		$this->terminal->write("\r\x1b[2K" . $line);
		if($line !== $this->lastSentPrompt){
			$this->lastSentPrompt = $line;
			$this->send(ConsoleReaderChildProcessUtils::MESSAGE_PROMPT . base64_encode($line));
		}
	}

	private function send(string $message) : void{
		$this->lastSendTime = microtime(true);
		if(!($this->send)($message)){
			$this->serverConnected = false;
		}
	}
}
