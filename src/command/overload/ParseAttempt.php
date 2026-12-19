<?php

declare(strict_types=1);

namespace pocketmine\command\overload;

use pocketmine\lang\Translatable;

final class ParseAttempt{

	private function __construct(
		private bool $success,
		private array $values,
		private Translatable|string|null $error,
		private int $failedAt = 0,
		private array $options = []
	){}

	public static function ok(array $values) : self{
		return new self(true, $values, null);
	}

	/**
	 * @param string[] $options
	 */
	public static function fail(Translatable|string|null $error = null, int $failedAt = 0, array $options = []) : self{
		return new self(false, [], $error, $failedAt, $options);
	}

	public function getFailedAt() : int{
		return $this->failedAt;
	}

	/**
	 * @return string[]
	 */
	public function getOptions() : array{
		return $this->options;
	}

	public function isOk() : bool{
		return $this->success;
	}

	public function getValues() : array{
		return $this->values;
	}

	public function getError() : Translatable|string{
		return $this->error ?? "";
	}
}
