<?php

declare(strict_types=1);

namespace pocketmine\command\overload;

use pocketmine\command\CommandSender;
use function implode;
use function in_array;
use function strcasecmp;

final class StringArgumentParser implements ArgumentParser{

	public function __construct(
		private ?array $allowedValues = null
	){}

	public function getConsumedTokens() : int{
		return 1;
	}

	public function getTypeHint() : string{
		return "string";
	}

	public function getHint() : ParameterHint{
		return $this->allowedValues === null ? ParameterHint::word() : ParameterHint::options($this->allowedValues);
	}

	public function getAllowedValues() : ?array{
		return $this->allowedValues;
	}

	public function parse(array $tokens, CommandSender $sender, array $previousValues) : ParseResult{
		$token = $tokens[0];
		if($this->allowedValues === null){
			return ParseResult::ok($token);
		}

		$value = self::matchValue($token, $this->allowedValues);
		if($value === null){
			return ParseResult::fail("\"$token\" is not one of: " . implode(", ", $this->allowedValues));
		}

		return ParseResult::ok($value);
	}

	/**
	 * @internal
	 * @param string[] $allowedValues
	 */
	public static function matchValue(string $token, array $allowedValues) : ?string{
		if(in_array($token, $allowedValues, true)){
			return $token;
		}
		foreach($allowedValues as $value){
			if(strcasecmp($value, $token) === 0){
				return $value;
			}
		}

		return null;
	}
}
