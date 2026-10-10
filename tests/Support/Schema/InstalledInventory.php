<?php

declare(strict_types=1);

namespace Chatom\Tests\Support\Schema;

use InvalidArgumentException;

/**
 * Test-side reading of the installed schema inventory from the Laravel migration repository (D13). A chatom row is
 * `{step_date}_chatom_{space}_{component}_{step_name}`; space slugs, component ids and step names may all contain `_`,
 * so the split needs the known space slugs and component ids. They come from host configuration and the frozen
 * identities, not from the component code, so a component whose package is inactive or removed is still read.
 */
final class InstalledInventory
{
    public const string GRAMMAR = '/^(\d{4}_\d{2}_\d{2}_\d{6})_chatom_([a-z0-9_]+)$/';

    /**
     * @param  list<string>  $spaces  space slugs
     * @param  list<string>  $components  component ids
     */
    public function __construct(private readonly array $spaces, private readonly array $components) {}

    /**
     * @param  list<string>  $journal  migration names
     * @return array<string, array<string, list<string>>> space slug => component id => step ids, sorted
     */
    public function read(array $journal): array
    {
        $inventory = [];

        foreach ($journal as $migration) {
            if (preg_match(self::GRAMMAR, $migration) !== 1) {
                continue;
            }
            ['space' => $space, 'component' => $component, 'step' => $step] = $this->parse($migration);
            $inventory[$space][$component][] = $step;
        }

        ksort($inventory);
        foreach ($inventory as &$components) {
            ksort($components);
            foreach ($components as &$steps) {
                sort($steps);
            }
        }

        return $inventory;
    }

    /** @return array{space: string, component: string, step: string} */
    public function parse(string $migration): array
    {
        if (preg_match(self::GRAMMAR, $migration, $m) !== 1) {
            throw new InvalidArgumentException("[{$migration}] is not a chatom migration name.");
        }
        [, $date, $rest] = $m;
        $candidates = [];

        foreach ($this->spaces as $space) {
            if (! str_starts_with($rest, $space.'_')) {
                continue;
            }
            $afterSpace = substr($rest, strlen($space) + 1);

            foreach ($this->components as $component) {
                if (str_starts_with($afterSpace, $component.'_') && strlen($afterSpace) > strlen($component) + 1) {
                    $candidates[] = ['space' => $space, 'component' => $component, 'step' => $date.'_'.substr($afterSpace, strlen($component) + 1)];
                }
            }
        }

        if (count($candidates) !== 1) {
            throw new InvalidArgumentException(sprintf(
                '[%s] has %d readings for the known spaces and components%s.',
                $migration,
                count($candidates),
                $candidates === [] ? '' : ': '.implode(', ', array_map(static fn (array $c): string => $c['space'].'/'.$c['component'].'/'.$c['step'], $candidates)),
            ));
        }

        return $candidates[0];
    }
}
