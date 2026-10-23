<?php

declare(strict_types=1);

it('preserves the documented review rule for assertions added to contract suites', function (): void {
    $root = dirname(__DIR__, 2);
    // Expected rules come from the preserved baseline, not from the current documentation.
    $rules = [
        'packages/testkit/docs/index.md' => [
            'Stability',
            'a **new assertion** in a contract suite is a minor change only when it enforces an already documented requirement. A new obligation on plugins is a major change, or ships as a separate opt-in suite;',
        ],
        'docs/reference/semver-policy.md' => [
            'Testkit',
            'Adding an assertion to a contract suite is MINOR only when it enforces an already documented requirement (the release note links the documentation). A new obligation on plugins is MAJOR, or ships as a separate opt-in suite.',
        ],
    ];

    foreach ($rules as $file => [$heading, $rule]) {
        $contents = (string) file_get_contents($root.'/'.$file);
        $matched = preg_match('/^## '.preg_quote($heading, '/').'\R(.*?)(?=^## |\z)/ms', $contents, $section);

        expect($matched)->toBe(1)
            ->and($section[1] ?? '')->toContain($rule);
    }
});
