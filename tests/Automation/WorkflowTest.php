<?php

declare(strict_types=1);

namespace FastForward\CodeStandards\Tests\Automation;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/** Contract assertions complement actionlint and real Git/CLI regressions. */
final class WorkflowTest extends TestCase
{
    private const GIT_ENV = [
        'GIT_DIR' => false,
        'GIT_WORK_TREE' => false,
        'GIT_INDEX_FILE' => false,
        'GIT_CONFIG_NOSYSTEM' => '1',
        'GIT_CONFIG_GLOBAL' => '/dev/null',
    ];

    /** Gives the consumer reusable only a native PR trigger while retaining manual project tests. */
    public function testConsumerCallerDeclaresOnlyPullRequestsWithoutRemovingQualityEvents(): void
    {
        $directory = dirname(__DIR__, 2) . '/.github/workflows';
        $callers = [];
        foreach ([...glob($directory . '/*.yml'), ...glob($directory . '/*.yaml')] as $file) {
            if (preg_match('~^\s+uses:\s+["\']?\./\.github/workflows/code-standards\.yml(?:["\']|\s|$)~m', file_get_contents($file))) {
                $callers[] = basename($file);
            }
        }
        self::assertSame(['repository-pr-standards.yml'], $callers);

        $consumer = file_get_contents($directory . '/repository-pr-standards.yml');
        self::assertMatchesRegularExpression('~^on:\n  pull_request:\npermissions:\n  contents: read\njobs:~m', $consumer);
        self::assertStringContainsString("  reusable-check:\n    uses: ./.github/workflows/code-standards.yml", $consumer);
        self::assertStringContainsString("      magic-numbers: true\n      magic-numbers-policy: report", $consumer);

        $quality = file_get_contents($directory . '/repository-ci.yml');
        self::assertMatchesRegularExpression('~^on:\n  pull_request:\n  workflow_dispatch:\n  workflow_call:\n~m', $quality);
        self::assertStringContainsString('value: ${{ jobs.compiled.outputs.artifact }}', $quality);
        self::assertStringContainsString("  tests:\n    runs-on: ubuntu-latest", $quality);
        self::assertSame(2, substr_count($quality, "php: ['8.3', '8.4', '8.5']"));
        self::assertStringContainsString('run: composer check', $quality);
        self::assertSame(1, substr_count($quality, 'box compile'));
        self::assertStringContainsString("  build:\n    needs: inputs\n    if: needs.inputs.outputs.mode == 'prepare'", $quality);
        self::assertStringContainsString("  runtime:\n    needs: [inputs, build]", $quality);
        self::assertStringContainsString("needs.inputs.outputs.mode == 'version' || needs.build.result == 'success'", $quality);
        self::assertStringContainsString('cancel-in-progress: true', $quality);
        self::assertStringContainsString("needs: [inputs, build, tests, runtime]\n    if: always()", $quality);
        self::assertStringNotContainsString('run: composer validate --strict', $quality);
        self::assertStringContainsString('@composer validate --strict', file_get_contents(dirname(__DIR__, 2) . '/composer.json'));
    }

    /** Keeps approved external Actions on stable version labels without duplicating their current versions. */
    public function testExternalActionsUseAllowedProvidersAndStableVersionLabels(): void
    {
        $actions = [
            'Actions-R-Us/actions-tagger',
            'actions/create-github-app-token',
            'actions/github-script',
            'actions/checkout',
            'actions/upload-artifact',
            'actions/download-artifact',
            'shivammathur/setup-php',
            'php-fast-forward/changelog/.github/workflows/changelog.yml',
            'php-fast-forward/changelog/.github/workflows/changelog-pr-status.yml',
            'php-fast-forward/changelog/.github/actions/version',
            'php-fast-forward/code-standards/.github/workflows/code-standards.yml',
        ];
        $files = [
            ...glob(dirname(__DIR__, 2) . '/.github/workflows/*.yml'),
            ...glob(dirname(__DIR__, 2) . '/resources/workflows/*.yml'),
        ];
        foreach ($files as $file) {
            preg_match_all('~(?:^|\n)\s*(?:-\s*)?uses:\s*([^\s#]+)~', file_get_contents($file), $matches);
            foreach ($matches[1] as $reference) {
                if (!str_starts_with($reference, './')) {
                    self::assertSame(1, preg_match('~\A([^@]+)@v(?:0|[1-9][0-9]*)(?:\.(?:0|[1-9][0-9]*)){0,2}\z~', $reference, $parts), $file . ': ' . $reference);
                    self::assertContains($parts[1], $actions, $file);
                }
            }
        }
    }

