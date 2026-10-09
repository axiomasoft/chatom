# pplx-02 — AboutCommand::add (Laravel 13)
- Date: 2026-10-08 · Tool: perplexity-web search
- Query: "Laravel 13 Illuminate\Foundation\Console\AboutCommand::add signature section name closure array; how packages add a section to php artisan about; --only and --json options"

## Answer (verbatim excerpt)
Packages add a section by calling `AboutCommand::add()` from the service provider's `boot()`:
`AboutCommand::add('My Package', fn () => ['Version' => '1.0.0', 'Driver' => config('my-package.driver')]);`
Forms: closure returning array; associative array with closure values; single label/value
`AboutCommand::add('My Package', 'Version', '1.0.0')`. `php artisan about --only=<section>` and `--json`.
Sources: https://laravel.com/docs/13.x/packages ; https://blog.laravel.com/laravel-new-about-command ;
https://github.com/laravel/framework/blob/11.x/src/Illuminate/Foundation/Console/AboutCommand.php

## Primary verification (local vendor, laravel/framework 13.35.0)
`vendor/laravel/framework/src/Illuminate/Foundation/Console/AboutCommand.php:302`
`public static function add(string $section, $data, ?string $value = null)`; signature line 21:
`about {--only= : The section to display} {--json : Output the information as JSON}`.
