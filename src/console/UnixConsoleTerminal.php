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
use function count;
use function escapeshellarg;
use function explode;
use function fopen;
use function fread;
use function function_exists;
use function fwrite;
use function pcntl_async_signals;
use function pcntl_signal;
use function shell_exec;
use function stream_select;
use function trim;
use const SIG_IGN;
use const SIGHUP;
use const SIGINT;
use const SIGTERM;
use const SIGWINCH;

/**
 * @internal
 */
final class UnixConsoleTerminal extends ConsoleTerminal{
	private const DEFAULT_COLUMNS = 80;
	private const POLL_TIMEOUT_MICROSECONDS = 200_000;

	/** @var resource|null */
	private $stdin = null;
	/** @var resource|null */
	private $server = null;

	private bool $closed = false;
	private ?int $columns = null;

	/**
	 * @param resource $output
	 */
	private function __construct(
		private $output,
		private string $savedMode
	){}

	public static function create() : ?self{
		if(!function_exists('pcntl_signal') || !function_exists('shell_exec')){
			return null;
		}
		$mode = trim((string) shell_exec("stty -g 2>/dev/null"));
		$output = @fopen("/dev/tty", "wb");
		return $mode !== "" && $output !== false ? new self($output, $mode) : null;
	}

	/**
	 * Ctrl+C is left to the server, which terminates this process once it is done. The standard output is one end of a
	 * socket pair, so it is also what the server data is read from.
	 */
	public function enterRawMode() : void{
		$this->stdin = Utils::assumeNotFalse(fopen("php://stdin", "rb"), "Opening stdin should never fail");
		$this->server = Utils::assumeNotFalse(fopen("php://fd/1", "rb"), "Opening our own stdout should never fail");

		pcntl_async_signals(true);
		pcntl_signal(SIGINT, SIG_IGN);
		pcntl_signal(SIGTERM, function() : void{ $this->closed = true; });
		pcntl_signal(SIGHUP, function() : void{ $this->closed = true; });
		pcntl_signal(SIGWINCH, function() : void{ $this->columns = null; });

		shell_exec("stty -icanon -echo min 1 time 0 2>/dev/null");
	}

	public function restore() : void{
		shell_exec("stty " . escapeshellarg($this->savedMode) . " 2>/dev/null");
	}

	public function getColumns() : int{
		if($this->columns === null){
			$size = explode(" ", trim((string) shell_exec("stty size 2>/dev/null")), 3);
			$this->columns = count($size) === 2 && (int) $size[1] > 0 ? (int) $size[1] : self::DEFAULT_COLUMNS;
		}
		return $this->columns;
	}

	public function write(string $data) : void{
		@fwrite($this->output, $data);
	}

	public function poll() : ?array{
		if($this->stdin === null || $this->server === null){
			throw new \LogicException("Raw mode is not enabled");
		}
		$read = [$this->stdin, $this->server];
		$write = $except = null;
		$count = @stream_select($read, $write, $except, 0, self::POLL_TIMEOUT_MICROSECONDS);
		$keys = $data = "";
		if($count !== false && $count > 0){
			foreach($read as $stream){
				$chunk = fread($stream, 65536);
				if($chunk === false || $chunk === ""){
					return null;
				}
				if($stream === $this->stdin){
					$keys = $chunk;
				}else{
					$data = $chunk;
				}
			}
		}
		return $this->closed ? null : [$keys, $data];
	}
}
