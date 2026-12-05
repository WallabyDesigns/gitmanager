<?php

namespace App\Services;

use App\Models\AuditIssue;
use App\Models\Deployment;
use App\Models\Project;
use App\Models\User;
use App\Services\Concerns\ManagesDependencies;
use App\Services\Concerns\ManagesGitWorkingTree;
use App\Services\Concerns\ManagesPreviewBuilds;
use App\Services\Concerns\ManagesRemoteDeployments;
use App\Services\Concerns\RunsProcesses;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Process\Process;

class DeploymentService
{
    use ManagesDependencies;
    use ManagesGitWorkingTree;
    use ManagesPreviewBuilds;
    use ManagesRemoteDeployments;
    use RunsProcesses;

    private ?Deployment $activeDeployment = null;

    private int $lastOutputCount = 0;

    private float $lastStreamAt = 0.0;

    private int $processCounter = 0;

    private ?bool $autoDeployRevisionColumnsAvailable = null;

    private ?bool $updatesBehindCountColumnAvailable = null;

    public function __construct(
        private readonly HealthCheckService $healthCheckService,
        private readonly PermissionService $permissionService,
        private readonly LaravelDeploymentCheckService $laravelDeploymentCheckService,
    ) {}

    protected function resolveProcessTimeout(): int
    {
        return (int) config('gitmanager.deployments.process_timeout', config('gitmanager.process_timeout', 900));
    }

    public function checkHealth(Project $project, bool $log = false, bool $notifyOnFailure = false): string
    {
        return $this->healthCheckService->checkHealth($project, $log, $notifyOnFailure);
    }

    public function flushHealthNotifications(): void
    {
        $this->healthCheckService->flushHealthNotifications();
    }

    /**
     * @return array{status: string, message: string, parent?: string}
     */
    public function checkPathPermissions(string $path): array
    {
        return $this->permissionService->checkPathPermissions($path);
    }

    public function checkForUpdates(Project $project): bool
    {
        $project->refresh();

        if (! $project->repo_url) {
            $project->last_checked_at = now();
            $project->updates_checked_at = now();
            $project->updates_available = false;
            $this->recordUpdatesBehindCount($project, 0);
            $this->clearAutoDeployBlockForNewRevision($project, null);
            $project->save();

            return false;
        }

        $repoPath = $this->resolveRepoPath($project);
        $branch = trim((string) ($project->default_branch ?: 'main'));

        $this->runProcess(['git', '-C', $repoPath, 'fetch', '--all', '--prune']);
        $head = $this->tryRevParse($repoPath);
        $remote = trim($this->runProcess([
            'git',
            '-C',
            $repoPath,
            'rev-parse',
            'origin/'.$branch,
        ])->getOutput());

        $hasUpdates = $head !== $remote;
        $project->last_checked_at = now();
        $project->updates_checked_at = now();
        $project->updates_available = $hasUpdates;
        $this->recordUpdatesBehindCount($project, $hasUpdates ? $this->countRemoteCommitsAhead($repoPath, $head, $branch) : 0);
        $this->recordLatestRemoteRevision($project, $remote);
        $project->save();

        return $hasUpdates;
    }

    private function countRemoteCommitsAhead(string $repoPath, ?string $head, string $branch): int
    {
        if (trim((string) $head) === '') {
            return 0;
        }

        $process = $this->runProcess([
            'git',
            '-C',
            $repoPath,
            'rev-list',
            '--count',
            'HEAD..origin/'.$branch,
        ], throwOnFailure: false);

        $count = (int) trim($process->getOutput());

        return max(0, $count);
    }

    private function recordUpdatesBehindCount(Project $project, int $count): void
    {
        if (! $this->hasUpdatesBehindCountColumn()) {
            return;
        }

        $project->updates_behind_count = max(0, $count);
    }

    private function hasUpdatesBehindCountColumn(): bool
    {
        if ($this->updatesBehindCountColumnAvailable !== null) {
            return $this->updatesBehindCountColumnAvailable;
        }

        try {
            return $this->updatesBehindCountColumnAvailable = Schema::hasColumn('projects', 'updates_behind_count');
        } catch (\Throwable) {
            return $this->updatesBehindCountColumnAvailable = false;
        }
    }

    private function recordLatestRemoteRevision(Project $project, ?string $remoteHash): void
    {
        if (! $this->hasAutoDeployRevisionColumns()) {
            return;
        }

        $remoteHash = trim((string) $remoteHash);
        $project->latest_remote_hash = $remoteHash !== '' ? $remoteHash : null;
        $this->clearAutoDeployBlockForNewRevision($project, $remoteHash);
    }

    private function clearAutoDeployBlockForNewRevision(Project $project, ?string $remoteHash): void
    {
        if (! $this->hasAutoDeployRevisionColumns()) {
            return;
        }

        $blockedHash = trim((string) $project->auto_deploy_blocked_hash);
        $remoteHash = trim((string) $remoteHash);
        if ($blockedHash !== '' && $blockedHash !== $remoteHash) {
            $project->auto_deploy_blocked_hash = null;
            $project->auto_deploy_blocked_at = null;
        }
    }

    /**
     * Keep a rollback in place until the remote branch advances beyond the
     * revision that was active when the rollback was performed.
     */
    public function pauseAutoDeployUntilRevisionChanges(Project $project, ?string $revision): bool
    {
        if (! $this->hasAutoDeployRevisionColumns()) {
            return false;
        }

        $revision = trim((string) $revision);
        if ($revision === '') {
            return false;
        }

        $project->auto_deploy_blocked_hash = $revision;
        $project->auto_deploy_blocked_at = now();
        $project->save();

        return true;
    }

    private function hasAutoDeployRevisionColumns(): bool
    {
        if ($this->autoDeployRevisionColumnsAvailable !== null) {
            return $this->autoDeployRevisionColumnsAvailable;
        }

        try {
            return $this->autoDeployRevisionColumnsAvailable = Schema::hasColumns('projects', [
                'latest_remote_hash',
                'auto_deploy_blocked_hash',
                'auto_deploy_blocked_at',
            ]);
        } catch (\Throwable) {
            return $this->autoDeployRevisionColumnsAvailable = false;
        }
    }

    public function releaseStaleRunningDeployments(?int $graceSeconds = null): void
    {
        $grace = $graceSeconds ?? (int) config('gitmanager.deployments.stale_seconds', 3600);
        if ($grace <= 0) {
            return;
        }

        $cutoff = now()->subSeconds($grace);
        $stale = Deployment::query()
            ->where('status', 'running')
            ->whereNotNull('started_at')
            ->where('started_at', '<', $cutoff)
            ->get();

        foreach ($stale as $deployment) {
            $message = 'Marked failed after exceeding '.$grace.' seconds without completion.';
            $deployment->status = 'failed';
            $deployment->finished_at = now();
            $deployment->output_log = trim(($deployment->output_log ? $deployment->output_log."\n" : '').$message);
            $deployment->save();

            if ($deployment->project_id) {
                Project::query()
                    ->where('id', $deployment->project_id)
                    ->update([
                        'last_error_message' => $message,
                        'last_checked_at' => now(),
                    ]);
            }
        }
    }

    public function forceStop(Project $project, ?User $user = null, string $reason = 'Deployment manually stopped.'): int
    {
        $running = Deployment::query()
            ->where('project_id', $project->id)
            ->where('status', 'running')
            ->get();

        if ($running->isEmpty()) {
            return 0;
        }

        $now = now();
        foreach ($running as $deployment) {
            $deployment->status = 'failed';
            $deployment->finished_at = $now;
            $deployment->output_log = trim(($deployment->output_log ? $deployment->output_log."\n" : '').$reason);
            $deployment->save();
        }

        $project->last_error_message = $reason;
        $project->last_checked_at = $now;
        $project->save();

        return $running->count();
    }

