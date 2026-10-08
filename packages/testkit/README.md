# axiomasoft/chatom-testkit

Development-only test harness and contract suites for chatom plugin authors, in PHP and TypeScript.

## Installation

```bash
composer require axiomasoft/chatom-testkit --dev
npm install @axiomasoft/chatom-testkit --save-dev
```

## Usage

```php class=illustrative
use Chatom\Testkit\PackageTestCase;

// Extend PackageTestCase and pass the providers your plugin test needs.
```

See [Testing plugins](https://github.com/axiomasoft/chatom/blob/main/docs/advanced/testing-plugins.md) for provider factories, contract hooks and database isolation.

## Documentation

https://github.com/axiomasoft/chatom/blob/main/docs/packages/testkit/index.md

## Changelog

See [CHANGELOG.md](CHANGELOG.md).

## License

MIT
