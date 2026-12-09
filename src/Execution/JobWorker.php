<?php

declare(strict_types=1);

namespace Cowprod\DevMcp\Execution;

use Cowprod\DevMcp\Audit\AuditLogger;
use Cowprod\DevMcp\Project\ProjectRegistry;
use Cowprod\DevMcp\Security\PathGuard;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

final class JobWorker
{
    public function __construct(
        private readonly ProjectRegistry $projects,
        private readonly FileJobStore $store,
        private readonly AuditLogger $audit,
        private readonly string $target = 'local',
        private readonly int $pollMicroseconds = 100000,
        private readonly ?\Closure $androidDevices = null,
    ) {
    }

    public function runOnce(): bool
    {
        $job = $this->store->claimNext($this->target);
        if ($job === null) {
            return false;
        }

        $projectLock = $this->store->acquireProjectLock($job->projectId);

        try {
            $mail = $job->actionId === \Cowprod\DevMcp\Notification\TestMail::ACTION;
            $project = $mail && isset($job->arguments['_deployment']) ? null : $this->projects->get($job->projectId);
            $action = $mail ? null : $project->getAction($job->actionId);

            if (($action?->target ?? 'local') !== $job->target || $job->target !== $this->target) {
                $this->store->finish(
                    $job->id,
                    'failed',
                    null,
                    'Target du job incohérent avec le manifest ou le worker',
                );
                $this->audit->append([
                    'event' => 'job_target_mismatch',
                    'job_id' => $job->id,
                    'project' => $job->projectId,
                    'action' => $job->actionId,
                    'target' => $job->target,
                    'worker_target' => $this->target,
                ]);

                return true;
            }

            $environment = ['DEVMCP_JOB_ID'=>$job->id, 'DEVMCP_PROJECT_ID'=>$job->projectId];
            if ($mail) {
                $arguments = \Cowprod\DevMcp\Notification\TestMail::arguments(array_diff_key($job->arguments, ['_deployment' => true]));
                $cwd = $project?->root ?? dirname(__DIR__, 2);
                $argv = ['/usr/bin/php', dirname(__DIR__, 2) . '/bin/devmcp-mail-test',
                    $arguments['recipient'], $arguments['subject'], $arguments['html_path']];
                if (isset($arguments['text_path'])) {
                    $argv[] = $arguments['text_path'];
                }
                $environment['DEVMCP_MAIL_DEPLOYMENT'] = $job->arguments['_deployment'] ?? false;
                $timeout = 150;
            } else {
                $cwd = PathGuard::resolveDirectory($project->root, $action->cwd);
                $argv = $action->buildArgv($job->arguments);
                $timeout = $action->timeoutSeconds;
            }
            \Cowprod\DevMcp\Android\ConnectedDevices::assertAction($job->actionId,$job->arguments,$this->androidDevices);
            $process = new Process($argv, $cwd, $environment, null, null);
            $started = hrtime(true) / 1_000_000_000;

            try {
                $process->start();
                $this->store->setPid($job->id, $process->getPid());

                $this->audit->append([
                    'event' => 'job_started',
                    'job_id' => $job->id,
                    'project' => $job->projectId,
                    'action' => $job->actionId,
                    'target' => $job->target,
                    'pid' => $process->getPid(),
                ]);

                while ($process->isRunning()) {
                    $this->drain($job->id, $process);

                    $current = $this->store->get($job->id);
                    if ($current->cancelRequested) {
                        $process->stop(1.0);
                        $this->drain($job->id, $process);
                        $this->finish($job, 'cancelled', $process->getExitCode());

                        return true;
                    }

                    $elapsed = (hrtime(true) / 1_000_000_000) - $started;
                    if ($elapsed > $timeout) {
                        $process->stop(1.0);
                        $this->drain($job->id, $process);
                        $this->finish(
                            $job,
                            'timed_out',
                            $process->getExitCode(),
                            "Timeout après {$timeout} s",
                        );

                        return true;
                    }

                    usleep($this->pollMicroseconds);
                }

                $this->drain($job->id, $process);
                $exitCode = $process->getExitCode();
                $this->finish(
                    $job,
                    $exitCode === 0 ? 'succeeded' : 'failed',
                    $exitCode,
                );

                return true;
            } catch (Throwable $exception) {
                if ($process->isRunning()) {
                    $process->stop(1.0);
                }

                $this->drain($job->id, $process);
                $this->finish(
                    $job,
                    'failed',
                    $process->getExitCode(),
                    $exception->getMessage(),
                );

                return true;
            }
        } catch (Throwable $exception) {
            $this->store->finish(
                $job->id,
                'failed',
                null,
                $exception->getMessage(),
            );
            $this->audit->append([
                'event' => 'job_finished',
                'job_id' => $job->id,
                'project' => $job->projectId,
                'action' => $job->actionId,
                'target' => $job->target,
                'status' => 'failed',
                'exit_code' => null,
            ]);

            return true;
        } finally {
            $this->store->releaseProjectLock($projectLock);
        }
    }

    public function runForever(int $idleMicroseconds = 250000): never
    {
        while (true) {
            if (!$this->runOnce()) {
                usleep($idleMicroseconds);
            }
        }
    }

    private function drain(string $jobId, Process $process): void
    {
        try {
            foreach ($process->getIterator(Process::ITER_NON_BLOCKING) as $type => $chunk) {
                if ($chunk === '') {
                    break;
                }

                if ($type === Process::OUT) {
                    $this->store->appendOutput($jobId, 'stdout', $chunk);
                } elseif ($type === Process::ERR) {
                    $this->store->appendOutput($jobId, 'stderr', $chunk);
                }
            }
        } catch (Throwable $exception) {
            if (!$process->isStarted()) {
                return;
            }

            throw new RuntimeException('Impossible de lire la sortie du job', previous: $exception);
        }
    }

    private function finish(
        JobRecord $job,
        string $status,
        ?int $exitCode,
        ?string $error = null,
    ): void {
        $finished = $this->store->finish($job->id, $status, $exitCode, $error);

        $this->audit->append([
            'event' => 'job_finished',
            'job_id' => $job->id,
            'project' => $job->projectId,
            'action' => $job->actionId,
            'target' => $job->target,
            'status' => $finished->status,
            'exit_code' => $finished->exitCode,
        ]);
    }
}
