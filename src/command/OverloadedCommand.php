<?php

declare(strict_types=1);

namespace pocketmine\command;

use pocketmine\command\overload\CommandOverload;
use pocketmine\command\utils\InvalidCommandSyntaxException;
use pocketmine\lang\Translatable;
use pocketmine\utils\TextFormat;
use function array_push;
use function array_unique;
use function array_unshift;
use function count;
use function implode;
use function in_array;
use function usort;

abstract class OverloadedCommand extends Command{

	private array $overloads = [];

	private bool $sorted = true;

	final protected function addOverload(\Closure $handler, ?string $permission = null, array $explicitParsers = []) : static{
		$this->overloads[] = new CommandOverload($handler, $permission, $explicitParsers);
		$this->sorted = false;
		return $this;
	}

	public function getOverloads() : array{
		$this->sortOverloads();
		return $this->overloads;
	}

	private function sortOverloads() : void{
		if($this->sorted){
			return;
		}

		usort($this->overloads, fn(CommandOverload $a, CommandOverload $b) => $b->getMinTokens() <=> $a->getMinTokens());
		$this->sorted = true;
	}

	public function execute(CommandSender $sender, string $commandLabel, array $args){
		$this->sortOverloads();

		if(!$this->testPermissionSilent($sender) && $this->getPermissions() !== []){
			$this->testPermission($sender);
			return false;
		}

		$deniedPermission = null;
		$failures = [];
		$depth = 0;

		foreach($this->overloads as $overload){
			if(!$overload->acceptsSender($sender) || count($args) > $overload->getMaxTokens()){
				continue;
			}

			$attempt = $overload->tryParse($sender, $args);
			if(!$attempt->isOk()){
				if($attempt->getFailedAt() > $depth){
					$depth = $attempt->getFailedAt();
					$failures = [];
				}
				if($attempt->getFailedAt() === $depth){
					$failures[] = $attempt;
				}
				continue;
			}

			$permission = $overload->getPermission();
			if($permission !== null && !$sender->hasPermission($permission)){
				$deniedPermission = $permission;
				continue;
			}

			return $overload->call($sender, $attempt->getValues()) ?? true;
		}

		if($deniedPermission !== null){
			$this->testPermission($sender, $deniedPermission);
			return false;
		}

		$options = [];
		$errors = [];
		foreach($failures as $failure){
			if($failure->getOptions() !== []){
				array_push($options, ...$failure->getOptions());
			}elseif($failure->getError() !== "" && !in_array($failure->getError(), $errors, false)){
				$errors[] = $failure->getError();
			}
		}
		if($options !== []){
			array_unshift($errors, "\"$args[$depth]\" is not one of: " . implode(", ", array_unique($options)));
		}
		foreach($errors as $error){
			$sender->sendMessage($error instanceof Translatable ? $error->prefix(TextFormat::RED) : TextFormat::RED . $error);
		}

		throw new InvalidCommandSyntaxException();
	}

	public function getUsage() : Translatable|string{
		$this->sortOverloads();
		if($this->overloads === []){
			return parent::getUsage();
		}

		$lines = [];
		foreach($this->overloads as $overload){
			$lines[] = $overload->getUsage($this->getLabel());
		}

		return implode("\n", $lines);
	}
}