    /** The checked-out sources can be newer than the last released Composer binary. */
    public function testOrdinaryChecksUseSourceWithoutACompiledRefresh(): void
    {
        $github = dirname(__DIR__, 2) . '/.github';
        self::assertFileDoesNotExist($github . '/workflows/repository-phar-refresh.yml');
        $quality = file_get_contents($github . '/workflows/repository-ci.yml');
        self::assertStringNotContainsString('secrets.', $quality);
        self::assertStringNotContainsString('contents: write', $quality);
        self::assertStringNotContainsString('code-standards-update-', $quality);
        foreach (['actions/check/action.yml', 'workflows/code-standards-check.yml', 'OptionalAnalysis/OptionalAnalysisRunner.php'] as $file) {
            $source = file_get_contents($github . '/' . $file);
            self::assertStringContainsString('/bin/code-standards', $source, $file);
            self::assertStringNotContainsString('/dist/code-standards', $source, $file);
        }
    }

    /** Keeps preparation behind the source/compiled check instead of publishing a stale base. */
    public function testVersionPreparationRequiresSuccessfulBaseQuality(): void
    {
        $workflow = file_get_contents(dirname(__DIR__, 2) . '/.github/workflows/repository-changelog.yml');
        self::assertStringContainsString("if: github.ref == 'refs/heads/main' && (github.event_name == 'push' || github.event_name == 'workflow_dispatch')", $workflow);
        self::assertStringContainsString('uses: ./.github/workflows/repository-ci.yml', $workflow);
        self::assertStringContainsString('prepare-release: true', $workflow);
        self::assertStringContainsString("  version:\n    needs: quality\n", $workflow);
        self::assertStringContainsString('base-ref: ${{ github.sha }}', $workflow);
        self::assertStringContainsString('artifact-ids: ${{ needs.quality.outputs.artifact }}', $workflow);
        $receipt = strpos($workflow, 'name: code-standards-qualified-${{ github.sha }}-${{ steps.stage.outputs.digest }}');
        $writer = strpos($workflow, 'uses: php-fast-forward/changelog/.github/actions/version@v0');
        self::assertNotFalse($receipt);
        self::assertNotFalse($writer);
        self::assertLessThan($writer, $receipt);
        self::assertSame(3, substr_count($workflow, "generated-files: '[\"dist/code-standards\"]'"));
        self::assertStringContainsString('head-sha: ${{ needs.version.outputs.head-sha }}', $workflow);
        self::assertStringContainsString('base-sha: ${{ github.sha }}', $workflow);
        self::assertStringContainsString('uses: php-fast-forward/changelog/.github/workflows/changelog-pr-status.yml@v0', $workflow);
        self::assertStringContainsString('prepare-release: false', $workflow);
        self::assertStringContainsString('group: changelog-${{ github.repository }}-main', $workflow);
        self::assertStringContainsString('cancel-in-progress: false', $workflow);
        self::assertSame(6, substr_count($workflow, "if: steps.base.outputs.current == 'true'"));
        self::assertStringContainsString('resolve-pull-requests: true', $workflow);
        self::assertStringNotContainsString('box compile', $workflow);
    }

    /** A failed-job rerun reuses the successful producer's artifact instead of inventing another attempt. */
    public function testArtifactConsumersUseTheSuccessfulBuildIdentity(): void
    {
        $workflow = file_get_contents(dirname(__DIR__, 2) . '/.github/workflows/repository-ci.yml');
        self::assertStringContainsString('artifact: ${{ steps.candidate.outputs.artifact-id }}', $workflow);
        self::assertSame(1, substr_count($workflow, 'artifact-ids: ${{ needs.build.outputs.artifact }}'));
        self::assertSame(1, substr_count($workflow, 'name: code-standards-build-'));
    }

