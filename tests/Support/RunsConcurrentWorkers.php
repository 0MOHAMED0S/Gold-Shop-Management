<?php

namespace Tests\Support;

trait RunsConcurrentWorkers
{
    /**
     * Spawn child PHP CLI processes held at a synchronized barrier, release simultaneously, and decode JSON results.
     *
     * @param  array<int, array<int, string>>  $commands
     * @param  array<int, string>  $readyFiles
     * @return array<int, array<string, mixed>>
     */
    protected function runBarrierWorkers(array $commands, array $readyFiles, string $goFile): array
    {
        $procs = [];
        $pipesList = [];

        foreach ($commands as $args) {
            $cmd = implode(' ', array_map('escapeshellarg', array_merge([PHP_BINARY], $args)));
            $descriptors = [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ];
            $proc = proc_open($cmd, $descriptors, $pipes, base_path());
            $this->assertIsResource($proc);
            fclose($pipes[0]);
            $procs[] = $proc;
            $pipesList[] = $pipes;
        }

        $deadline = microtime(true) + 15.0;
        foreach ($readyFiles as $readyFile) {
            while (! file_exists($readyFile)) {
                if (microtime(true) > $deadline) {
                    $this->fail('Timed out waiting for concurrent worker barrier readiness.');
                }
                usleep(5000);
            }
        }

        file_put_contents($goFile, 'GO');

        $outputs = [];
        foreach ($procs as $i => $proc) {
            $stdout = stream_get_contents($pipesList[$i][1]);
            $stderr = stream_get_contents($pipesList[$i][2]);
            fclose($pipesList[$i][1]);
            fclose($pipesList[$i][2]);
            $exitCode = proc_close($proc);
            $this->assertSame(0, $exitCode, "Worker exited with {$exitCode}. STDOUT: {$stdout} | STDERR: {$stderr}");
            $decoded = json_decode((string) $stdout, true);
            $this->assertIsArray($decoded, "Invalid worker JSON output: {$stdout} | STDERR: {$stderr}");
            $outputs[] = $decoded;
        }

        return $outputs;
    }

    protected function removeBarrierDir(string $barrierDir): void
    {
        foreach (glob($barrierDir.'/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($barrierDir);
    }
}
