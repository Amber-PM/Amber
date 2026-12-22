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

namespace pocketmine\command\overload;

use pocketmine\command\CommandSender;
use pocketmine\lang\KnownTranslationFactory;
use pocketmine\player\GameMode;
use pocketmine\player\Player;
use function array_slice;
use function count;
use function explode;
use function is_infinite;
use function is_numeric;
use function is_string;
use function preg_match;
use function preg_replace;
use function preg_split;
use function shuffle;
use function str_contains;
use function strtolower;
use function substr;
use function usort;

final class PlayerSelector{

	private function __construct(){}

	public static function isSelector(string $token) : bool{
		return preg_match('/^@[sapr](\[[^\]]*\])?$/', $token) === 1;
	}

	public static function resolve(string $token, CommandSender $sender, bool $multiple) : ParseResult{
		if(preg_match('/^@([sapr])(?:\[([^\]]*)\])?$/', $token, $matches) !== 1){
			return ParseResult::fail("\"$token\" is not a valid selector");
		}

		$type = $matches[1];
		$filters = self::parseFilters($matches[2] ?? "");
		if(is_string($filters)){
			return ParseResult::fail($filters);
		}

		$origin = $sender instanceof Player ? $sender : null;
		if($type === "s" && $origin === null){
			return ParseResult::fail(KnownTranslationFactory::pocketmine_command_error_playerUserOnly());
		}
		if($type === "p" && $origin === null){
			return ParseResult::fail("@p needs a player to measure the distance from");
		}
		if(($filters["r"] ?? $filters["rm"] ?? null) !== null && $origin === null){
			return ParseResult::fail("The distance filters need a player to measure from");
		}

		$candidates = $type === "s" ? [$origin] : $sender->getServer()->getOnlinePlayers();
		$matched = [];
		foreach($candidates as $player){
			if(self::passes($player, $origin, $filters)){
				$matched[] = $player;
			}
		}

		if($type === "p"){
			usort($matched, fn(Player $a, Player $b) => self::distance($origin, $a) <=> self::distance($origin, $b));
		}elseif($type === "r"){
			shuffle($matched);
		}

		$count = $filters["c"] ?? ($type === "a" ? null : 1);
		if($count !== null){
			$matched = $count >= 0 ? array_slice($matched, 0, $count) : array_slice($matched, $count);
		}

		if($matched === []){
			return ParseResult::fail("No player matches \"$token\"");
		}
		if($multiple){
			return ParseResult::ok(new PlayerSelection($matched));
		}
		if(count($matched) > 1){
			return ParseResult::fail("\"$token\" matches more than one player but only one is allowed here");
		}

		return ParseResult::ok($matched[0]);
	}

	/**
	 * @return array<string, mixed>|string
	 */
	private static function parseFilters(string $raw) : array|string{
		$filters = [];
		if($raw === ""){
			return $filters;
		}

		foreach(self::splitFilters($raw) as $pair){
			if(!str_contains($pair, "=")){
				return "\"$pair\" is not a valid selector filter";
			}
			[$key, $value] = explode("=", $pair, 2);
			$key = strtolower($key);
			$value = preg_replace('/^(!?)"([^"]*)"$/', '$1$2', $value) ?? $value;
			switch($key){
				case "r":
				case "rm":
					if(!is_numeric($value) || (float) $value < 0){
						return "The filter $key needs a positive number";
					}
					$filters[$key] = (float) $value;
					break;
				case "c":
					if(!is_numeric($value) || (int) $value === 0){
						return "The filter c needs a number other than 0";
					}
					$filters[$key] = (int) $value;
					break;
				case "m":
				case "gamemode":
					$mode = GameMode::fromString($value);
					if($mode === null){
						return "\"$value\" is not a valid game mode";
					}
					$filters["m"] = $mode;
					break;
				case "name":
					if($value === ""){
						return "The filter name needs a value";
					}
					$filters["name"] = $value;
					break;
				default:
					return "\"$key\" is not a known selector filter";
			}
		}

		return $filters;
	}

	/**
	 * @return string[]
	 */
	private static function splitFilters(string $raw) : array{
		$parts = preg_split('/,(?=(?:[^"]*"[^"]*")*[^"]*$)/', $raw);
		return $parts !== false ? $parts : [$raw];
	}

	/**
	 * @param array<string, mixed> $filters
	 */
	private static function passes(Player $player, ?Player $origin, array $filters) : bool{
		if(!$player->isConnected()){
			return false;
		}
		if(isset($filters["m"]) && $player->getGamemode() !== $filters["m"]){
			return false;
		}
		if(isset($filters["name"])){
			$name = $filters["name"];
			$negated = $name[0] === "!";
			$equal = strtolower($player->getName()) === strtolower($negated ? substr($name, 1) : $name);
			if($equal === $negated){
				return false;
			}
		}
		if(isset($filters["r"]) || isset($filters["rm"])){
			$distance = self::distance($origin, $player);
			if(is_infinite($distance)){
				return false;
			}
			if(isset($filters["r"]) && $distance > $filters["r"]){
				return false;
			}
			if(isset($filters["rm"]) && $distance < $filters["rm"]){
				return false;
			}
		}

		return true;
	}

	private static function distance(Player $from, Player $to) : float{
		if($from->getWorld() !== $to->getWorld()){
			return INF;
		}

		return $from->getPosition()->distance($to->getPosition());
	}
}