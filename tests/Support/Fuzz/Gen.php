<?php

declare(strict_types=1);

namespace Chatom\Tests\Support\Fuzz;

use InvalidArgumentException;

/**
 * Deterministic xorshift32 generator. It does not call mt_srand or mt_rand, so a
 * fixed seed replays the same examples in CI and on a local machine.
 */
final class Gen
{
    private int $state;

    public function __construct(int $seed)
    {
        $this->state = ($seed & 0xFFFFFFFF) === 0 ? 1 : ($seed & 0xFFFFFFFF);
    }

    /**
     * @param  callable(self): mixed  $builder
     * @return array<string, array{0: mixed}>
     */
    public static function cases(int $seed, int $count, callable $builder): array
    {
        $gen = new self($seed);
        $rows = [];

        for ($i = 0; $i < $count; $i++) {
            $rows["seed {$seed} case {$i}"] = [$builder($gen)];
        }

        return $rows;
    }

    public function int(int $min, int $max): int
    {
        if ($min > $max) {
            throw new InvalidArgumentException("int range {$min}..{$max} is empty.");
        }

        $span = ($max - $min) + 1;

        return $min + ($this->step() % $span);
    }

    public function bool(): bool
    {
        return ($this->step() & 1) === 1;
    }

    /**
     * @param  list<mixed>  $values
     */
    public function oneOf(array $values): mixed
    {
        if ($values === []) {
            throw new InvalidArgumentException('oneOf requires at least one value.');
        }

        return $values[$this->int(0, count($values) - 1)];
    }

    public function ipv4Variant(): string
    {
        return $this->oneOf([
            '2130706433',
            '0177.0.0.1',
            '0x7f.1',
            '127.1',
            '127.0.0.1',
            '10.8.1.5',
            '10.9.1.5',
            '93.184.216.34',
            '8.8.8.8',
            '1.1.1.1',
            '169.254.169.254',
            '192.0.2.1',
            '100.100.100.200',
            '168.63.129.16',
            '192.0.0.192',
            '0.0.0.0',
            '224.0.0.1',
            $this->int(1, 223).'.'.$this->int(0, 255).'.'.$this->int(0, 255).'.'.$this->int(1, 254),
        ]);
    }

    public function hostVariant(): string
    {
        return $this->oneOf([
            'hooks.example',
            'example.com',
            'EXAMPLE.COM',
            'example.com.',
            'ex。ample.com',
            'ex．ample.com',
            'xn--e1afmkfd.example',
            'metadata.google.internal',
            'METADATA.GOOGLE.INTERNAL',
            'metadata.goog',
            'metadata.tencentyun.com',
            'instance-data',
            'instance-data.ec2.internal',
            '',
            '[fe80::1%25eth0]',
            '[::ffff:169.254.169.254]',
            '[::ffff:5db8:d822]',
            '[::1.1.1.1]',
            '[::a14:105]',
            '[2606:4700:4700::1111]',
            '[fd00:ec2::254]',
            '[fd20:ce::254]',
            $this->ipv4Variant(),
        ]);
    }

    private function step(): int
    {
        $x = $this->state & 0xFFFFFFFF;
        $x ^= ($x << 13) & 0xFFFFFFFF;
        $x ^= ($x >> 17) & 0xFFFFFFFF;
        $x ^= ($x << 5) & 0xFFFFFFFF;

        if ($x === 0) {
            $x = 1;
        }

        $this->state = $x;

        return $x;
    }
}
