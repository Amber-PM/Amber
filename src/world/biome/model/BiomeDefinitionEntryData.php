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

namespace pocketmine\world\biome\model;

/**
 * Model for loading biome definition entries data from JSON.
 */
final class BiomeDefinitionEntryData{
	/** @required */
	public int $id;

	/** @required */
	public float $temperature;

	/** @required */
	public float $downfall;

	// newer biome dumps leave these fields out
	public float $redSporeDensity = 0.0;
	public float $blueSporeDensity = 0.0;
	public float $ashDensity = 0.0;
	public float $whiteAshDensity = 0.0;

	/** @required */
	public float $foliageSnow;

	/** @required */
	public float $depth;

	/** @required */
	public float $scale;

	/** @required */
	public ColorData $mapWaterColour;

	/** @required */
	public bool $rain;

	/**
	 * @required
	 * @var string[]
	 * @phpstan-var list<string>
	 */
	public array $tags;
}