    public function deploy(Project $project, ?User $user = null, bool $allowDirty = false, bool $ignorePermissionsLock = false): Deployment
    {
        $project->refresh();

        if ($project->permissions_locked && ! $project->ftp_enabled && ! $project->ssh_enabled && ! $ignorePermissionsLock) {
            $message = 'Permissions need fixing before deployments can run.';
            if ($project->permissions_issue_message) {
                $message .= ' '.$project->permissions_issue_message;
            }

            $deployment = Deployment::create([
                'project_id' => $project->id,
                'triggered_by' => $user?->id,
                'action' => 'deploy',
                'status' => 'failed',
                'started_at' => now(),
                'finished_at' => now(),
                'output_log' => $message,
            ]);

            $project->last_error_message = $message;
            $project->last_checked_at = now();
            $project->save();

            return $deployment;
        }

        if ($project->ssh_enabled) {
            return $this->deployOverSsh($project, $user);
        }

        $repoPath = $this->resolveRepoPath($project);
        $executionPath = $this->resolveExecutionPath($project, $repoPath);

        $deployment = Deployment::create([
            'project_id' => $project->id,
            'triggered_by' => $user?->id,
            'action' => 'deploy',
            'status' => 'running',
            'started_at' => now(),
            'pid' => getmypid(),
        ]);
        $this->beginDeploymentStream($deployment);

        $output = [];
        $permissionsStep = false;
        $forceStaged = false;
        $previousHealthOk = $project->health_status === 'ok';
        $autoRollbackAttempted = false;

        while (true) {
            $fromHash = null;
            $toHash = null;
            $stashed = false;

            try {
                if (! $allowDirty) {
                    $stashed = $this->stashIfDirty($repoPath, $output);
                }

                $fromHash = $this->tryRevParse($repoPath);
                $this->runProcess(['git', '-C', $repoPath, 'fetch', '--all', '--prune'], $output);
                $branch = trim((string) ($project->default_branch ?: 'main'));
                $output[] = 'Deploy branch: '.$branch.'.';
                $remoteHash = trim($this->runProcess([
                    'git',
                    '-C',
                    $repoPath,
                    'rev-parse',
                    'origin/'.$branch,
                ], $output)->getOutput());

                if ($fromHash && $fromHash === $remoteHash) {
                    if ($this->shouldRunInitialDeployTasks($project)) {
                        $output[] = 'No updates detected. Running initial setup tasks.';
                        $this->resetToRemote($project, $repoPath, $branch, $output, $allowDirty);
                        $this->warnIfEnvTracked($repoPath, $output);
                        $this->applyProjectSeeds($project, $executionPath, $output);
                        $this->laravelDeploymentCheckService->run($project, $executionPath, $output);
                        $this->ensureProjectHtaccess($project, $executionPath, $output);

                        $ftpPlan = $this->planFtpOnlyDependencySync($project, $executionPath, $output);
                        $allowFtpOnlyFreshSqliteMigrations = $this->allowsFtpOnlyFreshSqliteMigrations($project, $executionPath);

                        if (! $permissionsStep && ! $forceStaged && $this->permissionService->needsPermissionFix($project, $executionPath)) {
                            $output[] = 'Permission issues detected. Running Fix Permissions.';
                            $this->permissionService->attemptFixPermissions($project, $executionPath, $output, false);
                            $permissionsStep = true;
                            $forceStaged = true;
                            $output[] = 'Continuing with staged installs after permissions step.';
                        }

                        $this->runWithSingleRetry(function () use ($project, $executionPath, &$output, &$forceStaged, $ftpPlan, $allowFtpOnlyFreshSqliteMigrations): void {
                            if ($project->run_composer_install) {
                                if ($ftpPlan['skipComposerInstall'] ?? false) {
                                    $output[] = 'FTP-only pipeline: skipping composer install (manifests unchanged).';
                                } else {
                                    $this->runComposerCommandWithFallback(
                                        $executionPath,
                                        $output,
                                        'Composer install',
                                        ['composer', 'install', '--no-dev', '--optimize-autoloader'],
                                        $forceStaged
                                    );
                                }
                            }

                            if ($project->run_npm_install) {
                                if ($ftpPlan['skipNpmInstall'] ?? false) {
                                    $output[] = 'FTP-only pipeline: skipping npm install (manifests unchanged).';
                                } else {
                                    $this->runNpmInstallWithFallback(
                                        $executionPath,
                                        $output,
                                        'Npm install',
                                        $this->npmInstallCommand($executionPath),
                                        $forceStaged
                                    );
                                }
                            }

                            $this->maybeRunPythonRequirements($project, $executionPath, $output);

                            if ($project->run_build_command && $project->build_command) {
                                $this->runBuildCommandWithNpmRecovery($project, $executionPath, $output);
                            }

                            if ($project->run_test_command && $project->test_command) {
                                $this->logStep($output, 'Test command', $executionPath, $project->test_command);
                                $this->runTestCommand($project, $project->test_command, $executionPath, $output);
                            }

                            $this->maybeRunLaravelMigrations($project, $executionPath, $output, $allowFtpOnlyFreshSqliteMigrations);
                            $this->maybeRunLaravelClearCache($project, $output);
                        }, $output, 'Initial deploy tasks', function (\Throwable $exception) use (&$output): bool {
                            return ! $this->permissionService->isPermissionError($exception, $output);
                        });

                        $this->maybeSyncFtp($project, $executionPath, $output, $ftpPlan['excludePaths'] ?? [], null, $allowFtpOnlyFreshSqliteMigrations);
                        $this->maybeRunSshCommands($project, $output);

                        if ($stashed) {
                            $this->restoreStashOrReset($repoPath, $output, $fromHash ?? 'HEAD');
                        }

                        $deployment->status = 'success';
                        $deployment->from_hash = $fromHash;
                        $deployment->to_hash = $fromHash;
                        $this->appendWorkflowOutput($deployment, $project, $output);
                        $deployment->output_log = implode("\n", $output);
                        $deployment->finished_at = now();
                        $deployment->save();

                        $project->last_deployed_at = now();
                        $project->last_deployed_hash = $fromHash;
                        $project->last_error_message = null;
                        $project->updates_available = false;
                        $project->updates_checked_at = now();
                        $project->last_checked_at = now();
                        $project->save();

                        $this->endDeploymentStream();

                        return $deployment;
                    }

                    $deployment->status = 'success';
                    $deployment->from_hash = $fromHash;
                    $deployment->to_hash = $fromHash;
                    $this->appendWorkflowOutput($deployment, $project, $output);
                    $deployment->output_log = implode("\n", $output);
                    $deployment->finished_at = now();
                    $deployment->save();

                    $project->last_checked_at = now();
                    $project->save();

                    $this->endDeploymentStream();

                    return $deployment;
                }

                $this->runStagingChecks($project, $repoPath, $remoteHash, $output);

                $this->resetToRemote($project, $repoPath, $branch, $output, $allowDirty);

                $toHash = trim($this->runProcess(['git', '-C', $repoPath, 'rev-parse', 'HEAD'], $output)->getOutput());

                $this->warnIfEnvTracked($repoPath, $output);
                $this->applyProjectSeeds($project, $executionPath, $output);
                $this->laravelDeploymentCheckService->run($project, $executionPath, $output);
                $this->ensureProjectHtaccess($project, $executionPath, $output);

                $ftpPlan = $this->planFtpOnlyDependencySync($project, $executionPath, $output);

                if (! $project->ftp_enabled || $project->ssh_enabled) {
                    $diffSkips = $this->diffBasedSkips($repoPath, $fromHash, $toHash, $executionPath, $output);
                    $ftpPlan['skipComposerInstall'] = $diffSkips['skipComposerInstall'];
                    $ftpPlan['skipNpmInstall'] = $diffSkips['skipNpmInstall'];
                }

                if (! $permissionsStep && ! $forceStaged && $this->permissionService->needsPermissionFix($project, $executionPath)) {
                    $output[] = 'Permission issues detected. Running Fix Permissions.';
                    $this->permissionService->attemptFixPermissions($project, $executionPath, $output, false);
                    $permissionsStep = true;
                    $forceStaged = true;
                    $output[] = 'Continuing with staged installs after permissions step.';
                }

                $this->runWithSingleRetry(function () use ($project, $executionPath, &$output, &$forceStaged, $ftpPlan): void {
                    if ($project->run_composer_install) {
                        if ($ftpPlan['skipComposerInstall'] ?? false) {
                            $output[] = 'FTP-only pipeline: skipping composer install (manifests unchanged).';
                        } else {
                            $this->runComposerCommandWithFallback(
                                $executionPath,
                                $output,
                                'Composer install',
                                ['composer', 'install', '--no-dev', '--optimize-autoloader'],
                                $forceStaged
                            );
                        }
                    }

                    if ($project->run_npm_install) {
                        if ($ftpPlan['skipNpmInstall'] ?? false) {
                            $output[] = 'FTP-only pipeline: skipping npm install (manifests unchanged).';
                        } else {
                            $this->runNpmInstallWithFallback(
                                $executionPath,
                                $output,
                                'Npm install',
                                $this->npmInstallCommand($executionPath),
                                $forceStaged
                            );
                        }
                    }

                    $this->maybeRunPythonRequirements($project, $executionPath, $output);

                    if ($project->run_build_command && $project->build_command) {
                        $this->runBuildCommandWithNpmRecovery($project, $executionPath, $output);
                    }

                    if ($project->run_test_command && $project->test_command) {
                        $this->logStep($output, 'Test command', $executionPath, $project->test_command);
                        $this->runTestCommand($project, $project->test_command, $executionPath, $output);
                    }

                    $this->maybeRunLaravelMigrations($project, $executionPath, $output);
                    $this->maybeRunLaravelClearCache($project, $output);
                }, $output, 'Post-deploy tasks', function (\Throwable $exception) use (&$output): bool {
                    return ! $this->permissionService->isPermissionError($exception, $output);
                });

                $ftpChangedFiles = $this->shouldUseDirectFtpSync($project, $executionPath, $ftpPlan)
                    ? $this->changedFilesForFtpSync($repoPath, $fromHash, $toHash, $output)
                    : null;
                $this->maybeSyncFtp($project, $executionPath, $output, $ftpPlan['excludePaths'] ?? [], $ftpChangedFiles);
                $this->maybeRunSshCommands($project, $output);

                if ($stashed) {
                    $this->restoreStashOrReset($repoPath, $output, $toHash ?? 'HEAD');
                }

                $deployment->status = 'success';
                $deployment->from_hash = $fromHash;
                $deployment->to_hash = $toHash;
                $this->appendWorkflowOutput($deployment, $project, $output);
                $deployment->output_log = implode("\n", $output);
                $deployment->finished_at = now();
                $deployment->save();

                $project->last_deployed_at = now();
                $project->last_deployed_hash = $toHash;
                $project->last_error_message = null;
                $project->updates_available = false;
                $project->updates_checked_at = now();
                $project->last_checked_at = now();
                $project->save();

                $this->endDeploymentStream();

                return $deployment;
            } catch (\Throwable $exception) {
                if ($fromHash) {
                    $this->runProcess(['git', '-C', $repoPath, 'reset', '--hard', $fromHash], $output, null, false);
                }

                if ($stashed) {
                    $this->restoreStashOrReset($repoPath, $output, $fromHash ?? 'HEAD');
                }

                if (! $permissionsStep && $this->permissionService->isPermissionError($exception, $output)) {
                    $output[] = 'Permission error detected. Running Fix Permissions.';
                    $this->permissionService->attemptFixPermissions($project, $executionPath, $output, false);
                    $permissionsStep = true;
                    $forceStaged = true;
                    $output[] = 'Retrying deployment using staged installs.';

                    continue;
                }

                if ($previousHealthOk && ! $autoRollbackAttempted) {
                    $autoRollbackAttempted = true;
                    $output[] = 'Deployment failed. Checking health status for rollback.';
                    $currentHealth = $this->healthCheckService->checkHealth($project);
                    if ($currentHealth !== 'ok') {
                        $rollbackTarget = $project->last_deployed_hash ?: $fromHash;
                        if ($rollbackTarget) {
                            $output[] = 'Health check failed after deploy. Attempting rollback.';
                            try {
                                $rollbackDeployment = $this->rollback($project, $user, $rollbackTarget);
                                $output[] = $rollbackDeployment->status === 'success'
                                    ? 'Auto-rollback completed successfully.'
                                    : 'Auto-rollback failed. See rollback log for details.';
                            } catch (\Throwable $rollbackException) {
                                $output[] = 'Auto-rollback failed: '.$rollbackException->getMessage();
                            }
                        } else {
                            $output[] = 'Auto-rollback skipped: no previous deployment available.';
                        }
                    } else {
                        $output[] = 'Health check still passing; no rollback required.';
                    }
                }

                $deployment->status = 'failed';
                $deployment->from_hash = $fromHash;
                $deployment->to_hash = $toHash;
                $output[] = $exception->getMessage();
                $this->appendWorkflowOutput($deployment, $project, $output);
                $deployment->output_log = trim(implode("\n", $output));
                $deployment->finished_at = now();
                $deployment->save();

                $this->endDeploymentStream();
                $project->last_error_message = $exception->getMessage();
                $project->last_checked_at = now();
                $project->save();

                return $deployment;
            }
        }

        return $deployment;
    }

