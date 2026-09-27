# P02.5 acceptance evidence

LegacyRegistration now owns all seven companion writes into core configuration. Host keyed declarations and existing panel registrations remain untouched; driver defaults change only from the core fallback. Six providers delegate to this temporary internal seam.

Forum/voice configuration files and keys are chatom-forum/chatom-voice, including migrations, source, root/package tests and documentation. Ownership declarations match. Route names and environment variables remain unchanged. Move-map P02.5,new already declares exactly this class; no edit needed.

Validation: PHP 8.4.1 composer check GREEN (Pint/PHPStan/Rector; 1822 passed, 35 expected skips, 8577 assertions). All eight isolated package test/dependency checks GREEN. Architecture 75 passed/186 assertions; LegacyRegistration positive/negative controls 2 passed with the exact fixture path. Golden 82 passed/1328 assertions, one expected PostgreSQL skip; Golden files unchanged. Old config-key grep empty; docs claim gate GREEN (329 fences, 15 claims); git diff --check GREEN. Logs accompany this record.

Fixture excluded from Pint. PHPStan only scans packages/*/src, so no redundant fixture exclusion is needed. Review of the before/after provider methods and config-key diff found no behavioral or route changes beyond the specified config rename. Internal facade is excluded from the frozen public API snapshot by @internal. No dependency constraints changed.

Plan lint has the same five pre-existing foreign findings documented by P02.2; terminal regeneration must introduce none.