    /** Each runtime must verify the checked-out bytes again before executing the consumer suite. */
    public function testRuntimeRejectsChangedBytesBeforeRunningTheConsumerSuite(): void
    {
        $workflow = file_get_contents(dirname(__DIR__, 2) . '/.github/workflows/repository-ci.yml');
        self::assertSame(1, preg_match('~name: Use the verified version head\n.*?        run: \|\n(.*?)(?=      - name: Qualify the same compiled bytes)~s', $workflow, $matches));
        self::assertStringContainsString('DIGEST: ${{ needs.inputs.outputs.digest }}', $matches[0]);
        $directory = sys_get_temp_dir() . '/standards-runtime-' . bin2hex(random_bytes(8));
        mkdir($directory . '/dist', 0700, true);
        try {
            $source = $directory . '/dist/code-standards';
            file_put_contents($source, 'qualified');
            $process = new Process(['bash', '-euo', 'pipefail', '-c', $matches[1]], $directory, [
                'RUNNER_TEMP' => $directory, 'DIGEST' => hash_file('sha256', $source),
            ], timeout: 10);
            $process->mustRun();
            self::assertSame('qualified', file_get_contents($directory . '/phar/code-standards'));
            file_put_contents($source, 'modified');
            self::assertNotSame(0, $process->run());
        } finally {
            (new Filesystem())->remove($directory);
        }
    }

    /** Only an explicit lifecycle call on main may request a build. */
    public function testOnlyMainCanPrepareTheRelease(): void
    {
        foreach (['push', 'workflow_dispatch'] as $event) {
            $request = ['EVENT' => $event, 'GITHUB_REF' => 'refs/heads/main', 'PREPARE' => 'true'];
            $this->assertSelection($request, "mode=prepare\n");
            $this->assertSelection(['PREPARE' => 'false'] + $request, "mode=source\n");
            $this->assertSelection(['GITHUB_REF' => 'refs/heads/feature'] + $request, null);
        }
        $this->assertSelection(['EVENT' => 'pull_request', 'GITHUB_REF' => 'refs/heads/main', 'PREPARE' => 'true'], null);
    }

