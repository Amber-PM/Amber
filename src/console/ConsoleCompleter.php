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

use pocketmine\command\Command;
use pocketmine\command\CommandSender;
use pocketmine\command\overload\CommandOverload;
use pocketmine\command\overload\ParameterHintType;
use pocketmine\command\overload\StringArgumentParser;
use pocketmine\command\OverloadedCommand;
use pocketmine\command\utils\CommandStringHelper;
use pocketmine\item\StringToItemParser;
use pocketmine\lang\Translatable;
use pocketmine\Server;
use function array_filter;
use function array_map;
use function array_slice;
use function array_unique;
use function array_values;
use function count;
use function explode;
use function implode;
use function mb_strlen;
use function sort;
use function str_contains;
use function str_starts_with;
use function strlen;
use function strrpos;
use function strtolower;
use function substr;
use function substr_count;
use const SORT_STRING;

/**
 * Finds the completions shown by the console line editor. Based on the one from Altay.
 *
 * @internal
 */
final class ConsoleCompleter{

	public function __construct(
		private Server $server,
		private CommandSender $sender
	){}

	/**
	 * Completes the last word of the given text, which is everything before the cursor.
	 *
	 * @return array{int, list<string>, ?string} position of the word in characters, its candidates and a usage hint
	 */
	public function complete(string $text) : array{
		$space = strrpos($text, " ");
		if($space === false){
			return [0, self::filter($this->getCommandNames(str_contains($text, ":")), $text), null];
		}

		$previousText = substr($text, 0, $space + 1);
		$word = substr($text, $space + 1);
		$wordStart = mb_strlen($previousText);
		$previousWords = CommandStringHelper::parseQuoteAware($previousText);
		$command = count($previousWords) > 0 ? $this->server->getCommandMap()->getCommand($previousWords[0]) : null;
		if($command === null || substr_count($previousText, "\"") % 2 !== 0 || !$command->testPermissionSilent($this->sender)){
			return [$wordStart, [], null];
		}

		$args = array_slice($previousWords, 1);
		if($command instanceof OverloadedCommand && count($command->getOverloads()) > 0){
			[$candidates, $usage] = $this->completeOverloads($command, $args, $word);
		}else{
			$candidates = $this->getPlayerNames();
			$usage = $this->getRemainingUsage($command, count($args));
		}
		return [$wordStart, self::filter($candidates, $word), $word === "" ? $usage : null];
	}

	/**
	 * @param string[] $candidates
	 *
	 * @return list<string>
	 */
	private static function filter(array $candidates, string $prefix) : array{
		$lowerPrefix = strtolower($prefix);
		$result = array_values(array_unique(array_filter(
			array_map(static fn(string $candidate) => str_contains($candidate, " ") ? "\"$candidate\"" : $candidate, $candidates),
			static fn(string $candidate) => str_starts_with(strtolower($candidate), $lowerPrefix)
		)));
		sort($result, SORT_STRING);
		return $result;
	}

	/**
	 * @return string[]
	 */
	private function getCommandNames(bool $withNamespace) : array{
		$names = [];
		foreach($this->server->getCommandMap()->getCommands() as $name => $command){
			$name = (string) $name;
			if(($withNamespace || !str_contains($name, ":")) && $command->testPermissionSilent($this->sender)){
				$names[] = $name;
			}
		}
		return $names;
	}

	/**
	 * @return string[]
	 */
	private function getPlayerNames() : array{
		$names = [];
		foreach($this->server->getOnlinePlayers() as $player){
			$names[] = $player->getName();
		}
		return $names;
	}

	/**
	 * @param string[] $args
	 *
	 * @return array{string[], ?string}
	 */
	private function completeOverloads(OverloadedCommand $command, array $args, string $word) : array{
		$candidates = [];
		$usage = null;
		foreach($command->getOverloads() as $overload){
			$permission = $overload->getPermission();
			if(!$overload->acceptsSender($this->sender) || ($permission !== null && !$this->sender->hasPermission($permission))){
				continue;
			}
			$index = self::findParameter($overload, $args);
			if($index === null){
				continue;
			}
			$remaining = array_slice($overload->getParameterDefinitions(), $index);
			$usage ??= implode(" ", array_map(static fn(array $parameter) => $parameter["optional"] ? "[$parameter[name]]" : "<$parameter[name]>", $remaining));

			$hint = $remaining[0]["parser"]->getHint();
			foreach(match($hint->getType()){
				ParameterHintType::OPTIONS => $hint->getOptions(),
				ParameterHintType::BOOL => ["true", "false"],
				ParameterHintType::PLAYER => $this->getPlayerNames(),
				ParameterHintType::ITEM => $word !== "" ? StringToItemParser::getInstance()->getKnownAliases() : [],
				default => []
			} as $candidate){
				$candidates[] = (string) $candidate;
			}
		}
		return [$candidates, $usage];
	}

	/**
	 * Returns which parameter comes after the given arguments, or null if they don't match the overload.
	 *
	 * @param string[] $args
	 */
	private static function findParameter(CommandOverload $overload, array $args) : ?int{
		$offset = 0;
		foreach($overload->getParameterDefinitions() as $index => $parameter){
			if($offset === count($args)){
				return $index;
			}
			$parser = $parameter["parser"];
			$hint = $parser->getHint();
			if($hint->getType() === ParameterHintType::OPTIONS && StringArgumentParser::matchValue($args[$offset], $hint->getOptions()) === null){
				return null;
			}
			$offset += $parser->getConsumedTokens();
			if($offset > count($args)){
				return null;
			}
		}
		return null;
	}

	private function getRemainingUsage(Command $command, int $argCount) : ?string{
		$usage = $command->getUsage();
		if($usage instanceof Translatable){
			$usage = $this->sender->getLanguage()->translate($usage);
		}
		if(!str_starts_with($usage, "/")){
			return null;
		}
		$remaining = implode(" ", array_slice(explode(" ", explode("\n", $usage, 2)[0]), $argCount + 1));
		return strlen($remaining) > 0 ? $remaining : null;
	}
}
