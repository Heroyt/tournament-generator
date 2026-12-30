# Tournament Generator

A PHP library for describing, scheduling and scoring a tournament of almost any shape.

> [!WARNING]
> **Version 1.0 is in development on this branch and can't be used yet.** It's a new core that isn't compatible with 0.x.
>
> For real use, take version 0.6. Its code and readme are on the branch [`master`](https://github.com/Heroyt/tournament-generator/tree/master).

## Using 0.6

```shell
composer require heroyt/tournament-generator:^0.6
```

- [Documentation](https://heroyt.github.io/tournament-generator/)
- [API reference](https://heroyt.github.io/tournament-generator/api/)

## The way to 1.0

- [What 1.0 will do](https://github.com/Heroyt/tournament-generator/issues/10)
- [Design](docs/dev/design-1.0.md) and [decision records](docs/adr)
- [Glossary](GLOSSARY.md)

## Working on 1.0

You need PHP 8.4 or newer.

```shell
composer install
composer test      # PHPUnit
composer phpstan   # PHPStan at its highest level
composer cs        # code style, "composer cbf" fixes it
```

GitHub Actions runs the same three checks on every push to `1.x` and on every pull request against it.

## License

[MIT](LICENSE)
