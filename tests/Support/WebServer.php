<?php

declare(strict_types=1);

namespace Tests\Support;

use Local\LocalPostgres;
use RuntimeException;
use Symfony\Component\Process\Process;

/** One PHP web server process. It answers one request at a time, so the tests start several. */
final class WebServer
{
    private Process $process;

    private int $port;

    public function __construct(private readonly string $schema)
    {
        $this->start();
    }

    /** The name of this server's connections in pg_stat_activity. */
    public function name(): string
    {
        return "web_{$this->port}";
    }

    public function url(string $path): string
    {
        return "http://127.0.0.1:{$this->port}{$path}";
    }

    public function waitUntilReady(): void
    {
        $deadline = microtime(true) + 100;
        while (@file_get_contents($this->url('/health')) === false) {
            if (! $this->process->isRunning()) {
                $this->start(); // another program took the port first
            }
            if (microtime(true) > $deadline) {
                throw new RuntimeException('The web server did not start: '.$this->process->getErrorOutput());
            }
            usleep(50_000);
        }
    }

    public function kill(): void
    {
        if ($this->process->isRunning()) {
            $this->process->signal(9);
            $this->process->wait();
        }
    }

    private function start(): void
    {
        $this->port = LocalPostgres::freePort();
        $this->process = new Process(
            [PHP_BINARY, '-S', "127.0.0.1:{$this->port}", base_path('vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php')],
            public_path(),
            ['DB_SCHEMA' => $this->schema, 'DB_APPLICATION_NAME' => $this->name()],
            timeout: null,
        );
        $this->process->start();
    }
}
