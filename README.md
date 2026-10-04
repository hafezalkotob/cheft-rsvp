# Cheft RSVP 1.0.0

Composer package: `hafezalkotob/cheft-rsvp`.

Requires Cheft module API v1, PHP 8.4+, Laravel 13.17+, SimpleXML and the existing Cheft User / Role / Settings / SmsManager contracts.

See the bundle's `README.fa.md`, `docs/module-standard.fa.md`, `docs/operations.fa.md` and `docs/verification.fa.md` for installation, permissions, SMS template configuration and validation limits.

Do not install this package in an unrelated Laravel application without implementing the Cheft adapter contracts. Discoverable provider: `Hafezalkotob\CheftRsvp\RsvpServiceProvider`.

Commands: `cheft-rsvp:install`, `cheft-rsvp:prune`, `cheft-rsvp:dispatch-pending`.

Tests from the Cheft project root:

```sh
php vendor/bin/phpunit packages/cheft-rsvp/tests/Feature/RsvpTest.php
```

The bundled jsQR source is MIT licensed; its license is in `resources/assets/jsQR-LICENSE.txt`. QR SVG generation is provided by the Composer dependency `endroid/qr-code`.
