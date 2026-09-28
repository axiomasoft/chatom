<?php

declare(strict_types=1);

// Map expected fixtures only. Actual application output always remains unmodified.
try {
    $command = $argv[1] ?? '';
    $directory = dirname(__DIR__).'/tests/Golden';
    $mapFile = null;
    foreach (array_slice($argv, 2) as $argument) {
        if (str_starts_with($argument, '--dir=')) {
            $directory = substr($argument, 6);
        } elseif (str_starts_with($argument, '--map=')) {
            $mapFile = substr($argument, 6);
        } else {
            throw new RuntimeException('Unknown argument: '.$argument);
        }
    }

    if (! in_array($command, ['update', 'apply-map', 'check-map'], true)) {
        throw new RuntimeException('Usage: golden.php update|apply-map|check-map [--dir=<directory>] [--map=<file>]');
    }

    if ($command === 'update') {
        if (getenv('CI') !== false) {
            throw new RuntimeException('Golden writing is forbidden in CI');
        }
        putenv('CHATOM_GOLDEN_UPDATE=1');
        putenv('CHATOM_GOLDEN_DIR='.$directory);
        passthru(PHP_BINARY.' -d memory_limit=1G '.escapeshellarg(dirname(__DIR__).'/vendor/bin/pest').' --testsuite=Golden', $exit);
        exit($exit);
    }
    $map = json_decode(file_get_contents($mapFile ?? $directory.'/rename-map.json'), true, flags: JSON_THROW_ON_ERROR);

    if (($map['schema'] ?? '') !== 'chatom-golden-rename-map/v1') {
        throw new RuntimeException('Invalid rename-map schema');
    }
    $groups = ['keys', 'values', 'tables', 'columns', 'routes', 'event_types'];
    $counts = [];
    foreach ($groups as $group) {
        if (! isset($map[$group]) || ! is_array($map[$group])) {
            throw new RuntimeException('Missing map group '.$group);
        }
        foreach ($map[$group] as $old => $new) {
            if (! is_string($old) || ! is_string($new) || $old === '' || $new === '' || $old === $new) {
                throw new RuntimeException('Invalid map entry '.$group);
            }
            $counts[$group][$old] = 0;
        }
    }
    $rename = function (mixed $value, ?string $field = null) use (&$rename, &$counts, $map, $groups): mixed {
        if (is_array($value)) {
            $out = [];
            foreach ($value as $key => $child) {
                $target = $key;
                foreach (['keys', 'routes', 'event_types'] as $group) {
                    if (is_string($key) && isset($map[$group][$key])) {
                        $target = $map[$group][$key];
                        $counts[$group][$key]++;
                    }
                }

                if (array_key_exists($target, $out)) {
                    throw new RuntimeException('Rename key collision: '.$target);
                }
                $out[$target] = $rename($child, is_string($key) ? $key : null);
            }

            if (! array_is_list($out)) {
                ksort($out);
            }

            return $out;
        }

        if (! is_string($value)) {
            return $value;
        }
        foreach (array_diff($groups, ['keys']) as $group) {
            if (isset($map[$group][$value])) {
                $counts[$group][$value]++;

                return $map[$group][$value];
            }
        }
        // SQL identifiers in index/default expressions and comma-separated constraint columns.
        foreach (['tables', 'columns', ...($field === 'indexdef' ? ['values'] : [])] as $group) {
            if ($map[$group] === []) {
                continue;
            }
            $pattern = '/(?<![A-Za-z0-9_])('.implode('|', array_map(fn (string $key): string => preg_quote($key, '/'), array_keys($map[$group]))).')(?![A-Za-z0-9_])/';
            $value = preg_replace_callback($pattern, function (array $match) use ($group, $map, &$counts): string {
                $counts[$group][$match[1]]++;

                return $map[$group][$match[1]];
            }, $value);
        }

        return $value;
    };
    // Verify the resulting spelling, including entries applied by earlier items.
    $check = function (mixed $value, ?string $field = null) use (&$check, &$counts, $map, $groups): void {
        if (is_array($value)) {
            foreach ($value as $key => $child) {
                foreach (['keys', 'routes', 'event_types'] as $group) {
                    foreach ($map[$group] as $old => $new) {
                        if ($key === $old) {
                            throw new RuntimeException('Unapplied rename-map entry '.$group.'.'.$old);
                        }

                        if ($key === $new) {
                            $counts[$group][$old]++;
                        }
                    }
                }
                $check($child, is_string($key) ? $key : null);
            }

            return;
        }

        if (! is_string($value)) {
            return;
        }
        foreach (array_diff($groups, ['keys']) as $group) {
            foreach ($map[$group] as $old => $new) {
                $embedded = in_array($group, ['tables', 'columns'], true) || ($group === 'values' && $field === 'indexdef');
                $matches = static fn (string $name): bool => $embedded
                    ? preg_match('/(?<![A-Za-z0-9_])'.preg_quote($name, '/').'(?![A-Za-z0-9_])/', $value) === 1
                    : $value === $name;

                if ($matches($old)) {
                    throw new RuntimeException('Unapplied rename-map entry '.$group.'.'.$old);
                }

                if ($matches($new)) {
                    $counts[$group][$old]++;
                }
            }
        }
    };
    $writes = [];
    $targets = [];
    foreach ([$directory.'/manifest.json', ...glob($directory.'/rest/*.json'), ...glob($directory.'/events/*.json'), ...glob($directory.'/schema/*.json')] as $file) {
        $payload = json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);

        if ($command === 'apply-map') {
            $payload = $rename($payload);

            // Key sorting can change first-seen identity order. Preserve identity
            // equivalence while numbering fixture placeholders in the new order.
            $identities = [];
            $renumber = function (mixed $value) use (&$renumber, &$identities): mixed {
                if (is_array($value)) {
                    foreach ($value as $key => $child) {
                        $value[$key] = $renumber($child);
                    }

                    return $value;
                }

                return is_string($value)
                    ? preg_replace_callback('/<id:[1-9][0-9]*>/', static function (array $match) use (&$identities): string {
                        return $identities[$match[0]] ??= '<id:'.(count($identities) + 1).'>';
                    }, $value)
                    : $value;
            };
            $payload = $renumber($payload);

            // SQL queries order schema facts by identifiers, whose spelling changed.
            if (dirname($file) === $directory.'/schema') {
                $orders = [
                    'columns' => ['table_name', 'column_name'],
                    'indexes' => ['tablename', 'indexname'],
                    'constraints' => ['table_name', 'constraint_name', 'constraint_type', 'columns'],
                ];
                foreach ($orders as $section => $fields) {
                    if (isset($payload[$section]) && is_array($payload[$section])) {
                        usort($payload[$section], static fn (array $left, array $right): int => array_map(static fn (string $key): mixed => $left[$key], $fields)
                            <=> array_map(static fn (string $key): mixed => $right[$key], $fields));
                    }
                }
            }
        }
        $check($payload);
        $target = $file;
        foreach (['routes', 'event_types'] as $group) {
            foreach ($map[$group] as $old => $new) {
                if (str_starts_with(basename($file), $old.'.')) {
                    if ($command === 'check-map') {
                        throw new RuntimeException('Unapplied rename-map entry '.$group.'.'.$old);
                    }
                    $target = dirname($file).'/'.$new.substr(basename($file), strlen($old));
                    $counts[$group][$old]++;
                }

                if (str_starts_with(basename($target), $new.'.')) {
                    $counts[$group][$old]++;
                }
            }
        }

        if (isset($targets[$target]) || ($target !== $file && is_file($target))) {
            throw new RuntimeException('Rename file collision: '.$target);
        }
        $targets[$target] = true;
        $writes[] = [$file, $target, $payload];
    }
    foreach ($counts as $group => $entries) {
        foreach ($entries as $old => $count) {
            if ($count === 0) {
                throw new RuntimeException('Dead rename-map entry '.$group.'.'.$old);
            }
            echo $group.'.'.$old.' applied='.$count.PHP_EOL;
        }
    }

    if ($command === 'apply-map') {
        if (getenv('CI') !== false) {
            throw new RuntimeException('Golden writing is forbidden in CI');
        }
        foreach ($writes as [$source, $target, $payload]) {
            // Preserve JSON object/list distinctions, including the empty manifest map.
            if (basename($source) === 'manifest.json') {
                $payload['rest']['exempt'] = (object) $payload['rest']['exempt'];
            }
            file_put_contents($target, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n");

            if ($source !== $target) {
                unlink($source);
            }
        }
    }
    echo 'GOLDEN-MAP '.$command.' green'.PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, 'GOLDEN-MAP: '.$error->getMessage().PHP_EOL);
    exit(1);
}
