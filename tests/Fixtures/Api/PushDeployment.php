<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Api;

use RuntimeException;

/** Host qualification fixture, deliberately not a core fleet detector. */
final class PushDeployment
{
    private array $processes = [];

    public array $drains = [];

    public function start(string $name, string $sha, string $generation, string $mode): void
    {
        $process = proc_open([PHP_BINARY, __DIR__.'/push-writer-process.php', $sha, $generation, $mode], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);

        if (! is_resource($process)) {
            throw new RuntimeException('writer process unavailable');
        }
        stream_set_timeout($pipes[1], 10);
        $this->processes[$name] = ['process' => $process, 'pipes' => $pipes, 'identity' => ['role' => $name, ...$this->read($pipes[1])]];
    }

    public function write(string $name, int $position): array
    {
        if (! isset($this->processes[$name])) {
            throw new RuntimeException('WRITER_DRAINED');
        }
        $pipes = $this->processes[$name]['pipes'];
        fwrite($pipes[0], json_encode(['command' => 'membership', 'locked_position' => $position], JSON_THROW_ON_ERROR)."\n");

        return $this->read($pipes[1]);
    }

    public function inventory(): array
    {
        return array_column($this->processes, 'identity');
    }

    public function activate(string $sha): void
    {
        foreach ($this->inventory() as $identity) {
            if ($identity['artifact_sha'] !== $sha || ! $identity['watermark_aware'] || $identity['mode'] !== 'durable') {
                throw new RuntimeException('DEPLOYMENT_FENCE_NOT_SATISFIED');
            }
        }
    }

    public function drain(string $name): void
    {
        $entry = $this->processes[$name];
        fwrite($entry['pipes'][0], "{\"command\":\"drain\"}\n");
        $receipt = $this->read($entry['pipes'][1]);
        foreach ($entry['pipes'] as $pipe) {
            fclose($pipe);
        }
        $exit = proc_close($entry['process']);

        if ($exit !== 0 || ($receipt['drained'] ?? false) !== true) {
            throw new RuntimeException('WRITER_DRAIN_FAILED');
        }
        $this->drains[] = [...$entry['identity'], ...$receipt, 'exit' => $exit];
        unset($this->processes[$name]);
    }

    public function close(): void
    {
        foreach (array_keys($this->processes) as $name) {
            $this->drain($name);
        }
    }

    private function read($pipe): array
    {
        $line = fgets($pipe);

        if ($line === false) {
            throw new RuntimeException('WRITER_PROTOCOL_FAILED');
        }

        return json_decode($line, true, flags: JSON_THROW_ON_ERROR);
    }
}
