# Contributing to AmberPM

## Reporting bugs and ideas

- Bugs, crashes and feature requests: [open an issue](https://github.com/Amber-PM/Amber/issues/new/choose).
- Security problems: **do not open an issue**. Follow [SECURITY.md](SECURITY.md).
- Questions: [Discord](https://discord.gg/w2nHHADWvF).

For large features or breaking changes, open an issue first so the design can be agreed before you write it.

## Pick a branch

| Your change | Target |
|---|---|
| Bug fix, documentation | `main` |
| Small feature or API that breaks nothing | `minor-next` |
| Breaking change or Big features | `major-next` |

## Set up

Follow the requirements in [BUILDING.md](BUILDING.md), then:

```sh
git clone https://github.com/Amber-PM/Amber.git
cd Amber
composer install
```

## Check your change

CI runs these on every pull request, so run them first:

```sh
vendor/bin/phpunit --bootstrap vendor/autoload.php --fail-on-warning tests/phpunit
```

```sh
vendor/bin/phpstan analyse --memory-limit=2G
```

If you changed anything that generates code (block, item, translation or config constants), regenerate it and commit the result:

```sh
composer update-codegen
```

Format with [PHP-CS-Fixer](https://github.com/PHP-CS-Fixer/PHP-CS-Fixer) using the repository's `.php-cs-fixer.php`.

## Pull requests

- One topic per pull request.
- Say how you tested it. Add PHPUnit tests when you can; for in-game behavior, name the client versions you tried.
- Remember that AmberPM serves many protocols: check older clients when you touch networking, items or blocks.
- Keep the PocketMine-MP plugin API compatible unless the change targets `major-next`.
- Write code, comments and docs in English.
- Contributions are licensed under [LGPL-3.0](LICENSE).

## Where code lives

| Repository | Contents |
|---|---|
| [Amber](https://github.com/Amber-PM/Amber) | Server |
| [BedrockProtocol](https://github.com/Amber-PM/BedrockProtocol) | Packets (`pocketmine\network\mcpe\protocol`) |
| [BedrockData](https://github.com/Amber-PM/BedrockData) | Per-version block, item and recipe data |
| [NetherNet](https://github.com/Amber-PM/NetherNet) | NetherNet transport |
| [PHP-Binaries](https://github.com/Amber-PM/PHP-Binaries) | PHP runtimes |
