# Building AmberPM

You only need this to run unreleased code or to work on AmberPM. To run a server, use a [release](https://github.com/Amber-PM/Amber/releases/latest).

## Requirements

- Git and Composer.
- PHP 8.1 or newer, 64-bit, thread-safe (ZTS), with the extensions listed in [`composer.json`](composer.json). The runtimes from [PHP-Binaries](https://github.com/Amber-PM/PHP-Binaries/releases) are the easiest way to get them.

Composer downloads the Amber forks of BedrockProtocol, BedrockData and NetherNet. No extra clones are needed.

## Build

```sh
git clone https://github.com/Amber-PM/Amber.git
cd Amber
composer run make-server
```

The result is `PocketMine-MP.phar` in the repository root.

### Windows shortcut

```cmd
compile.bat
```

It uses `bin\php\php.exe`, `..\bin\php\php.exe` or `php` from `PATH`, and downloads `composer.phar` if Composer is missing. It skips Composer's platform checks, so a successful build does **not** prove your PHP has every required extension.

## Run

Put the PHAR, the start script and the PHP runtime's `bin/` folder in the same directory.

| System | Command |
|---|---|
| Windows | `start.cmd` or `start.ps1` |
| Linux / macOS | `./start.sh` |

## Update

```sh
git pull --ff-only
composer run make-server
```

Stop the server and back up worlds, configuration and plugins before replacing the PHAR.

## Local protocol or data changes

To build against local checkouts of [BedrockProtocol](https://github.com/Amber-PM/BedrockProtocol) and [BedrockData](https://github.com/Amber-PM/BedrockData), clone them next to the `Amber` folder and run:

```sh
./install-local-protocol.sh
```

It writes `composer-local-protocol.json` and its lock file, leaving `composer.json` untouched.

## NetherNet extension

NetherNet needs the native `ext-rtc` extension, which the PHP-Binaries runtimes include. To build it yourself on Linux for the PHP on your `PATH`:

```sh
bash build/install-rtc.sh
```