    /** A release head must carry the qualified main binary, with only generated changes. */
    public function testVersionHeadRequiresTheCurrentMainReceiptAndExactExecutable(): void
    {
        $directory = sys_get_temp_dir() . '/standards-inputs-' . bin2hex(random_bytes(8));
        mkdir($directory, 0700);
        $git = static function (string ...$arguments) use ($directory): string {
            $process = new Process(['git', '-c', 'core.hooksPath=/dev/null', '-c', 'commit.gpgsign=false', '-c', 'user.name=Fixture', '-c', 'user.email=fixture@example.test', ...$arguments], $directory, self::GIT_ENV);
            $process->mustRun();

            return trim($process->getOutput());
        };
        $commit = static function () use ($git): string {
            $git('add', '-A');
            $git('commit', '--quiet', '-m', 'fixture');

            return $git('rev-parse', 'HEAD');
        };
        $filesystem = new Filesystem();
        $phar = $directory . '/dist/code-standards';
        try {
            $git('init', '--quiet');
            $filesystem->dumpFile($phar, 'previous');
            $filesystem->dumpFile($directory . '/.changelog/change.md', 'fragment');
            $ancestor = $commit();
            $filesystem->dumpFile($directory . '/src/change.php', '<?php');
            $filesystem->dumpFile($directory . '/composer.lock', '{}');
            $base = $commit();
            $source = ['BASE' => $ancestor, 'HEAD' => $base, 'GITHUB_HEAD_REF' => 'feature'];
            $this->assertSelection($source, "mode=source\n", $directory);
            $this->assertSelection(['HEAD_REPO' => 'fork/repo'] + $source, "mode=source\n", $directory);

            $filesystem->dumpFile($phar, "#!/bin/sh\ntouch executed\n");
            chmod($phar, 0755);
            unlink($directory . '/.changelog/change.md');
            $filesystem->dumpFile($directory . '/CHANGELOG.md', 'release');
            $head = $commit();
            $digest = hash_file('sha256', $phar);
            $name = "code-standards-qualified-$base-$digest";
            $run = ['id' => 42, 'head_sha' => $base, 'head_branch' => 'main', 'repository_id' => 7, 'head_repository_id' => 7];
            $receipt = ['name' => $name, 'expired' => false, 'workflow_run' => $run];
            $origin = ['event' => 'push', 'path' => '.github/workflows/repository-changelog.yml'] + $run;
            $version = [
                'BASE' => $base, 'HEAD' => $head, 'GITHUB_HEAD_REF' => 'changelog/version-phar',
                'MOCK_MAIN' => $base, 'MOCK_NAME' => $name,
                'MOCK_ARTIFACTS' => json_encode(['artifacts' => [$receipt]], JSON_THROW_ON_ERROR),
                'MOCK_RUN' => json_encode($origin, JSON_THROW_ON_ERROR),
            ];
            $this->assertSelection($version, "digest=$digest\nmode=version\n", $directory);
            foreach ([
                'GITHUB_HEAD_REF' => 'feature', 'GITHUB_BASE_REF' => 'other', 'HEAD_REPO' => 'fork/repo',
                'MOCK_MAIN' => $ancestor, 'MOCK_ARTIFACTS' => '{"artifacts":[]}',
            ] as $field => $value) {
                $this->assertSelection([$field => $value] + $version, null, $directory);
            }
            foreach ([['expired' => true], ['name' => 'other'], ['workflow_run' => ['head_repository_id' => 8] + $run]] as $change) {
                $artifacts = json_encode(['artifacts' => [$change + $receipt]], JSON_THROW_ON_ERROR);
                $this->assertSelection(['MOCK_ARTIFACTS' => $artifacts] + $version, null, $directory);
            }
            foreach (['event' => 'pull_request', 'path' => 'other.yml', 'head_sha' => $ancestor, 'head_branch' => 'other'] as $field => $value) {
                $this->assertSelection(['MOCK_RUN' => json_encode([$field => $value] + $origin, JSON_THROW_ON_ERROR)] + $version, null, $directory);
            }

            chmod($phar, 0644);
            $this->assertSelection($version, null, $directory);
            chmod($phar, 0755);
            rename($phar, $directory . '/target');
            $this->assertSelection($version, null, $directory);
            symlink('../target', $phar);
            $this->assertSelection($version, null, $directory);
            unlink($phar);
            rename($directory . '/target', $phar);
            file_put_contents($phar, 'different bytes');
            $this->assertSelection($version, null, $directory);
            $git('restore', '--', 'dist/code-standards');
            $filesystem->dumpFile($directory . '/.changelog/other.md', 'extra');
            $this->assertSelection(['HEAD' => $commit()] + $version, null, $directory);
            unlink($directory . '/.changelog/other.md');
            $filesystem->dumpFile($directory . '/src/other.php', '<?php');
            $this->assertSelection(['HEAD' => $commit()] + $version, null, $directory);
            self::assertFileDoesNotExist($directory . '/executed');
        } finally {
            $filesystem->remove($directory);
        }
    }