    public function rollback(Project $project, ?User $user = null, ?string $targetHash = null): Deployment
    {
        $project->refresh();

        if ($project->permissions_locked && ! $project->ftp_enabled && ! $project->ssh_enabled) {
            $message = 'Permissions need fixing before rollbacks can run.';
            if ($project->permissions_issue_message) {
                $message .= ' '.$project->permissions_issue_message;
            }

            $deployment = Deployment::create([
                'project_id' => $project->id,
                'triggered_by' => $user?->id,
                'action' => 'rollback',
                'status' => 'failed',
                'started_at' => now(),
                'finished_at' => now(),
                'output_log' => $message,
            ]);

            $project->last_error_message = $message;
            $project->last_checked_at = now();
            $project->save();

            return $deployment;
        }

        if ($project->ssh_enabled) {
            return $this->rollbackOverSsh($project, $user, $targetHash);
        }

        $repoPath = $this->resolveRepoPath($project);
        $executionPath = $this->resolveExecutionPath($project, $repoPath);

        $deployment = Deployment::create([
            'project_id' => $project->id,
            'triggered_by' => $user?->id,
            'action' => 'rollback',
            'status' => 'running',
            'started_at' => now(),
            'pid' => getmypid(),
        ]);
        $this->beginDeploymentStream($deployment);

        $output = [];
        $attempts = 0;

        while ($attempts < 2) {
            $attempts++;
            $fromHash = null;
            $toHash = $targetHash;
            $stashed = false;

            try {
                $stashed = $this->stashIfDirty($repoPath, $output);
                $fromHash = trim($this->runProcess(['git', '-C', $repoPath, 'rev-parse', 'HEAD'], $output)->getOutput());

                if (! $toHash) {
                    $previous = $project->deployments()
                        ->where('action', 'deploy')
                        ->where('status', 'success')
                        ->whereNotNull('to_hash')
                        ->where('to_hash', '!=', $fromHash)
                        ->orderByDesc('started_at')
                        ->first();

                    if (! $previous) {
                        throw new \RuntimeException('No previous successful deployment found to rollback to.');
                    }

                    $toHash = $previous->to_hash;
                }

                $preservePath = $this->snapshotPreservePaths($project, $repoPath, $output);
                try {
                    $this->runProcess(['git', '-C', $repoPath, 'reset', '--hard', $toHash], $output);
                } finally {
                    $this->restorePreservedPaths($repoPath, $preservePath, $output);
                }

                $ftpPlan = $this->planFtpOnlyDependencySync($project, $executionPath, $output);

                $this->runWithSingleRetry(function () use ($project, $executionPath, &$output, $ftpPlan): void {
                    if ($project->run_composer_install) {
                        if ($ftpPlan['skipComposerInstall'] ?? false) {
                            $output[] = 'FTP-only pipeline: skipping composer install (manifests unchanged).';
                        } else {
                            $this->runComposerCommandWithFallback(
                                $executionPath,
                                $output,
                                'Composer install',
                                ['composer', 'install', '--no-dev', '--optimize-autoloader']
                            );
                        }
                    }

                    if ($project->run_npm_install) {
                        if ($ftpPlan['skipNpmInstall'] ?? false) {
                            $output[] = 'FTP-only pipeline: skipping npm install (manifests unchanged).';
                        } else {
                            $this->runNpmInstallWithFallback(
                                $executionPath,
                                $output,
                                'Npm install',
                                $this->npmInstallCommand($executionPath)
                            );
                        }
                    }

                    $this->maybeRunPythonRequirements($project, $executionPath, $output);

                    if ($project->run_build_command && $project->build_command) {
                        $this->runBuildCommandWithNpmRecovery($project, $executionPath, $output);
                    }

                    $this->maybeRunLaravelClearCache($project, $output);
                }, $output, 'Post-rollback tasks');

                $ftpChangedFiles = $this->shouldUseDirectFtpSync($project, $executionPath, $ftpPlan)
                    ? $this->changedFilesForFtpSync($repoPath, $fromHash, $toHash, $output)
                    : null;
                $this->maybeSyncFtp($project, $executionPath, $output, $ftpPlan['excludePaths'] ?? [], $ftpChangedFiles);
                $this->maybeRunSshCommands($project, $output);

                if ($stashed) {
                    $this->restoreStashOrReset($repoPath, $output, $toHash ?? 'HEAD');
                }

                $deployment->status = 'success';
                $deployment->from_hash = $fromHash;
                $deployment->to_hash = $toHash;
                if ($this->pauseAutoDeployUntilRevisionChanges($project, $fromHash)) {
                    $output[] = 'Automatic deployments are paused until a new remote revision is detected.';
                }
                $this->appendWorkflowOutput($deployment, $project, $output);
                $deployment->output_log = implode("\n", $output);
                $deployment->finished_at = now();
                $deployment->save();

                $project->last_deployed_at = now();
                $project->last_deployed_hash = $toHash;
                $project->last_error_message = null;
                $project->save();

                $this->endDeploymentStream();

                return $deployment;
            } catch (\Throwable $exception) {
                if ($fromHash) {
                    $this->runProcess(['git', '-C', $repoPath, 'reset', '--hard', $fromHash], $output, null, false);
                }

                if ($stashed) {
                    $this->restoreStashOrReset($repoPath, $output, $fromHash ?? 'HEAD');
                }

                if ($attempts < 2) {
                    $output[] = 'Rollback failed. Retrying once.';

                    continue;
                }

                $deployment->status = 'failed';
                $deployment->from_hash = $fromHash;
                $deployment->to_hash = $toHash;
                $this->appendWorkflowOutput($deployment, $project, $output);
                $deployment->output_log = trim(implode("\n", $output)."\n".$exception->getMessage());
                $deployment->finished_at = now();
                $deployment->save();

                $this->endDeploymentStream();
                $project->last_error_message = $exception->getMessage();
                $project->save();
            }
        }

        return $deployment;
    }

