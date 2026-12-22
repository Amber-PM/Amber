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

use function class_exists;
use function mb_convert_encoding;
use function mb_str_split;
use function min;
use function pack;
use function str_repeat;
use function strlen;

/**
 * PHP can't read single keys from a Windows console, so this uses the console API directly.
 *
 * @internal
 */
final class WindowsConsoleTerminal extends ConsoleTerminal{
	private const FUNCTIONS = <<<'CDEF'
		typedef struct {
			uint16_t type;
			uint16_t padding;
			int32_t keyDown;
			uint16_t repeatCount;
			uint16_t keyCode;
			uint16_t scanCode;
			uint16_t character;
			uint32_t modifiers;
		} InputRecord;
		typedef struct {
			int16_t columns, rows, cursorX, cursorY;
			uint16_t attributes;
			int16_t left, top, right, bottom, maxColumns, maxRows;
		} ScreenBufferInfo;
		intptr_t CreateFileA(const char *name, uint32_t access, uint32_t shareMode, void *security, uint32_t disposition, uint32_t flags, intptr_t template);
		intptr_t GetStdHandle(uint32_t id);
		int32_t GetConsoleMode(intptr_t console, uint32_t *mode);
		int32_t SetConsoleMode(intptr_t console, uint32_t mode);
		int32_t SetConsoleCtrlHandler(void *handler, int32_t add);
		uint32_t WaitForSingleObject(intptr_t handle, uint32_t milliseconds);
		int32_t ReadConsoleInputW(intptr_t console, InputRecord *records, uint32_t count, uint32_t *read);
		int32_t WriteConsoleW(intptr_t console, const char *text, uint32_t length, uint32_t *written, void *reserved);
		int32_t GetConsoleScreenBufferInfo(intptr_t console, ScreenBufferInfo *info);
		CDEF;
	private const SOCKET_FUNCTIONS = <<<'CDEF'
		int32_t ioctlsocket(uintptr_t socket, int32_t command, uint32_t *argument);
		int32_t recv(uintptr_t socket, char *buffer, int32_t length, int32_t flags);
		CDEF;

	private const INVALID_HANDLE = -1;
	private const GENERIC_READ_WRITE = 0xc0000000;
	private const FILE_SHARE_READ_WRITE = 0x3;
	private const OPEN_EXISTING = 3;
	private const STD_OUTPUT_HANDLE = 0xfffffff5;

	private const ENABLE_LINE_INPUT = 0x2;
	private const ENABLE_ECHO_INPUT = 0x4;
	private const ENABLE_VIRTUAL_TERMINAL_INPUT = 0x200;

	private const WAIT_OBJECT_0 = 0;
	private const WAIT_FAILED = 0xffffffff;
	private const FIONREAD = 0x4004667f;

	private const KEY_EVENT = 1;
	private const KEY_ALT = 0x12;
	private const MODIFIER_CTRL = 0x8 | 0x4;
	private const ESCAPE_SEQUENCES = [
		0x23 => "\x1b[F",
		0x24 => "\x1b[H",
		0x25 => "\x1b[D",
		0x26 => "\x1b[A",
		0x27 => "\x1b[C",
		0x28 => "\x1b[B",
		0x2e => "\x1b[3~"
	];
	private const CTRL_ESCAPE_SEQUENCES = [
		0x25 => "\x1b[1;5D",
		0x27 => "\x1b[1;5C"
	];

	private const DEFAULT_COLUMNS = 80;
	private const POLL_TIMEOUT_MILLISECONDS = 20;
	private const MAX_RECORDS = 128;
	private const MAX_WRITE_CHARS = 8192;

	private ?\FFI $sockets = null;
	private int $serverSocket = 0;
	private string $pendingSurrogate = "";

	private function __construct(
		private \FFI $kernel,
		private int $input,
		private int $output,
		private int $savedMode
	){}

	public static function create() : ?self{
		if(!class_exists(\FFI::class)){
			return null;
		}
		try{
			$kernel = \FFI::cdef(self::FUNCTIONS, "kernel32.dll");
		}catch(\FFI\Exception){
			return null;
		}
		$input = $kernel->CreateFileA("CONIN$", self::GENERIC_READ_WRITE, self::FILE_SHARE_READ_WRITE, null, self::OPEN_EXISTING, 0, 0);
		$output = $kernel->CreateFileA("CONOUT$", self::GENERIC_READ_WRITE, self::FILE_SHARE_READ_WRITE, null, self::OPEN_EXISTING, 0, 0);
		$mode = $kernel->new("uint32_t");
		if($input === self::INVALID_HANDLE || $output === self::INVALID_HANDLE || $kernel->GetConsoleMode($input, \FFI::addr($mode)) === 0){
			return null;
		}
		return new self($kernel, $input, $output, $mode->cdata);
	}

