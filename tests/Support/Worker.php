<?php

declare(strict_types=1);

namespace Tests\Support;

use PHPUnit\Framework\Assert;
use Symfony\Component\Process\Process;

/** A separate operating system process that makes StockKeeper calls. It runs steps.php. */
final class Worker
{
    public readonly string $name;

    private readonly Process $process;

    /**
     * @param  list<array{string, array<mixed>}>  $steps
     * @param  array<string, mixed>  $options
     */
    public function __construct(string $schema, array $steps, array $options)
    {
        $this->name = 'worker_'.bin2hex(random_bytes(6));
        $this->process = new Process(
            [PHP_BINARY, __DIR__.'/steps.php'],
            env: ['DB_SCHEMA' => $schema, 'DB_APPLICATION_NAME' => $this->name],
            input: json_encode(['steps' => $steps] + $options, JSON_THROW_ON_ERROR),
            timeout: 200,
        );
        $this->process->start();
    }

    /**
     * Waits for the process to finish.
     *
     * @return list<array<string, mixed>>
     */
    public function results(): array
    {
        Assert::assertSame(0, $this->process->wait(), $this->process->getErrorOutput().$this->process->getOutput());

        return array_map(
            fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
            array_values(array_filter(explode("\n", $this->process->getOutput()))),
        );
    }

    /** @return array<string, mixed> */
    public function result(): array
    {
        return $this->results()[0];
    }

    public function hasPaused(): bool
    {
        $this->process->isRunning(); // reads new output

        return str_contains($this->process->getOutput(), 'paused');
    }

    public function hasFinished(): bool
    {
        return ! $this->process->isRunning();
    }

    public function assertStillRunning(): void
    {
        Assert::assertTrue($this->process->isRunning(), 'The worker stopped early: '.$this->process->getErrorOutput().$this->process->getOutput());
    }

    /** SIGKILL, or its Windows equivalent: the process gets no chance to clean up. */
    public function kill(): void
    {
        if ($this->process->isRunning()) {
            $this->process->signal(9);
            $this->process->wait();
        }
    }
}