    /**
     * @return array<int, array{hash: string, short: string, author: string, date: string, message: string}>
     */
    public function getRecentCommits(Project $project, int $limit = 3): array
    {
        $repoPath = $this->getRepoPathIfExists($project);
        if (! $repoPath) {
            return [];
        }

        $output = [];
        $process = $this->runProcess([
            'git',
            '-C',
            $repoPath,
            'log',
            '-n',
            (string) $limit,
            '--pretty=format:%H|%h|%an|%ad|%s',
            '--date=iso',
        ], $output, null, false);

        if (! $process->isSuccessful()) {
            return [];
        }

        $lines = array_filter(array_map('trim', explode("\n", $process->getOutput())));
        $commits = [];
        foreach ($lines as $line) {
            [$hash, $short, $author, $date, $message] = array_pad(explode('|', $line, 5), 5, '');
            if ($hash === '') {
                continue;
            }
            $commits[] = [
                'hash' => $hash,
                'short' => $short ?: substr($hash, 0, 7),
                'author' => $author,
                'date' => $date,
                'message' => $message,
            ];
        }

        return $commits;
    }

    public function getCurrentHead(Project $project): ?string
    {
        $repoPath = $this->getRepoPathIfExists($project);
        if (! $repoPath) {
            return null;
        }

        return $this->tryRevParse($repoPath);
    }

    /**
     * @return array{dirty: bool, files: array<int, string>}
     */
    public function getWorkingTreeChanges(Project $project): array
    {
        $repoPath = $this->resolveRepoPath($project);
        $output = [];
        $status = $this->getWorkingTreeStatus($repoPath, $output);

        return [
            'dirty' => $status !== '',
            'files' => $this->parseGitStatusFiles($status),
        ];
    }

    /**
     * @param  array<int, string>  $output
     * @return array<int, string>|null
     */
    private function changedFilesForFtpSync(string $repoPath, ?string $fromHash, ?string $toHash, array &$output): ?array
    {
        $fromHash = trim((string) $fromHash);
        $toHash = trim((string) $toHash);
        if ($fromHash === '' || $toHash === '' || $fromHash === $toHash) {
            return null;
        }

        $process = $this->runProcess([
            'git',
            '-C',
            $repoPath,
            'diff',
            '--name-only',
            '--diff-filter=ACMRT',
            $fromHash.'..'.$toHash,
            '--',
        ], $output, null, false);

        if (! $process->isSuccessful()) {
            $output[] = 'FTPS direct file sync unavailable: unable to determine changed files.';

            return null;
        }

        $files = [];
        foreach (preg_split('/\r?\n/', trim($process->getOutput())) ?: [] as $file) {
            $file = trim(str_replace('\\', '/', $file));
            if ($file === '') {
                continue;
            }

            if (is_file(rtrim($repoPath, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $file))) {
                $files[] = $file;
            }
        }

        $files = array_values(array_unique($files));
        $output[] = 'FTPS direct file sync found '.count($files).' changed tracked file(s).';

        return $files;
    }

    /**
     * @param  array{skipComposerInstall?: bool, skipNpmInstall?: bool}  $ftpPlan
     */
    private function shouldUseDirectFtpSync(Project $project, string $executionPath, array $ftpPlan): bool
    {
        if ($project->run_build_command && trim((string) $project->build_command) !== '') {
            return false;
        }

        if ($project->run_composer_install && ! (bool) ($ftpPlan['skipComposerInstall'] ?? false)) {
            return false;
        }

        if ($project->run_npm_install && ! (bool) ($ftpPlan['skipNpmInstall'] ?? false)) {
            return false;
        }

        if ($project->project_type === 'python' && is_file($executionPath.DIRECTORY_SEPARATOR.'requirements.txt')) {
            return false;
        }

        return true;
    }

    /**
     * @param  array<int, string>|null  $paths
     * @return array{status: string, branch?: string|null, output?: array<int, string>}
     */
    public function commitAndPush(Project $project, string $message, ?array $paths = null): array
    {
        $repoPath = $this->resolveRepoPath($project);
        $output = [];

        $status = $this->getWorkingTreeStatus($repoPath, $output);
        if ($status === '') {
            return ['status' => 'clean'];
        }

        $branch = trim($this->runProcess([
            'git',
            '-C',
            $repoPath,
            'rev-parse',
            '--abbrev-ref',
            'HEAD',
        ], $output)->getOutput());

        if ($branch === '' || $branch === 'HEAD') {
            throw new \RuntimeException('Unable to determine the current branch for this project.');
        }

        $paths = $paths ? array_values(array_filter(array_map('trim', $paths), fn ($path) => $path !== '')) : [];
        if ($paths) {
            $this->runProcess(array_merge(['git', '-C', $repoPath, 'add', '--'], $paths), $output);
        } else {
            $this->runProcess(['git', '-C', $repoPath, 'add', '-A'], $output);
        }

        $commit = $this->runProcess([
            'git',
            '-C',
            $repoPath,
            'commit',
            '-m',
            $message,
        ], $output, null, false);

        if (! $commit->isSuccessful()) {
            return ['status' => 'no-commit', 'branch' => $branch, 'output' => $output];
        }

        $this->runProcess(['git', '-C', $repoPath, 'push', 'origin', $branch], $output);

        return ['status' => 'pushed', 'branch' => $branch, 'output' => $output];
    }

