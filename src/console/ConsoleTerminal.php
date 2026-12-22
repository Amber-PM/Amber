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

use pocketmine\utils\Utils;
use function sapi_windows_vt100_support;
use function stream_isatty;
use const STDIN;
use const STDOUT;

/**
 * Raw access to the terminal the server runs in, used by the console line editor.
 *
 * @internal
 */
abstract class ConsoleTerminal{

	/**
	 * Returns null if the server doesn't run in an interactive terminal, or if that terminal isn't supported.
	 */
	public static function open() : ?self{
		if(!stream_isatty(STDIN)){
			return null;
		}
		return Utils::getOS() === Utils::OS_WINDOWS ? WindowsConsoleTerminal::create() : UnixConsoleTerminal::create();
	}

	/**
	 * Returns whether the terminal can display what the line editor draws. Must be called by the server process, since
	 * the standard output of the console reader is not the terminal.
	 */
	public static function isOutputSupported() : bool{
		return stream_isatty(STDOUT) && (Utils::getOS() !== Utils::OS_WINDOWS || sapi_windows_vt100_support(STDOUT));
	}

	/**
	 * Makes the terminal deliver every key as it is pressed. Must only be called by the console reader process.
	 */
	abstract public function enterRawMode() : void;

	/**
	 * Puts the terminal back in the mode it was in when this object was created.
	 */
	abstract public function restore() : void;

	abstract public function getColumns() : int;

	abstract public function write(string $data) : void;

	/**
	 * Waits a moment for keys or for data sent by the server.
	 *
	 * @return string[]|null keys (UTF-8 and ANSI escape sequences) and server data, or null if the terminal is gone
	 * @phpstan-return array{string, string}|null
	 */
	abstract public function poll() : ?array;
}
