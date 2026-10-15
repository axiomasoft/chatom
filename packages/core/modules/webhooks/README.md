# Webhooks module (axiomasoft/chatom)

Signed webhook delivery for chatom, driven by the transactional outbox with retries, redrive and egress profiles.

## Installation

```bash
composer require axiomasoft/chatom
```

## Usage

```bash
php artisan chatom:schema:sync
php artisan migrate
php artisan chatom:relay
php artisan chatom:webhooks:retry
```

## Documentation

https://github.com/axiomasoft/chatom/blob/main/docs/packages/webhooks/index.md

## Changelog

See the repository [CHANGELOG.md](../../../../CHANGELOG.md).

## License

MIT