    /**
     * @return array<int, string>
     */
    private function parseGitStatusFiles(string $status): array
    {
        if ($status === '') {
            return [];
        }

        $files = [];
        foreach (preg_split('/\r?\n/', $status) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }

            $path = trim(substr($line, 3));
            if ($path === '') {
                continue;
            }

            if (str_contains($path, ' -> ')) {
                $parts = explode(' -> ', $path);
                $path = trim(end($parts));
            }

            $path = str_replace(['\\', '/'], DIRECTORY_SEPARATOR, $path);
            $files[] = $path;
        }

        return array_values(array_unique($files));
    }

    // ──────────────────────────────────────────────────────────────────
    //  Streaming
    // ──────────────────────────────────────────────────────────────────

    private function beginDeploymentStream(Deployment $deployment): void
    {
        $this->activeDeployment = $deployment;
        $this->lastOutputCount = 0;
        $this->lastStreamAt = microtime(true);
        $this->processCounter = 0;
        $this->activeDeployment->output_log = '';
        $this->activeDeployment->save();
    }

    private function endDeploymentStream(): void
    {
        $this->activeDeployment = null;
        $this->lastOutputCount = 0;
        $this->lastStreamAt = 0.0;
    }

    private function maybeStreamOutput(array $output, bool $force = false): void
    {
        if (! $this->activeDeployment) {
            return;
        }

        $count = count($output);
        if (! $force) {
            if ($count === $this->lastOutputCount) {
                return;
            }

            $now = microtime(true);
            if (($count - $this->lastOutputCount) < 5 && ($now - $this->lastStreamAt) < 2.0) {
                return;
            }

            $this->lastStreamAt = $now;
        } else {
            $this->lastStreamAt = microtime(true);
        }

        $this->lastOutputCount = $count;
        $this->activeDeployment->output_log = implode("\n", $output);
        $this->activeDeployment->save();
    }

    // ──────────────────────────────────────────────────────────────────
    //  Maintenance action lifecycle
    // ──────────────────────────────────────────────────────────────────

    private function runMaintenanceAction(
        Project $project,
        ?User $user,
        string $action,
        callable $callback,
        bool $runClearCache = false,
        bool $syncFtp = false,
        bool $resolveAuditIssues = true,
    ): Deployment {
        $project->refresh();

        $repoPath = $this->resolveRepoPath($project);
        $executionPath = $this->resolveExecutionPath($project, $repoPath);

        $deployment = Deployment::create([
            'project_id' => $project->id,
            'triggered_by' => $user?->id,
            'action' => $action,
            'status' => 'running',
            'started_at' => now(),
            'pid' => getmypid(),
        ]);
        $this->beginDeploymentStream($deployment);

        $output = [];

        try {
            $callback($executionPath, $output);
            if ($runClearCache) {
                $this->maybeRunLaravelClearCache($project, $output);
            }
            if ($syncFtp) {
                $this->maybeSyncFtp($project, $executionPath, $output);
            }

            if ($resolveAuditIssues) {
                $this->resolveDependencyAuditIssuesForAction($project, $action, $output);
            }

            $deployment->status = 'success';
            $deployment->output_log = implode("\n", $output);
            $deployment->finished_at = now();
            $deployment->save();

            $project->last_error_message = null;
            $project->save();
            $this->endDeploymentStream();
        } catch (\Throwable $exception) {
            $deployment->status = 'failed';
            $deployment->output_log = trim(implode("\n", $output)."\n".$exception->getMessage());
            $deployment->finished_at = now();
            $deployment->save();

            $project->last_error_message = $exception->getMessage();
            $project->save();
            $this->endDeploymentStream();
        }

        return $deployment;
    }

    /**
     * @param  array<int, string>  $output
     */
    private function resolveDependencyAuditIssuesForAction(Project $project, string $action, array &$output): void
    {
        $tools = $this->auditToolsResolvedByAction($project, $action);
        if ($tools === []) {
            return;
        }

        foreach ($tools as $tool) {
            try {
                $issues = AuditIssue::query()
                    ->where('project_id', $project->id)
                    ->where('tool', $tool)
                    ->where('status', 'open')
                    ->get();

                if ($issues->isEmpty()) {
                    continue;
                }

                $summary = $this->dependencyAuditResolutionSummary($tool, $action);
                foreach ($issues as $issue) {
                    $issue->status = 'resolved';
                    $issue->fix_summary = $summary;
                    $issue->remaining_count = 0;
                    $issue->resolved_at = now();
                    $issue->last_seen_at = now();
                    $issue->save();
                }

                $label = $tool === 'npm' ? 'Npm' : ucfirst($tool);
                $count = $issues->count();
                $output[] = $count === 1
                    ? 'Resolved 1 open '.$label.' audit issue.'
                    : 'Resolved '.$count.' open '.$label.' audit issues.';
            } catch (\Throwable $exception) {
                $output[] = 'Warning: unable to resolve '.$tool.' audit issues: '.$exception->getMessage();
            }
        }
    }

    /**
     * @return array<int, string>
     */
    private function auditToolsResolvedByAction(Project $project, string $action): array
    {
        return match ($action) {
            'composer_install', 'composer_update' => ['composer'],
            'npm_install', 'npm_update', 'npm_audit_fix', 'npm_audit_fix_force' => ['npm'],
            'dependency_update' => array_values(array_filter([
                $project->run_composer_install ? 'composer' : null,
                $project->run_npm_install ? 'npm' : null,
            ])),
            default => [],
        };
    }

    private function dependencyAuditResolutionSummary(string $tool, string $action): string
    {
        return match ($action) {
            'composer_install' => 'Composer install completed successfully.',
            'composer_update' => 'Composer update completed successfully.',
            'npm_install' => 'Npm install completed successfully.',
            'npm_update' => 'Npm update completed successfully.',
            'npm_audit' => 'Npm audit completed successfully.',
            'npm_audit_fix' => 'Npm audit fix completed successfully.',
            'npm_audit_fix_force' => 'Npm audit fix --force completed successfully.',
            'dependency_update' => ($tool === 'npm' ? 'Npm' : 'Composer').' dependency update completed successfully.',
            default => ucfirst($tool).' dependency action completed successfully.',
        };
    }

    // ──────────────────────────────────────────────────────────────────
    //  Staging checks
    // ──────────────────────────────────────────────────────────────────

    private function runStagingChecks(Project $project, string $repoPath, ?string $hash, array &$output): void
    {
        if (! $this->stagingEnabled() || ! $hash) {
            return;
        }

        $base = rtrim((string) config('gitmanager.deploy_staging.path', storage_path('app/deploy-staging')), DIRECTORY_SEPARATOR);
        if ($base === '') {
            return;
        }
        if (! $this->isAbsolutePath($base)) {
            $base = base_path($base);
        }

        $stageRoot = $base.DIRECTORY_SEPARATOR.$project->id;
        $stagePath = $stageRoot.DIRECTORY_SEPARATOR.now()->format('Ymd_His');
        $output[] = 'Running staged deployment checks.';

        if (! is_dir($stageRoot)) {
            mkdir($stageRoot, 0775, true);
        }

        try {
            if (is_dir($stagePath)) {
                $this->runProcess(['git', '-C', $repoPath, 'worktree', 'remove', '--force', $stagePath], $output, null, false);
                $this->deleteDirectory($stagePath);
            }

            $this->runProcess(['git', '-C', $repoPath, 'worktree', 'add', '--force', $stagePath, $hash], $output);

            // Ignored environment files do not travel into a Git worktree.
            // FTP recovery must happen before Composer scripts/build/test boot.
            $this->prepareFtpStagingEnvironment($project, $repoPath, $stagePath, $output);

            $this->runWithSingleRetry(function () use ($project, $stagePath, &$output): void {
                $this->laravelDeploymentCheckService->run($project, $stagePath, $output, $this->shouldUseFtpWorkspace($project));
                if ($project->run_composer_install) {
                    $this->runComposerCommandWithFallback(
                        $stagePath,
                        $output,
                        'Staging composer install',
                        ['composer', 'install', '--no-dev', '--optimize-autoloader']
                    );
                }

                if ($project->run_npm_install) {
                    $this->runNpmInstallWithFallback(
                        $stagePath,
                        $output,
                        'Staging npm install',
                        $this->npmInstallCommand($stagePath)
                    );
                }

                $this->maybeRunPythonRequirements($project, $stagePath, $output);

                if ($project->run_build_command && $project->build_command) {
                    $this->runBuildCommandWithNpmRecovery($project, $stagePath, $output, 'Staging build command');
                }

                if ($project->run_test_command && $project->test_command) {
                    $this->logStep($output, 'Staging test command', $stagePath, $project->test_command);
                    $this->runTestCommand($project, $project->test_command, $stagePath, $output);
                }
            }, $output, 'Staged deploy checks');

            $output[] = 'Staged deployment checks passed.';
        } finally {
            try {
                $this->runProcess(['git', '-C', $repoPath, 'worktree', 'remove', '--force', $stagePath], $output, null, false);
            } finally {
                // Attempt filesystem cleanup even if Git cannot be launched.
                $this->deleteDirectory($stagePath);
            }
        }
    }

    /**
     * @param  array<int, string>  $output
     */
    private function ensureProjectHtaccess(Project $project, string $executionPath, array &$output): void
    {
        $projectType = trim((string) ($project->project_type ?? ''));

        if (! is_dir($executionPath)) {
            return;
        }

        $path = $executionPath.DIRECTORY_SEPARATOR.'.htaccess';
        $label = 'Project .htaccess';

        if (is_file($path)) {
            $contents = @file_get_contents($path);
            if ($contents !== false && trim($contents) !== '') {
                $output[] = $label.' exists.';

                return;
            }

            $output[] = $label.' exists but is empty. Recreating.';
        } elseif (file_exists($path)) {
            throw new \RuntimeException($label.' exists but is not a file: '.$path);
        } else {
            $output[] = $label.' missing. Creating.';
        }

        $template = $this->basicHtaccessTemplate($projectType);
        if (trim($template) === '') {
            $output[] = 'No .htaccess template available. Skipping.';

            return;
        }

        $directory = dirname($path);
        $this->permissionService->ensureWritableDirectory($directory, $output, 'Project root directory');
        if (! is_dir($directory) || ! is_writable($directory)) {
            throw new \RuntimeException('Project root directory is not writable: '.$directory);
        }

        if (@file_put_contents($path, $template) === false) {
            throw new \RuntimeException('Unable to write '.$label.' at '.$path);
        }

        @chmod($path, 0664);
        $output[] = 'Created '.$label.'.';
    }

    /**
     * @param  array<int, string>  $output
     */
    private function maybeRunPythonRequirements(Project $project, string $executionPath, array &$output): void
    {
        if (trim((string) ($project->project_type ?? '')) !== 'python') {
            return;
        }

        $requirementsPath = $executionPath.DIRECTORY_SEPARATOR.'requirements.txt';
        if (! is_file($requirementsPath)) {
            $output[] = 'Python requirements.txt not found. Skipping Python dependency install.';

            return;
        }

        if ($project->ftp_enabled && ! $project->ssh_enabled) {
            $output[] = 'Python dependency install skipped for FTP-only deployment. Enable SSH deployment to install requirements on the target host.';

            return;
        }

        $venvPath = $executionPath.DIRECTORY_SEPARATOR.'.venv';
        if (! is_dir($venvPath)) {
            $this->runPythonCommandWithFallback(
                $executionPath,
                $output,
                'Python virtual environment setup',
                [
                    ['python3', '-m', 'venv', '.venv'],
                    ['python', '-m', 'venv', '.venv'],
                    ['py', '-3', '-m', 'venv', '.venv'],
                ]
            );
        } else {
            $output[] = 'Python virtual environment detected at .venv.';
        }

        $venvPython = $this->pythonVenvBinary($executionPath);
        if ($venvPython !== null) {
            $this->runProjectProcess([$venvPython, '-m', 'pip', 'install', '--upgrade', 'pip'], $output, $executionPath);
            $this->runProjectProcess([$venvPython, '-m', 'pip', 'install', '-r', 'requirements.txt'], $output, $executionPath);

            return;
        }

        $output[] = 'Python virtualenv binary not found, falling back to system Python pip.';
        $this->runPythonCommandWithFallback(
            $executionPath,
            $output,
            'Python pip upgrade',
            [
                ['python3', '-m', 'pip', 'install', '--upgrade', 'pip'],
                ['python', '-m', 'pip', 'install', '--upgrade', 'pip'],
                ['py', '-3', '-m', 'pip', 'install', '--upgrade', 'pip'],
            ]
        );
        $this->runPythonCommandWithFallback(
            $executionPath,
            $output,
            'Python requirements install',
            [
                ['python3', '-m', 'pip', 'install', '-r', 'requirements.txt'],
                ['python', '-m', 'pip', 'install', '-r', 'requirements.txt'],
                ['py', '-3', '-m', 'pip', 'install', '-r', 'requirements.txt'],
            ]
        );
    }

    /**
     * @param  array<int, string>  $output
     * @param  array<int, array<int, string>>  $commands
     */
    private function runPythonCommandWithFallback(string $workingPath, array &$output, string $label, array $commands): void
    {
        $lastMessage = null;

        foreach ($commands as $command) {
            try {
                $this->runProjectProcess($command, $output, $workingPath);

                return;
            } catch (\Throwable $exception) {
                $lastMessage = $exception->getMessage();
                $output[] = $label.' attempt failed: '.$this->formatCommand($command);
            }
        }

        throw new \RuntimeException($label.' failed. '.($lastMessage ?? 'No supported Python runtime was found.'));
    }

    private function pythonVenvBinary(string $executionPath): ?string
    {
        $candidates = [
            $executionPath.DIRECTORY_SEPARATOR.'.venv'.DIRECTORY_SEPARATOR.'bin'.DIRECTORY_SEPARATOR.'python',
            $executionPath.DIRECTORY_SEPARATOR.'.venv'.DIRECTORY_SEPARATOR.'Scripts'.DIRECTORY_SEPARATOR.'python.exe',
            $executionPath.DIRECTORY_SEPARATOR.'.venv'.DIRECTORY_SEPARATOR.'Scripts'.DIRECTORY_SEPARATOR.'python',
        ];

        foreach ($candidates as $candidate) {
            if (is_file($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    private function basicHtaccessTemplate(string $projectType): string
    {
        return app(HtaccessTemplateService::class)->forProjectType($projectType);
    }

    private function stagingEnabled(): bool
    {
        return (bool) config('gitmanager.deploy_staging.enabled', true);
    }

    private function shouldRunInitialDeployTasks(Project $project): bool
    {
        if ($project->last_deployed_at || $project->last_deployed_hash) {
            return false;
        }

        return (bool) (
            $project->run_composer_install
            || $project->run_npm_install
            || $project->run_build_command
            || $project->run_test_command
            || ($project->project_type ?? '') === 'laravel'
            || ($project->project_type ?? '') === 'python'
        );
    }

    // ──────────────────────────────────────────────────────────────────
    //  Workflow integration
    // ──────────────────────────────────────────────────────────────────

    private function appendWorkflowOutput(Deployment $deployment, Project $project, array &$output): void
    {
        try {
            $messages = app(WorkflowService::class)->handleDeployment($deployment, $project);
            foreach ($messages as $message) {
                $output[] = $message;
            }
        } catch (\Throwable $exception) {
            $output[] = 'Workflow notifications failed: '.$exception->getMessage();
        }
    }

    // ──────────────────────────────────────────────────────────────────
    //  Path resolution
    // ──────────────────────────────────────────────────────────────────

    private function resolveRepoPath(Project $project): string
    {
        $localPath = trim((string) $project->local_path);
        $repoPath = '';

        if ($this->shouldUseFtpWorkspace($project)) {
            // In FTP-only mode, local_path is the remote project subdirectory
            // under the configured FTP root. Builds and git operations run
            // from the managed FTP workspace.
            $repoPath = $this->ensureFtpWorkspace($project);
        } elseif ($localPath !== '' && $this->isPathWritableForGit($localPath)) {
            $this->ensurePath($localPath);
            $repoPath = $localPath;
        } else {
            $this->ensurePath($localPath);
            $repoPath = $localPath;
        }

        if (! is_dir($repoPath.DIRECTORY_SEPARATOR.'.git')) {
            if (! $project->repo_url) {
                throw new \RuntimeException('Repository URL is required to initialize git for this project.');
            }

            app(RepositoryBootstrapper::class)->bootstrap($project, $repoPath);
        }

        if (! is_dir($repoPath.DIRECTORY_SEPARATOR.'.git')) {
            throw new \RuntimeException('No git repository found at: '.$repoPath);
        }

        return $repoPath;
    }

    private function shouldUseFtpWorkspace(Project $project): bool
    {
        return (bool) $project->ftp_enabled && ! $project->ssh_enabled;
    }

    private function ensureFtpWorkspace(Project $project): string
    {
        $path = $this->ftpWorkspacePath($project);
        $this->ensurePath($path);

        return $path;
    }

    private function ftpWorkspacePath(Project $project): string
    {
        $root = trim((string) config('gitmanager.ftp.workspace_path', storage_path('app/ftp-workspaces')));
        if ($root === '') {
            $root = storage_path('app/ftp-workspaces');
        }
        if (! $this->isAbsolutePath($root)) {
            $root = base_path($root);
        }
        $root = rtrim($root, DIRECTORY_SEPARATOR);

        return $root.DIRECTORY_SEPARATOR.$project->id;
    }

    private function isPathWritableForGit(string $path): bool
    {
        if ($path === '') {
            return false;
        }

        if (is_dir($path)) {
            if (! is_writable($path)) {
                return false;
            }

            $gitDir = $path.DIRECTORY_SEPARATOR.'.git';
            if (is_dir($gitDir) && ! is_writable($gitDir)) {
                return false;
            }

            return true;
        }

        $parent = $this->permissionService->closestExistingParent($path);

        return $parent !== null && is_writable($parent);
    }

    private function resolveExecutionPath(Project $project, string $repoPath): string
    {
        $laravelRoot = $this->findLaravelRoot($repoPath);
        if ($laravelRoot) {
            return $laravelRoot;
        }

        $ftpWorkspacePath = $this->ftpWorkspacePath($project);
        $usingFtpWorkspace = $this->shouldUseFtpWorkspace($project)
            && rtrim($repoPath, DIRECTORY_SEPARATOR) === rtrim($ftpWorkspacePath, DIRECTORY_SEPARATOR);

        if (! $usingFtpWorkspace) {
            $laravelRoot = $this->findLaravelRoot($project->local_path);
            if ($laravelRoot) {
                return $laravelRoot;
            }
        }

        return $repoPath;
    }

    private function getRepoPathIfExists(Project $project): ?string
    {
        if ($this->shouldUseFtpWorkspace($project)) {
            $workspace = $this->ftpWorkspacePath($project);
            if (is_dir($workspace.DIRECTORY_SEPARATOR.'.git')) {
                return $workspace;
            }
        }

        $localPath = trim((string) $project->local_path);
        if ($localPath !== '' && is_dir($localPath.DIRECTORY_SEPARATOR.'.git')) {
            return $localPath;
        }

        if (! $this->shouldUseFtpWorkspace($project)) {
            return null;
        }

        $workspace = $this->ftpWorkspacePath($project);

        return is_dir($workspace.DIRECTORY_SEPARATOR.'.git') ? $workspace : null;
    }

    // ──────────────────────────────────────────────────────────────────
    //  File system utilities
    // ──────────────────────────────────────────────────────────────────

    private function ensurePath(string $path): void
    {
        if (is_dir($path)) {
            return;
        }

        if (! @mkdir($path, 0775, true) && ! is_dir($path)) {
            if ($this->permissionService->attemptPrivilegedPathCreate($path)) {
                return;
            }
            throw new \RuntimeException('Project path not found or not writable: '.$path);
        }
    }

    private function createTempPath(string $root, string $prefix): string
    {
        $base = $root.DIRECTORY_SEPARATOR.'.gwm-staging';
        $this->ensurePath($base);

        return $base.DIRECTORY_SEPARATOR.$prefix.'-'.date('YmdHis').'-'.substr(bin2hex(random_bytes(4)), 0, 8);
    }

    private function swapDirectory(string $source, string $destination, array &$output, string $label): void
    {
        $backup = null;
        $destinationParent = dirname($destination);
        if (! is_dir($destinationParent)) {
            $this->ensurePath($destinationParent);
        }

        if (is_dir($destination)) {
            $backup = $destination.'-gwm-backup-'.date('YmdHis');
            if (! @rename($destination, $backup)) {
                throw new \RuntimeException('Unable to move existing '.$label.' out of the way.');
            }
        }

        if (! @rename($source, $destination)) {
            if ($backup && is_dir($backup)) {
                @rename($backup, $destination);
            }
            throw new \RuntimeException('Unable to replace '.$label.' after staged install.');
        }

        if ($backup && is_dir($backup)) {
            $this->deleteDirectory($backup);
        }

        $output[] = 'Replaced '.$label.' using staged install.';
    }

    private function deleteDirectory(string $path): void
    {
        if (! is_dir($path)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($iterator as $item) {
            if ($item->isDir()) {
                $this->removeDirectoryEntry($item->getPathname());
            } else {
                $pathname = $item->getPathname();
                if (! @unlink($pathname) && (is_dir($pathname) || $this->isDirectoryLink($pathname))) {
                    $this->removeDirectoryEntry($pathname);
                }
            }
        }

        $this->removeDirectoryEntry($path);
    }

    private function removeDirectoryEntry(string $path): void
    {
        $isDirectoryLink = $this->isDirectoryLink($path);
        if (@rmdir($path) || ! is_dir($path)) {
            if (! $isDirectoryLink) {
                return;
            }
        }

        if ($isDirectoryLink && ! file_exists($path) && @readlink($path) === false) {
            return;
        }

        if (PHP_OS_FAMILY !== 'Windows') {
            return;
        }

        $process = new Process([
            'cmd',
            '/c',
            'rmdir',
            str_replace('/', '\\', $path),
        ]);
        $process->setTimeout(30);
        $process->run();
    }

    private function isDirectoryLink(string $path): bool
    {
        return PHP_OS_FAMILY === 'Windows' && @readlink($path) !== false;
    }

    private function copyPath(string $source, string $destination): void
    {
        if (is_link($source)) {
            return;
        }

        if (is_dir($source)) {
            if (! is_dir($destination)) {
                mkdir($destination, 0775, true);
            }

            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::SELF_FIRST
            );

            foreach ($iterator as $item) {
                if ($item->isLink()) {
                    continue;
                }

                $relative = $iterator->getSubPathname();
                $relative = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $relative);
                $target = $destination.DIRECTORY_SEPARATOR.$relative;

                if ($item->isDir()) {
                    if (! is_dir($target)) {
                        mkdir($target, 0775, true);
                    }

                    continue;
                }

                $targetDir = dirname($target);
                if (! is_dir($targetDir)) {
                    mkdir($targetDir, 0775, true);
                }
                copy($item->getPathname(), $target);
            }

            return;
        }

        $targetDir = dirname($destination);
        if (! is_dir($targetDir)) {
            mkdir($targetDir, 0775, true);
        }
        copy($source, $destination);
    }

    /**
     * @param  array<int, string>  $output
     */
    private function prepareFtpStagingEnvironment(Project $project, string $repoPath, string $stagePath, array &$output): void
    {
        if (! $this->shouldUseFtpWorkspace($project)) {
            return;
        }

        $stageEnv = $stagePath.DIRECTORY_SEPARATOR.'.env';
        if (file_exists($stageEnv) || is_link($stageEnv)) {
            return;
        }

        $workspaceEnv = $repoPath.DIRECTORY_SEPARATOR.'.env';
        if (! file_exists($workspaceEnv) && ! is_link($workspaceEnv)) {
            // Keep explicit setup configuration ahead of remote recovery.
            $seedPath = app(ProjectSeedService::class)->seedPath($project, '.env');
            $seed = is_file($seedPath) && ! is_link($seedPath) ? @file_get_contents($seedPath) : false;
            if (is_string($seed) && trim($seed) !== '' && $this->writeMissingImportedFile($workspaceEnv, $seed, '.env', $output)) {
                @unlink($seedPath);
                $output[] = 'Applied .env seed from setup configuration.';
            }
            $this->applyRemoteFtpSeedsIfMissing($project, $repoPath, $output, ['.env']);
        }

        if (! is_file($workspaceEnv) || is_link($workspaceEnv)) {
            $output[] = 'FTP staging .env is unavailable; normal deployment validation still applies.';

            return;
        }
        $contents = @file_get_contents($workspaceEnv);
        if ($contents === false || trim($contents) === '') {
            $output[] = 'FTP workspace .env is unreadable or empty; it was not replaced.';

            return;
        }
        if ($this->writeMissingImportedFile($stageEnv, $contents, '.env', $output)) {
            $output[] = 'Prepared .env for FTP staging. Staging commands can access the configured production services.';
        }
    }

    /** Create exclusively: an existing file, directory or symlink always wins. */
    private function writeMissingImportedFile(string $target, string $contents, string $file, array &$output): bool
    {
        if (file_exists($target) || is_link($target)) {
            return false;
        }
        $previousMask = umask($file === '.env' ? 0077 : 0002);
        try {
            $handle = @fopen($target, 'xb');
        } finally {
            umask($previousMask);
        }
        if ($handle === false) {
            $output[] = 'Unable to create missing '.$file.'; an existing target was not overwritten.';

            return false;
        }

        $written = 0;
        $length = strlen($contents);
        try {
            while ($written < $length) {
                $count = @fwrite($handle, substr($contents, $written));
                if ($count === false || $count === 0) {
                    break;
                }
                $written += $count;
            }
            $complete = $written === $length && @fflush($handle);
        } finally {
            fclose($handle);
        }
        if (! $complete) {
            @unlink($target);
            $output[] = 'Unable to import complete '.$file.'; partial local copy removed.';

            return false;
        }
        @chmod($target, $file === '.env' ? 0600 : 0664);

        return true;
    }

    private function applyProjectSeeds(Project $project, string $executionPath, array &$output): void
    {
        $root = $this->findLaravelRoot($executionPath) ?? $executionPath;
        if (! is_dir($root)) {
            return;
        }

        $seedService = app(ProjectSeedService::class);
        $seedService->applyIfMissing($project, '.env', $root, $output);
        $seedService->applyIfMissing($project, '.htaccess', $root, $output);
        $this->applyRemoteFtpSeedsIfMissing($project, $root, $output);
    }

    /**
     * @param  array<int, string>  $output
     */
    private function applyRemoteFtpSeedsIfMissing(Project $project, string $root, array &$output, array $files = ['.env', '.htaccess', 'public/.htaccess']): void
    {
        if (! $this->shouldUseFtpWorkspace($project)) {
            return;
        }

        $missing = [];
        foreach ($files as $file) {
            $target = $root.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $file);
            if (! file_exists($target) && ! is_link($target)) {
                $missing[] = $file;
            }
        }

        if ($missing === []) {
            return;
        }

        try {
            $remoteFiles = app(FtpService::class)->fetchRemoteFiles($project, $missing, $output);
        } catch (\Throwable) {
            $output[] = 'FTP seed import skipped: remote files could not be retrieved.';

            return;
        }

        foreach ($missing as $file) {
            $contents = $remoteFiles[$file] ?? null;
            if (! is_string($contents)) {
                continue;
            }
            if ($file === '.env' && trim($contents) === '') {
                $output[] = 'Remote .env is empty; no local copy was imported.';

                continue;
            }

            $target = $root.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $file);
            $directory = dirname($target);
            if (! is_dir($directory) && ! @mkdir($directory, 0775, true) && ! is_dir($directory)) {
                $output[] = 'Unable to import remote '.$file.': target directory is not writable.';

                continue;
            }

            if (! $this->writeMissingImportedFile($target, $contents, $file, $output)) {
                continue;
            }

            $output[] = 'Imported remote '.$file.' into FTP workspace.';
        }
    }

    /**
     * @param  array<int, string>  $output
     */
    private function warnIfEnvTracked(string $repoPath, array &$output): void
    {
        try {
            $process = $this->runProcess([
                'git',
                '-C',
                $repoPath,
                'ls-files',
                '--error-unmatch',
                '.env',
            ], $output, null, false);

            if ($process->isSuccessful()) {
                $output[] = 'Warning: .env is tracked in git. This can overwrite environment configuration. Consider removing it and adding to .gitignore.';
            }
        } catch (\Throwable $exception) {
            // Swallow git errors.
        }
    }

    // ──────────────────────────────────────────────────────────────────
    //  Shared helpers
    // ──────────────────────────────────────────────────────────────────

    private function findLaravelRoot(string $path): ?string
    {
        return $this->walkUpForMarker($path, 'artisan');
    }

    private function walkUpForMarker(string $startPath, string $marker): ?string
    {
        $path = $startPath;

        while (true) {
            $candidate = $path.DIRECTORY_SEPARATOR.$marker;
            if (is_dir($candidate) || is_file($candidate)) {
                return $path;
            }

            $parent = dirname($path);
            if (! $parent || $parent === $path) {
                break;
            }

            $path = $parent;
        }

        return null;
    }

    private function getLaravelEnvValue(string $path, string $key): ?string
    {
        $envPath = $path.DIRECTORY_SEPARATOR.'.env';
        if (! is_file($envPath)) {
            return null;
        }

        $prefix = $key.'=';
        $lines = file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#') || ! str_starts_with($line, $prefix)) {
                continue;
            }

            $value = trim(substr($line, strlen($prefix)));
            $value = trim($value, "\"'");

            return $value !== '' ? $value : null;
        }

        return null;
    }

    /**
     * Use git diff to detect whether dependency manifests changed between two commits.
     * Returns skip flags that can be merged into the ftpPlan array.
     * Falls back to "run everything" when the diff cannot be obtained.
     *
     * @return array{skipComposerInstall: bool, skipNpmInstall: bool}
     */
    private function diffBasedSkips(string $repoPath, ?string $fromHash, ?string $toHash, string $executionPath, array &$output): array
    {
        $skips = ['skipComposerInstall' => false, 'skipNpmInstall' => false];

        if (! $fromHash || ! $toHash || $fromHash === $toHash) {
            return $skips;
        }

        $process = new Process(['git', '-C', $repoPath, 'diff', '--name-only', $fromHash.'..'.$toHash]);
        $process->setTimeout(15);
        $process->run();

        if (! $process->isSuccessful()) {
            return $skips;
        }

        $changed = array_filter(
            preg_split('/\r?\n/', trim($process->getOutput())) ?: [],
            static fn (string $f): bool => $f !== ''
        );

        $composerTriggers = ['composer.json', 'composer.lock'];
        $npmTriggers = ['package.json', 'package-lock.json', 'yarn.lock', 'npm-shrinkwrap.json'];

        $composerChanged = false;
        $npmChanged = false;

        foreach ($changed as $file) {
            $base = basename($file);
            if (in_array($base, $composerTriggers, true)) {
                $composerChanged = true;
            }
            if (in_array($base, $npmTriggers, true)) {
                $npmChanged = true;
            }
        }

        if (! $composerChanged && is_dir($executionPath.DIRECTORY_SEPARATOR.'vendor')) {
            $output[] = 'Smart deploy: composer manifests unchanged — skipping composer install.';
            $skips['skipComposerInstall'] = true;
        }

        if (! $npmChanged && is_dir($executionPath.DIRECTORY_SEPARATOR.'node_modules')) {
            $output[] = 'Smart deploy: npm manifests unchanged — skipping npm install.';
            $skips['skipNpmInstall'] = true;
        }

        return $skips;
    }

    private function isAbsolutePath(string $path): bool
    {
        if ($path === '') {
            return false;
        }

        if (str_starts_with($path, DIRECTORY_SEPARATOR)) {
            return true;
        }

        return (bool) preg_match('/^[A-Za-z]:\\\\|^[A-Za-z]:\\//', $path);
    }
}
