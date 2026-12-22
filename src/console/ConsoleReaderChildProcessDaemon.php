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

use pocketmine\utils\AssumptionFailedError;
use pocketmine\utils\MainLogger;
use pocketmine\utils\Terminal;
use pocketmine\utils\Utils;
use Symfony\Component\Filesystem\Path;
use function base64_decode;
use function base64_encode;
use function count;
use function explode;
use function fgets;
use function fopen;
use function fwrite;
use function json_encode;
use function mt_rand;
use function preg_replace;
use function proc_close;
use function proc_open;
use function proc_terminate;
use function rtrim;
use function sprintf;
use function stream_select;
use function substr;
use function trim;
use const JSON_INVALID_UTF8_SUBSTITUTE;
use const JSON_THROW_ON_ERROR;
use const PHP_BINARY;

/**
 * This pile of shit exists because PHP on Windows is broken, and can't handle stream_select() on stdin or pipes
 * properly - stdin native triggers stream_select() when a key is pressed, causing it to get stuck in fgets()
 * waiting for a line that might never come (and Windows doesn't support character-based reading either), and
 * pipes just constantly trigger stream_select() instead of only when data is returned, rendering it useless.
 *
 * This results in whichever process reads stdin getting stuck on shutdown, which previously forced us to kill
 * the entire server process to make it go away.
 *
 * To get around this problem, we delegate the responsibility of reading stdin to a subprocess, which we can
 * then brutally murder when the server shuts down, without killing the entire server process.
 * Thankfully, stream_select() actually works properly on sockets, so we can use them for inter-process
 * communication.
 */
final class ConsoleReaderChildProcessDaemon{
	public const TOKEN_DELIMITER = ":";
	public const TOKEN_HASH_ALGO = "xxh3";

	private const MAX_LINE_EDITOR_FAILURES = 3;

	private \PrefixedLogger $logger;
	/** @var resource */
	private $subprocess;
	/** @var resource */
	private $socket;
	private int $commandTokenSeed;

	private ?ConsoleTerminal $terminal = null;
	private ?MainLogger $mainLogger = null;
	private int $lineEditorFailures = 0;

	/**
	 * The line editor is only used if there is a completer and the terminal supports it.
	 */
	public function __construct(
		\Logger $logger,
		private ?ConsoleCompleter $completer = null,
		private ?string $historyFile = null
	){
		$this->logger = new \PrefixedLogger($logger, "Console Reader Daemon");
		$this->commandTokenSeed = mt_rand();
		if($completer !== null && $logger instanceof MainLogger && ConsoleTerminal::isOutputSupported()){
			$this->terminal = ConsoleTerminal::open();
			$this->mainLogger = $logger;
		}
		$this->prepareSubprocess();
	}

	private function prepareSubprocess() : void{
		//Windows sucks, and likes to corrupt UTF-8 file paths when they travel to the subprocess, so we base64 encode
		//the path to avoid the problem. This is an abysmally shitty hack, but here we are :(
		$command = [
			PHP_BINARY,
			'-dopcache.enable_cli=0',
			'-r',
			sprintf('require base64_decode("%s", true);', base64_encode(Path::join(__DIR__, 'ConsoleReaderChildProcess.php'))),
			(string) $this->commandTokenSeed
		];
		if($this->terminal !== null){
			$command[] = base64_encode($this->historyFile ?? "");
			$command[] = Terminal::hasFormattingCodes() ? "1" : "0";
		}
		$sub = Utils::assumeNotFalse(proc_open(
			$command,
			[
				1 => ['socket'],
				2 => Utils::assumeNotFalse(fopen("php://stderr", "w")),
			],
			$pipes
		), "Something has gone horribly wrong");

		$this->subprocess = $sub;
		$this->socket = $pipes[1];
	}

	private function shutdownSubprocess() : void{
		//we have no way to signal to the subprocess to shut down gracefully; besides, Windows sucks, and the subprocess
		//gets stuck in a blocking fgets() read because stream_select() is a hunk of junk (hence the separate process in
		//the first place).
		proc_terminate($this->subprocess);
		proc_close($this->subprocess);
		$this->mainLogger?->setConsolePrompt(null);
		$this->terminal?->restore();
	}

	/**
	 * Returns the next command entered by the user, or null if there is none. Also answers the line editor.
	 */
	public function readLine() : ?string{
		while(true){
			$r = [$this->socket];
			$w = null;
			$e = null;
			if(stream_select($r, $w, $e, 0, 0) !== 1){
				return null;
			}
			$line = fgets($this->socket);
			if($line === false){
				$this->logger->debug("Lost connection to subprocess, restarting (maybe the child process was killed from outside?)");
				$this->shutdownSubprocess();
				if($this->terminal !== null && ++$this->lineEditorFailures >= self::MAX_LINE_EDITOR_FAILURES){
					$this->logger->warning("The console line editor keeps failing, reading the input line by line");
					$this->terminal = null;
				}
				$this->prepareSubprocess();
				return null;
			}
			$line = rtrim($line, "\n");

			if($line === ""){
				//keepalive
				continue;
			}

			$message = ConsoleReaderChildProcessUtils::parseMessage($line, $this->commandTokenSeed);
			if($message === null || $message === ""){
				//this is not a command - it may be some kind of error output from the subprocess
				//write it directly to the console
				$this->logger->warning("Unexpected output from child process: $line");
				return null;
			}

			$payload = substr($message, 1);
			switch($message[0]){
				case ConsoleReaderChildProcessUtils::MESSAGE_COMMAND:
					$command = preg_replace("#\\x1b\\x5b([^\\x1b]*\\x7e|[\\x40-\\x50])#", "", trim($payload)) ?? throw new AssumptionFailedError("This regex is assumed to be valid");
					$command = preg_replace('/[[:cntrl:]]/', '', $command) ?? throw new AssumptionFailedError("This regex is assumed to be valid");

					return $command !== "" ? $command : null;
				case ConsoleReaderChildProcessUtils::MESSAGE_PROMPT:
					$this->mainLogger?->setConsolePrompt(Utils::assumeNotFalse(base64_decode($payload, true)));
					break;
				case ConsoleReaderChildProcessUtils::MESSAGE_COMPLETE:
					$this->answerCompletionRequest($payload);
					break;
			}
		}
	}

	private function answerCompletionRequest(string $payload) : void{
		$parts = explode(" ", $payload, 2);
		if($this->completer === null || count($parts) !== 2){
			return;
		}
		$completion = $this->completer->complete(Utils::assumeNotFalse(base64_decode($parts[1], true)));
		$reply = json_encode($completion, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
		@fwrite($this->socket, $parts[0] . " " . base64_encode($reply) . "\n");
	}

	public function quit() : void{
		$this->shutdownSubprocess();
	}
}
