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

namespace pocketmine\item;

/**
 * Restricts what players can do with an item while it's in their inventory. Clients show an icon on locked items.
 * This has no effect while the item is in any other inventory, or on changes made by plugins. Interactions which use the
 * item, such as placing it as a block, are not restricted either, but it can't be put into something that holds it, such
 * as an item frame or an armor stand.
 */
enum ItemLockMode{
	case NONE;
	/**
	 * The item can be moved around the player's inventory, but it can't be dropped, crafted with or moved to a container.
	 */
	case PLAYER_INVENTORY;
	/**
	 * The item can't be moved out of its slot.
	 */
	case PLAYER_INVENTORY_SLOT;
}
