<?php

declare(strict_types=1);

namespace Local;

use RuntimeException;
use Symfony\Component\Process\Process;
use ZipArchive;

/**
 * Runs a private PostgreSQL 16 from .postgres in this folder, so that nothing has to be installed.
 * Windows only. Elsewhere, give the scripts and tests the address of a server.
 */
final class LocalPostgres
{
    private const VERSION = '16.16.0';

    /** Official PostgreSQL binaries, repackaged on Maven Central by the zonky.io project. */
    private const URL = 'https://repo1.maven.org/maven2/io/zonky/test/postgres/embedded-postgres-binaries-windows-amd64/'
        .self::VERSION.'/embedded-postgres-binaries-windows-amd64-'.self::VERSION.'.jar';

    private const SHA256 = 'f9244f7a47415f8b777b6113b59209033de598965340926d992a70dcf3f557ad';

    /** @param  resource  $lock */
    private function __construct(
        public readonly string $url,
        private readonly string $bin,
        private readonly string $data,
        private readonly mixed $lock,
        private bool $running = true,
    ) {}

    /** @param  string  $name  each name has its own data folder, so the demo and the tests can run together */
    public static function start(string $name): self
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            throw new RuntimeException('The bundled PostgreSQL is for Windows only. Set DB_URL (or STOCKGUARD_TEST_DB_URL for the tests) to a PostgreSQL 16 server. See the README.');
        }
        $root = dirname(__DIR__).DIRECTORY_SEPARATOR.'.postgres';
        is_dir($root) || mkdir($root);
        $bin = self::binaries($root).DIRECTORY_SEPARATOR.'bin'.DIRECTORY_SEPARATOR;
        $data = $root.DIRECTORY_SEPARATOR.$name;

        $lock = fopen("{$data}.lock", 'c');
        if ($lock === false || ! flock($lock, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException("The local PostgreSQL '{$name}' is already in use by another terminal.");
        }

        $passwordFile = "{$data}.password";
        if (! is_file("{$data}/PG_VERSION")) {
            file_put_contents($passwordFile, bin2hex(random_bytes(16)));
            self::run([$bin.'initdb', '-D', $data, '-U', 'postgres', '-A', 'scram-sha-256', "--pwfile={$passwordFile}", '-E', 'UTF8', '--locale=C', '--no-sync', '--no-instructions'], 'initdb');
        } elseif ((new Process([$bin.'pg_ctl', 'status', '-D', $data]))->run() === 0) {
            // We hold the lock, so whoever started this one was killed. It is ours to clean up.
            self::run([$bin.'pg_ctl', 'stop', '-D', $data, '-m', 'fast', '-w'], 'pg_ctl stop');
        }

        for ($attempt = 1; ; $attempt++) {
            $port = self::freePort();
            try {
                self::run([
                    $bin.'pg_ctl', 'start', '-w', '-t', '120', '-D', $data, '-l', "{$data}.log",
                    '-o', "-p {$port} -c listen_addresses=127.0.0.1 -c max_connections=40 -c shared_buffers=16MB -c max_wal_size=128MB -c min_wal_size=32MB",
                ], 'pg_ctl start');
                break;
            } catch (RuntimeException $e) {
                // Another program may have taken the port in between.
                $attempt < 3 || throw $e;
            }
        }

        return new self('postgresql://postgres:'.file_get_contents($passwordFile)."@127.0.0.1:{$port}/postgres", $bin, $data, $lock);
    }

    public function stop(): void
    {
        if ($this->running) {
            $this->running = false;
            (new Process([$this->bin.'pg_ctl', 'stop', '-D', $this->data, '-m', 'fast', '-w'], timeout: 60))->run();
            flock($this->lock, LOCK_UN);
        }
    }

    public static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0') ?: throw new RuntimeException('No free port.');
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);

        return $port;
    }

    private static function binaries(string $root): string
    {
        $target = $root.DIRECTORY_SEPARATOR.self::VERSION;
        if (is_file("{$target}/bin/postgres.exe")) {
            return $target;
        }

        fwrite(STDERR, 'Downloading PostgreSQL '.self::VERSION." (24 MB), only this once...\n");
        $jar = "{$root}/download.jar";
        copy(self::URL, $jar) || throw new RuntimeException('Could not download '.self::URL);
        if (! hash_equals(self::SHA256, (string) hash_file('sha256', $jar))) {
            unlink($jar);
            throw new RuntimeException('The PostgreSQL download does not match its checksum.');
        }

        $zip = new ZipArchive;
        $zip->open($jar) === true || throw new RuntimeException("Could not open {$jar}");
        $archive = 'postgres-windows-x86_64.txz';
        $zip->extractTo($root, $archive) || throw new RuntimeException("{$archive} is missing from the download.");
        $zip->close();

        // Unpack next to the target and rename, so that an interrupted run leaves nothing half done.
        $partial = "{$target}.partial";
        is_dir($partial) || mkdir($partial);
        self::run([getenv('SystemRoot').'\\System32\\tar.exe', '-xf', "{$root}/{$archive}", '-C', $partial], 'tar');
        rename($partial, $target);
        unlink($jar);
        unlink("{$root}/{$archive}");

        return $target;
    }

    /** @param  list<string>  $command */
    private static function run(array $command, string $name): void
    {
        $process = new Process($command, timeout: 300);
        // The server outlives pg_ctl and would keep an output pipe open.
        $process->disableOutput();
        $process->run();
        if (! $process->isSuccessful()) {
            throw new RuntimeException("{$name} failed with exit code {$process->getExitCode()}. See .postgres/*.log.");
        }
    }
}
