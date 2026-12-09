<p align="center">
	<img src=".github/readme/amberpm.png" width="128" height="128" alt="AmberPM logo">
</p>

<h1 align="center">AmberPM</h1>

<p align="center">Multi-version Minecraft: Bedrock Edition server software, built on PocketMine-MP.</p>

<p align="center">
	<a href="https://github.com/Amber-PM/Amber/releases/latest"><img alt="Release" src="https://img.shields.io/github/v/release/Amber-PM/Amber?label=release&sort=semver"></a>
	<a href="https://github.com/Amber-PM/Amber/releases"><img alt="Downloads" src="https://img.shields.io/github/downloads/Amber-PM/Amber/total?label=downloads"></a>
	<a href="https://discord.gg/w2nHHADWvF"><img alt="Discord" src="https://img.shields.io/badge/Discord-Chat-5865F2?logo=discord&logoColor=white"></a>
	<a href="LICENSE"><img alt="License: LGPL-3.0" src="https://img.shields.io/badge/License-LGPL--3.0-blue.svg"></a>
</p>

One server for every client from **1.20.0 to 26.70**, with no proxy or translator in front. It keeps the PocketMine-MP 5 plugin API and adds native APIs for things plugins usually fake.

## Highlights

**For networks**

- [Multi-version](https://github.com/Amber-PM/Amber/wiki/Multi-Version-Protocol): protocols 589 to 2259 on the same server, with per-version allow and block lists.
- [NetherNet and RakNet](https://github.com/Amber-PM/Amber/wiki/NetherNet-Setup) at the same time, so old and new clients can both join.
- [Lower chunk memory](https://github.com/Amber-PM/Amber/wiki/Performance): chunks that are only being viewed are released from server memory.

**For plugin developers**

- [Camera API](https://github.com/Amber-PM/Amber/wiki/Camera-API): presets, easing, entity tracking, fades, shake and FOV.
- [Primitive shapes](https://github.com/Amber-PM/Amber/wiki/PrimitiveShapes-API): boxes, lines, spheres and floating text drawn by the client, with no entities.
- [Input locks](https://github.com/Amber-PM/Amber/wiki/ClientInputLocks-API): lock a player's movement, camera, jump and more.
- [Command overloading](https://github.com/Amber-PM/Amber/wiki/Command-Overloading): typed command signatures with in-game autocompletion.
- [Vibrant Visuals control](https://github.com/Amber-PM/Amber/wiki/Vibrant-Visuals): allow or disable it server-wide or per player.

**Built in**

- Redstone, including pistons, droppers and dispensers.
- World management and backups with `/world`.
- `/protocols`, `/checkperm` and `/listperms`.

AmberPM is made for minigames, lobbies and custom game modes. It is **not** a vanilla survival server.

## Quick start

1. Download `PocketMine-MP.phar` from the [latest release](https://github.com/Amber-PM/Amber/releases/latest).
2. Download the PHP runtime for your system from [PHP-Binaries](https://github.com/Amber-PM/PHP-Binaries/releases) and extract it next to the PHAR.
3. Start the server with `start.cmd` (Windows) or `./start.sh` (Linux) from this repository.

Coming from PocketMine-MP 5? Back up your server, then replace the PHAR and the PHP runtime. Most plugins work unchanged.

Clients on 26.50 and newer connect over NetherNet, which needs extra ports: see [NetherNet setup](https://github.com/Amber-PM/Amber/wiki/NetherNet-Setup).

## Documentation

| | |
|---|---|
| [Wiki](https://github.com/Amber-PM/Amber/wiki) | Features, APIs and server setup |
| [Building](BUILDING.md) | Build from source |
| [Contributing](CONTRIBUTING.md) | Report bugs and send changes |
| [Changelogs](changelogs/) | What changed in each version |
| [Security](SECURITY.md) | Report a vulnerability privately |

## License

[LGPL-3.0](LICENSE). AmberPM is not affiliated with Mojang Studios, Microsoft or the PocketMine-MP team.