    /** @param array<string, string> $environment Synthetic PR and GitHub API responses for the actual selector. */
    private function assertSelection(array $environment, ?string $expected, ?string $directory = null): void
    {
        $workflow = file_get_contents(dirname(__DIR__, 2) . '/.github/workflows/repository-ci.yml');
        self::assertSame(1, preg_match('~      - id: inputs\n.*?        run: \|\n(.*?)  build:\n~s', $workflow, $matches));
        $script = <<<'BASH'
gh() {
    case "$2" in
        repos/fixture/repo/git/ref/heads/main) printf '%s\n' "$MOCK_MAIN" ;;
        "repos/fixture/repo/actions/artifacts?name=$MOCK_NAME") printf '%s\n' "$MOCK_ARTIFACTS" ;;
        repos/fixture/repo/actions/runs/42) printf '%s\n' "$MOCK_RUN" ;;
        *) return 71 ;;
    esac
}
BASH;
        $script .= "\n" . preg_replace('/^          /m', '', $matches[1]);
        $output = tempnam(sys_get_temp_dir(), 'standards-mode-');
        try {
            $process = new Process(['bash', '-euo', 'pipefail', '-c', $script], $directory, $environment + self::GIT_ENV + [
                'GITHUB_OUTPUT' => $output, 'GITHUB_REPOSITORY' => 'fixture/repo', 'GITHUB_BASE_REF' => 'main',
                'EVENT' => 'pull_request', 'PREPARE' => 'false', 'HEAD_REPO' => 'fixture/repo', 'GH_TOKEN' => 'fixture',
            ], timeout: 10);
            $status = $process->run();
            if (null === $expected) {
                self::assertNotSame(0, $status, json_encode($environment, JSON_THROW_ON_ERROR));
            } else {
                self::assertSame(0, $status, $process->getErrorOutput());
            }
            self::assertSame($expected ?? '', file_get_contents($output));
        } finally {
            unlink($output);
        }
    }

    /** Prevents silent GITHUB_TOKEN publication by keeping the App identity explicit and publication-only. */
    public function testChangelogCallerSelectsTheCompatiblePublicationOnlyApp(): void
    {
        $workflow = file_get_contents(dirname(__DIR__, 2) . '/.github/workflows/repository-changelog.yml');
        self::assertStringContainsString('changelog.yml@v0', $workflow);
        self::assertStringContainsString("publish-app-client-id: 'Iv23liHqRng02H747IYa'", $workflow);
        self::assertStringContainsString('publish-environment: release-channels', $workflow);
        self::assertStringContainsString('managed-branch: changelog/version-phar', $workflow);
        self::assertStringContainsString('publish-app-private-key: ${{ secrets.RELEASE_CHANNEL_APP_PRIVATE_KEY }}', $workflow);
        self::assertDoesNotMatchRegularExpression('/^\s+app-client-id:/m', $workflow);
        self::assertDoesNotMatchRegularExpression('/^\s+app-private-key:/m', $workflow);
        self::assertStringNotContainsString('secrets: inherit', $workflow);
        self::assertStringNotContainsString('automation-actor:', $workflow);
    }

    /** Uses one deployable environment secret identifier rather than a logical workflow-only input name. */
    public function testReleaseAppEnvironmentSecretNameIsValidAndShared(): void
    {
        $root = dirname(__DIR__, 2) . '/.github/workflows/';
        foreach (['repository-changelog.yml', 'repository-release-channels.yml'] as $file) {
            $workflow = file_get_contents($root . $file);
            self::assertStringContainsString('secrets.RELEASE_CHANNEL_APP_PRIVATE_KEY', $workflow);
            self::assertStringNotContainsString('secrets.app-private-key', $workflow);
        }
        self::assertMatchesRegularExpression('/^[A-Z_][A-Z0-9_]*$/', 'RELEASE_CHANNEL_APP_PRIVATE_KEY');
    }

    /** Reserves promotion for genuine published/edited stable release events with one serialized writer. */
    public function testReleaseChannelsUseTheFullVersionActionOnPublishedAndEditedReleases(): void
    {
        $root = dirname(__DIR__, 2);
        $workflow = file_get_contents($root . '/.github/workflows/repository-release-channels.yml');
        self::assertStringContainsString("  release:\n    types: [published, edited]", $workflow);
        self::assertStringNotContainsString('workflow_call:', $workflow);
        self::assertStringNotContainsString('workflow_dispatch:', $workflow);
        self::assertStringContainsString("github.repository == 'php-fast-forward/code-standards'", $workflow);
        self::assertStringContainsString('github.event.release.draft == false && github.event.release.prerelease == false', $workflow);
        self::assertStringContainsString('group: release-channels-${{ github.repository }}', $workflow);
        self::assertStringContainsString('cancel-in-progress: false', $workflow);
        self::assertStringContainsString("prefer_branch_releases: 'true'", $workflow);
        self::assertStringContainsString('publish_latest_tag: ${{ steps.release.outputs.latest }}', $workflow);
        self::assertSame(2, substr_count($workflow, "if: steps.release.outputs.promote == 'true'"));
        self::assertStringContainsString('contents: read', $workflow);
        self::assertStringContainsString('environment: release-channels', $workflow);
        self::assertStringContainsString('repositories: code-standards', $workflow);
        self::assertStringContainsString('token: ${{ steps.channel-app.outputs.token }}', $workflow);
        self::assertStringContainsString('private-key: ${{ secrets.RELEASE_CHANNEL_APP_PRIVATE_KEY }}', $workflow);
        self::assertStringContainsString('permission-contents: write', $workflow);
        self::assertStringContainsString('permission-workflows: write', $workflow);
        self::assertStringContainsString("skip-token-revoke: 'false'", $workflow);
        self::assertStringNotContainsString('checkout@', $workflow);
        self::assertStringNotContainsString('  release-channels:', file_get_contents($root . '/.github/workflows/repository-changelog.yml'));
    }

    /** Keeps forks hosted and permits explicit custom runners only for trusted same-repository PRs. */
    public function testPrWorkflowHasNoPrivilegedEventSecretOrUntrustedCustomRunner(): void
    {
        $public = file_get_contents(dirname(__DIR__, 2) . '/.github/workflows/code-standards.yml');
        self::assertSame(2, substr_count($public, 'runs-on: ${{ inputs.runs-on }}'));
        self::assertStringContainsString("default: '[\"ubuntu-latest\"]'", $public);
        foreach (['code-standards-check.yml', 'code-standards-analysis.yml'] as $file) {
            $workflow = file_get_contents(dirname(__DIR__, 2) . '/.github/workflows/' . $file);
            self::assertStringContainsString("default: '[\"ubuntu-latest\"]'", $workflow);
            self::assertStringContainsString("github.event_name == 'pull_request' && github.event.pull_request.head.repo.full_name == github.repository &&", $workflow);
            self::assertStringContainsString('[[ "$STANDARDS_EVENT" == pull_request ]] || exit 1', $workflow);
            self::assertStringContainsString('github.event.pull_request.head.sha', $workflow);
            self::assertStringContainsString('github.event.pull_request.base.sha', $workflow);
            self::assertSame(2, substr_count($workflow, 'persist-credentials: false'));
            self::assertStringContainsString('--no-plugins --no-scripts', $workflow);
            self::assertStringNotContainsString('secrets.', $workflow);
            self::assertStringNotContainsString('contents: write', $workflow);
            self::assertStringContainsString('[[ -n "$STANDARDS_REPOSITORY" && "$STANDARDS_HEAD_REPOSITORY" == "$STANDARDS_REPOSITORY" ]] || exit 1', $workflow);
            self::assertStringNotContainsString('runner-group:', $workflow);
            self::assertStringContainsString('[[ "$STANDARDS_RUNNER_OS" == Linux ]] || exit 1', $workflow);
            self::assertStringContainsString("id: runtime\n        shell: bash", $workflow);
            $guard = 'code-standards-check.yml' === $file ? "inputs.config == ''" : '!inputs.rector';
            $selector = <<<'YAML'
                runs-on: ${{ fromJSON(github.event_name == 'pull_request' && github.event.pull_request.head.repo.full_name == github.repository && %s && inputs.runs-on || '["ubuntu-latest"]') }}
                YAML;
            self::assertStringContainsString(sprintf($selector, $guard), $workflow);
        }
    }

    /** Each extra suite must run in CI with the exact input prepared for its job. */
    public function testQualityRunsTheIsolatedSuitesThroughPhpUnit(): void
    {
        $workflow = file_get_contents(dirname(__DIR__, 2) . '/.github/workflows/repository-ci.yml');
        self::assertStringContainsString('STANDARDS_PHAR="$RUNNER_TEMP/phar/code-standards" vendor/bin/phpunit --testsuite=phar', $workflow);
        self::assertStringContainsString('run: vendor/bin/phpunit --testsuite=twig', $workflow);
        self::assertStringContainsString('TWIG_EVALUATION_AUTOLOAD: ${{ runner.temp }}/standards-twig-vendor/autoload.php', $workflow);
    }
}