	/**
	 * Ctrl+C is left to the server, which terminates this process once it is done. The standard output is one end of a
	 * socket pair, so it is also what the server data is read from.
	 */
	public function enterRawMode() : void{
		$this->sockets = \FFI::cdef(self::SOCKET_FUNCTIONS, "ws2_32.dll");
		$this->serverSocket = $this->kernel->GetStdHandle(self::STD_OUTPUT_HANDLE);
		$this->kernel->SetConsoleCtrlHandler(null, 1);
		$this->kernel->SetConsoleMode($this->input, $this->savedMode & ~(self::ENABLE_LINE_INPUT | self::ENABLE_ECHO_INPUT | self::ENABLE_VIRTUAL_TERMINAL_INPUT));
	}

	public function restore() : void{
		$this->kernel->SetConsoleMode($this->input, $this->savedMode);
	}

	public function getColumns() : int{
		$info = $this->kernel->new("ScreenBufferInfo");
		if($this->kernel->GetConsoleScreenBufferInfo($this->output, \FFI::addr($info)) === 0){
			return self::DEFAULT_COLUMNS;
		}
		return min($info->columns, $info->right - $info->left + 1);
	}

	public function write(string $data) : void{
		$written = $this->kernel->new("uint32_t");
		foreach(mb_str_split($data, self::MAX_WRITE_CHARS) as $chunk){
			$text = mb_convert_encoding($chunk, "UTF-16LE", "UTF-8");
			$this->kernel->WriteConsoleW($this->output, $text, strlen($text) >> 1, \FFI::addr($written), null);
		}
	}

	public function poll() : ?array{
		$keys = "";
		$status = $this->kernel->WaitForSingleObject($this->input, self::POLL_TIMEOUT_MILLISECONDS);
		if($status === self::WAIT_FAILED){
			return null;
		}
		if($status === self::WAIT_OBJECT_0){
			$records = $this->kernel->new("InputRecord[" . self::MAX_RECORDS . "]");
			$count = $this->kernel->new("uint32_t");
			if($this->kernel->ReadConsoleInputW($this->input, $records, self::MAX_RECORDS, \FFI::addr($count)) === 0){
				return null;
			}
			for($i = 0; $i < $count->cdata; ++$i){
				$record = $records[$i];
				if($record->type === self::KEY_EVENT){
					$keys .= $this->decodeKey($record->keyDown !== 0, $record->keyCode, $record->character, $record->modifiers, $record->repeatCount);
				}
			}
		}
		$data = $this->readServerData();
		return $data === null ? null : [$keys, $data];
	}

	/**
	 * Characters entered with alt codes, which is also how some of them get pasted, arrive when alt is released.
	 */
	private function decodeKey(bool $down, int $keyCode, int $character, int $modifiers, int $repeatCount) : string{
		if($character === 0){
			if(!$down){
				return "";
			}
			$sequence = ($modifiers & self::MODIFIER_CTRL) !== 0 ? self::CTRL_ESCAPE_SEQUENCES[$keyCode] ?? null : null;
			return str_repeat($sequence ?? self::ESCAPE_SEQUENCES[$keyCode] ?? "", $repeatCount);
		}
		if(!$down && $keyCode !== self::KEY_ALT){
			return "";
		}
		$unit = pack("v", $character);
		if($character >= 0xd800 && $character < 0xdc00){
			$this->pendingSurrogate = $unit;
			return "";
		}
		$unit = $this->pendingSurrogate . $unit;
		$this->pendingSurrogate = "";
		return str_repeat(mb_convert_encoding($unit, "UTF-8", "UTF-16LE"), $down ? $repeatCount : 1);
	}

	private function readServerData() : ?string{
		if($this->sockets === null){
			throw new \LogicException("Raw mode is not enabled");
		}
		$available = $this->sockets->new("uint32_t");
		if($this->sockets->ioctlsocket($this->serverSocket, self::FIONREAD, \FFI::addr($available)) !== 0){
			return null;
		}
		$length = $available->cdata;
		if($length === 0){
			return "";
		}
		$buffer = $this->sockets->new("char[$length]");
		$read = $this->sockets->recv($this->serverSocket, $buffer, $length, 0);
		return $read > 0 ? \FFI::string($buffer, $read) : null;
	}
}
