<?php

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Models\Server;
use App\Services\Backup\ResticWrapper;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function initRepoExecutor(array &$executed, mixed $logs = '', mixed $exitCode = 1): ServerExecutor
{
    $executor = Mockery::mock(ServerExecutor::class);

    $logList = is_array($logs) ? array_values($logs) : null;
    $exitList = is_array($exitCode) ? array_values($exitCode) : null;
    $singleLogs = is_array($logs) ? '' : (string) $logs;
    $singleExit = is_array($exitCode) ? (int) ($exitCode[0] ?? 1) : (int) $exitCode;

    $phases = [];
    $phaseCounter = 0;

    $logsFor = static function (int $phase) use ($logList, $singleLogs): string {
        if (is_array($logList)) {
            return (string) ($logList[$phase] ?? '');
        }

        return $singleLogs;
    };

    $exitFor = static function (int $phase) use ($exitList, $singleExit): int {
        if (is_array($exitList)) {
            return (int) ($exitList[$phase] ?? $singleExit);
        }

        return $singleExit;
    };

    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($server, $command) use (&$executed, &$phases, &$phaseCounter, $logsFor, $exitFor): CommandResult {
            $executed[] = $command;

            if (str_starts_with($command, 'docker rm -f')) {
                return new CommandResult(0, '');
            }

            if (str_contains($command, 'docker run -d')) {
                if (preg_match('/--name\s+(\S+)/', $command, $m)) {
                    $phases[$m[1]] = $phaseCounter++;
                }

                return new CommandResult(0, 'container-id');
            }

            $phase = null;
            foreach ($phases as $name => $idx) {
                if (str_contains($command, $name)) {
                    $phase = $idx;
                    break;
                }
            }

            if (str_contains($command, 'docker inspect --format')) {
                $code = $phase === null ? 1 : $exitFor($phase);

                return new CommandResult(0, '{"Running":false,"ExitCode":'.$code.'}');
            }

            if (str_contains($command, 'docker logs')) {
                $log = $phase === null ? '' : $logsFor($phase);

                return new CommandResult(0, $log);
            }

            return new CommandResult(0, '');
        });

    return $executor;
}

it('refuses to initialize over an existing repository with a different password', function (): void {
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10]);

    $server = Server::factory()->create();
    $executed = [];
    $executor = initRepoExecutor($executed, logs: ['ignored', 'Fatal: config file already exists', 'transient backend blip'], exitCode: [1, 1, 1]);
    $wrapper = new ResticWrapper($executor);

    try {
        $wrapper->initIfNeeded($server, ['RESTIC_PASSWORD' => 'secret']);
        $this->fail('Expected RuntimeException was not thrown.');
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toContain('A repository already exists at this path with a different password. A legacy record deleted before the tombstone must use the recovery kit or have the remote repository deleted manually.');
        expect($e->getMessage())->toContain('(Probe error: transient backend blip)');
    }
});

it('proceeds when init refuses but the re-probe succeeds', function (): void {
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10]);

    $server = Server::factory()->create();
    $executed = [];
    $executor = initRepoExecutor($executed, logs: ['ignored', 'Fatal: config file already exists', 'ignored'], exitCode: [1, 1, 0]);
    $wrapper = new ResticWrapper($executor);

    $wrapper->initIfNeeded($server, ['RESTIC_PASSWORD' => 'secret']);

    $initRuns = array_values(array_filter($executed, static fn (string $c): bool => str_contains($c, 'docker run -d') && str_ends_with(trim($c), ' init')));
    expect(count($initRuns))->toBe(1);
});

it('still reports a generic init failure for a fresh path', function (): void {
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10]);

    $server = Server::factory()->create();
    $executed = [];
    $executor = initRepoExecutor($executed, logs: 'permission denied', exitCode: 1);
    $wrapper = new ResticWrapper($executor);

    expect(fn () => $wrapper->initIfNeeded($server, ['RESTIC_PASSWORD' => 'secret']))
        ->toThrow(RuntimeException::class, 'restic init failed with exit code');
});

it('treats a non-repository already exists log as a generic init failure', function (): void {
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10]);

    $server = Server::factory()->create();
    $executed = [];
    $executor = initRepoExecutor($executed, logs: 'Fatal: bucket already exists', exitCode: 1);
    $wrapper = new ResticWrapper($executor);

    expect(fn () => $wrapper->initIfNeeded($server, ['RESTIC_PASSWORD' => 'secret']))
        ->toThrow(RuntimeException::class, 'restic init failed with exit code');
});
