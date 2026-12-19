<?php

declare(strict_types=1);

namespace pocketmine\command\overload;

use pocketmine\command\CommandSender;
use pocketmine\lang\KnownTranslationFactory;

final class PlayerOrSelfArgumentParser implements ArgumentParser{

	public function __construct(private bool $multiple = false){}

	public function getConsumedTokens() : int{
		return 1;
	}

	public function getTypeHint() : string{
		return "player";
	}

	public function getHint() : ParameterHint{
		return ParameterHint::player();
	}

	public function parse(array $tokens, CommandSender $sender, array $previousValues) : ParseResult{
		$token = $tokens[0];
		if(PlayerSelector::isSelector($token)){
			return PlayerSelector::resolve($token, $sender, $this->multiple);
		}

		$player = $sender->getServer()->getPlayerByPrefix($token);
		if($player === null){
			return ParseResult::fail(KnownTranslationFactory::commands_generic_player_notFound());
		}

		return ParseResult::ok($player);
	}
}
