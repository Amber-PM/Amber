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

use function array_values;

final class ParameterHint{

	/**
	 * @param string[] $options
	 * @phpstan-param list<string> $options
	 */
	private function __construct(
		private ParameterHintType $type,
		private array $options = []
	){}

	public static function word() : self{ return new self(ParameterHintType::WORD); }

	public static function text() : self{ return new self(ParameterHintType::TEXT); }

	public static function int() : self{ return new self(ParameterHintType::INT); }

	public static function float() : self{ return new self(ParameterHintType::FLOAT); }

	public static function bool() : self{ return new self(ParameterHintType::BOOL); }

	public static function player() : self{ return new self(ParameterHintType::PLAYER); }

	public static function position() : self{ return new self(ParameterHintType::POSITION); }

	public static function item() : self{ return new self(ParameterHintType::ITEM); }

	/**
	 * @param string[] $options
	 */
	public static function options(array $options) : self{
		return new self(ParameterHintType::OPTIONS, array_values($options));
	}

	public function getType() : ParameterHintType{ return $this->type; }

	/**
	 * @return string[]
	 * @phpstan-return list<string>
	 */
	public function getOptions() : array{ return $this->options; }
}
