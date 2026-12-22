<?php

declare(strict_types=1);

namespace pocketmine\command\overload;

use pocketmine\command\CommandSender;
use pocketmine\math\Vector3;
use pocketmine\player\Player;
use function array_any;
use function is_numeric;
use function spl_object_id;
use function str_starts_with;
use function substr;

final class Vector3ArgumentParser implements ArgumentParser{

	public function __construct(
		private ?int $baseParamIndex = null,
		private float $min = -30000000,
		private float $max = 30000000
	){}

	public function getConsumedTokens() : int{
		return 3;
	}

	public function getTypeHint() : string{
		return "x y z";
	}

	public function getHint() : ParameterHint{
		return ParameterHint::position();
	}

	public function parse(array $tokens, CommandSender $sender, array $previousValues) : ParseResult{
		$subject = $this->baseParamIndex !== null ? $previousValues[$this->baseParamIndex] ?? null : null;
		if($subject instanceof PlayerSelection && array_any($tokens, fn(string $token) => str_starts_with($token, "~"))){
			$positions = [];
			foreach($subject->getPlayers() as $player){
				$result = $this->parseFrom($tokens, $player->getPosition()->asVector3());
				if(!$result->isOk()){
					return $result;
				}
				$positions[spl_object_id($player)] = $result->getValue();
			}
			return ParseResult::ok(new PlayerPositions($subject, $positions));
		}

		return $this->parseFrom($tokens, $this->resolveBase($sender, $previousValues));
	}

	/**
	 * @param string[] $tokens
	 */
	private function parseFrom(array $tokens, ?Vector3 $base) : ParseResult{
		$axes = [];

		foreach($tokens as $i => $token){
			$relative = str_starts_with($token, "~");
			$raw = $relative ? substr($token, 1) : $token;
			if($raw !== "" && !is_numeric($raw)){
				return ParseResult::fail("\"$token\" is not a valid coordinate");
			}
			if($relative && $base === null){
				return ParseResult::fail("Relative coordinates are not available in this context");
			}

			$value = $raw === "" ? 0.0 : (float) $raw;
			if($relative){
				$value += match($i){
					0 => $base->x,
					1 => $base->y,
					default => $base->z,
				};
			}
			if($value < $this->min || $value > $this->max){
				return ParseResult::fail("Coordinate \"$token\" is out of range");
			}

			$axes[] = $value;
		}

		return ParseResult::ok(new Vector3($axes[0], $axes[1], $axes[2]));
	}

	private function resolveBase(CommandSender $sender, array $previousValues) : ?Vector3{
		if($this->baseParamIndex !== null){
			$subject = $previousValues[$this->baseParamIndex] ?? null;
			return $subject instanceof Player ? $subject->getPosition()->asVector3() : null;
		}

		return $sender instanceof Player ? $sender->getPosition()->asVector3() : null;
	}
}
