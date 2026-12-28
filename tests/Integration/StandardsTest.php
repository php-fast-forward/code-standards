<?php

declare(strict_types=1);

namespace FastForward\CodeStandards\Tests\Integration;

use FastForward\CodeStandards\Filesystem\PhpFiles;
use FastForward\CodeStandards\Git\FileSelection;
use FastForward\CodeStandards\Process\NativeProcessRunner;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/** Exercises real disposable Git repositories and the actual packaged tools. */
final class StandardsTest extends TestCase
{
    private string $directory;

    /** Creates a disposable repository with synthetic author and no inherited signing requirement. */
    protected function setUp(): void
    {
        $this->directory = realpath(sys_get_temp_dir()) . '/standards-' . bin2hex(random_bytes(8));
        mkdir($this->directory);
        $this->git(['init', '-b', 'main']);
        $this->git(['config', 'user.name', 'Fixture']);
        $this->git(['config', 'user.email', 'fixture@example.invalid']);
        $this->git(['config', 'commit.gpgsign', 'false']);
        $this->commit();
    }

    /** Removes only this test's disposable tree, unlinking symlinks without following them. */
    protected function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($files as $file) {
            if ($file->isDir() && !$file->isLink()) {
                rmdir($file->getPathname());
            } else {
                unlink($file->getPathname());
            }
        }
        rmdir($this->directory);
    }

    /** Exercises divergence, rename destinations, deleted sources and binary-safe path arguments. */
    public function testChangedFilesUseMergeBaseDestinationsAndNulSafePaths(): void
    {
        $this->put('.gitignore', "/vendor/\n");
        $this->put('old name.php', "<?php\n\ndeclare(strict_types=1);\n\necho 'old';\n");
        $this->put('deleted.php', '<?php echo 1;');
        $this->put('unchanged.php', '<?php echo 1;');
        $base = $this->commit();
        $this->git(['switch', '-c', 'feature']);
        $this->git(['mv', 'old name.php', "renamed\tfile.php"]);
        $this->git(['rm', 'deleted.php']);
        $this->put("new\nfile.php", '<?php echo 2;');
        $this->put('-leading.php', '<?php echo 2;');
        $this->put('bin/a command', "#!/usr/bin/env php\n<?php\necho 2;\n");
        $this->put('vendor/ignored.php', '<?php echo 2;');
        $this->git(['add', '-f', 'vendor/ignored.php']);
        $head = $this->commit();
        $this->git(['switch', 'main']);
        $this->put('base only.php', '<?php echo 3;');
        $advancedBase = $this->commit();
        $this->git(['switch', 'feature']);
        $paths = (new FileSelection(new NativeProcessRunner()))->select($this->directory, $advancedBase, $head);
        self::assertContains("renamed\tfile.php", $paths);
        self::assertContains("new\nfile.php", $paths);
        self::assertNotContains('deleted.php', $paths);
        self::assertNotContains('old name.php', $paths);
        self::assertNotContains('base only.php', $paths);
        self::assertNotSame($base, $advancedBase);
        $filtered = (new PhpFiles())->filter($this->directory, $paths);
        self::assertCount(4, $filtered);
        self::assertContains($this->directory . '/-leading.php', $filtered);
    }

    /** Checks trailing root-path spaces/control bytes without weakening nested-checkout rejection. */
    public function testCheckoutRootWhitespaceIsPreservedInAllAndChangedModes(): void
    {
        $renamed = $this->directory . " \t\n";
        rename($this->directory, $renamed);
        $this->directory = $renamed;

        $base = $this->commit();
        $source = "<?php\n\ndeclare(strict_types=1);\n\necho 'ok';\n";
        $this->put('source.php', $source);
        $head = $this->commit();
        $selection = new FileSelection(new NativeProcessRunner());

        self::assertSame(['source.php'], $selection->select($this->directory, null, null));
        self::assertSame(['source.php'], $selection->select($this->directory, $base, $head));
        self::assertSame(0, $this->cli(['check', '--all'])->getExitCode());
        self::assertSame($source, file_get_contents($this->directory . '/source.php'));
    }

    /** Rejects metadata/bare repositories instead of silently checking an empty source selection. */
    public function testGitMetadataAndBareRepositoriesAreNotSourceCheckoutRoots(): void
    {
        $this->git(['init', '--bare', '--initial-branch=main', 'bare.git']);

        foreach (['.git', 'bare.git'] as $directory) {
            $check = $this->cli(['check', '--all', '--directory=' . $this->directory . '/' . $directory]);

            self::assertSame(2, $check->getExitCode(), $directory);
            self::assertStringContainsString('Git checkout root', $check->getErrorOutput(), $directory);
        }
    }

    /** A deleted policy triggers the same NUL-safe, ignore-filtered selection as a full scan. */
    public function testDeletedConfigurationStillTriggersFullScan(): void
    {
        $this->put('.gitignore', "ignored.php\n");
        $this->put('ignored.php', '<?php echo 2;');
        $this->git(['add', '-f', 'ignored.php']);
        $this->put("line\nbreak.php", '<?php echo 3;');
        $this->put('unchanged.php', '<?php echo 1;');
        $this->put('ecs.php', '<?php return null;');
        $base = $this->commit();
        $this->git(['rm', 'ecs.php']);
        $head = $this->commit();

        $selection = new FileSelection(new NativeProcessRunner());
        $expected = ['.gitignore', "line\nbreak.php", 'unchanged.php'];
        self::assertSame($expected, $selection->select($this->directory, null, null));
        self::assertSame($expected, $selection->select($this->directory, $base, $head));
    }

    /** Prevents checks from reporting on a different commit or dirty tracked source snapshot. */
    public function testInvalidHeadAndDirtyCheckoutFailClosed(): void
    {
        $this->put('a.php', '<?php echo 1;');
        $base = $this->commit();
        $this->put('a.php', '<?php echo 2;');
        $head = $this->commit();
        $mismatch = $this->cli(['check', '--base=' . $base, '--head=' . $base]);
        self::assertSame(2, $mismatch->getExitCode());
        self::assertStringContainsString('HEAD differs', $mismatch->getErrorOutput());
        $this->put('a.php', '<?php echo 3;');
        $dirty = $this->cli(['check', '--base=' . $base, '--head=' . $head]);
        self::assertSame(2, $dirty->getExitCode());
        self::assertStringContainsString('clean tracked checkout', $dirty->getErrorOutput());
    }

    /** Selection failures retain text-mode status while JSON reports remain incomplete and source stays unchanged. */
    public function testJsonSelectionFailuresPreserveTextModeExitStatus(): void
    {
        $this->put('a.php', '<?php echo 1;');
        $base = $this->commit();
        $this->put('a.php', '<?php echo 2;');
        $head = $this->commit();

        foreach (['mismatch', 'dirty'] as $scenario) {
            if ('dirty' === $scenario) {
                $this->put('a.php', '<?php echo 3;');
            }
            $arguments = ['check', '--base=' . $base, '--head=' . ('mismatch' === $scenario ? $base : $head)];
            $source = file_get_contents($this->directory . '/a.php');
            $text = $this->cli($arguments);
            $json = $this->cli([...$arguments, '--format=json']);
            $report = json_decode($json->getOutput(), true, flags: JSON_THROW_ON_ERROR);

            self::assertSame(2, $text->getExitCode(), $scenario);
            self::assertSame($text->getExitCode(), $json->getExitCode(), $scenario);
            self::assertSame(2, $report['exit_code'], $scenario);
            self::assertSame('operational-error', $report['status'], $scenario);
            self::assertFalse($report['complete'], $scenario);
            self::assertSame('selection', $report['errors'][0]['phase'], $scenario);
            self::assertSame(0, $report['selection']['files'], $scenario);
            self::assertSame($source, file_get_contents($this->directory . '/a.php'), $scenario);
        }
    }

    /** Uses real ECS to prove violation status, source preservation and second-pass fix stability. */
    public function testStyleCheckDoesNotWriteAndExplicitFixIsIdempotent(): void
    {
        $path = "some source.php";
        $bad = "<?php\n\ndeclare(strict_types=1);\n\n\$foo=1;\n";
        $this->put($path, $bad);
        $this->commit();
        $check = $this->cli(['check', '--all']);
        self::assertNotSame(0, $check->getExitCode(), $check->getOutput() . $check->getErrorOutput());
        self::assertSame($bad, file_get_contents($this->directory . '/' . $path));
        self::assertSame([$path], $this->trackedAndUntrackedSources());
        $fix = $this->cli(['fix', '--all']);
        self::assertSame(0, $fix->getExitCode(), $fix->getOutput() . $fix->getErrorOutput());
        $fixed = file_get_contents($this->directory . '/' . $path);
        self::assertNotSame($bad, $fixed);
        self::assertSame(0, $this->cli(['check', '--all'])->getExitCode());
        self::assertSame(0, $this->cli(['fix', '--all'])->getExitCode());
        self::assertSame($fixed, file_get_contents($this->directory . '/' . $path));
    }

    /** Native JSON reports findings without banners or source changes, then clean output after explicit fix. */
    public function testExplicitJsonCheckUsesNativeReportsAndPreservesSource(): void
    {
        $path = "space and\nnewline.php";
        $bad = "<?php\n\ndeclare(strict_types=1);\n\n\$foo=1;\n";
        $this->put($path, $bad);
        $this->commit();
        $check = $this->cli(['check', '--all', '--format=json']);
        $report = json_decode($check->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame(2, $check->getExitCode(), $check->getOutput() . $check->getErrorOutput());
        self::assertSame('check', $report['command']);
        self::assertSame('findings', $report['status']);
        self::assertTrue($report['complete']);
        self::assertSame(0, $report['selection']['style_remaining']);
        self::assertArrayHasKey($this->directory . '/' . $path, $report['files']);
        self::assertSame($bad, file_get_contents($this->directory . '/' . $path));
        self::assertSame('', $check->getErrorOutput());
        self::assertSame('', $this->git(['diff']));

        $pretty = $this->cli(['check', '--all', '--format=json-pretty', '--ansi']);
        self::assertSame($check->getExitCode(), $pretty->getExitCode(), $pretty->getErrorOutput());
        self::assertSame($report, json_decode($pretty->getOutput(), true, flags: JSON_THROW_ON_ERROR));
        self::assertStringContainsString("\n    \"schema_version\"", $pretty->getOutput());
        self::assertStringNotContainsString("\033", $pretty->getOutput());
        self::assertSame($bad, file_get_contents($this->directory . '/' . $path));
        self::assertSame('', $this->git(['diff']));

        self::assertSame(0, $this->cli(['fix', '--all'])->getExitCode());
        $fixed = file_get_contents($this->directory . '/' . $path);
        $clean = $this->cli(['check', '--all', '--format=json']);
        $cleanReport = json_decode($clean->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(0, $clean->getExitCode(), $clean->getOutput() . $clean->getErrorOutput());
        self::assertSame('clean', $cleanReport['status']);
        self::assertSame($fixed, file_get_contents($this->directory . '/' . $path));
    }

    /** Syntax failures and executable-config output cannot masquerade as style findings or clean JSON. */
    public function testJsonCheckClassifiesSyntaxAndContaminatedConfigurationSeparately(): void
    {
        $broken = '<?php broken syntax !!!';
        $this->put('source.php', $broken);
        $this->commit();
        $syntax = $this->cli(['check', '--all', '--format=json']);
        $report = json_decode($syntax->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::assertNotSame(0, $syntax->getExitCode());
        self::assertSame('syntax-failed', $report['status']);
        self::assertFalse($report['complete']);
        self::assertSame(1, $report['selection']['style_remaining']);
        self::assertSame($broken, file_get_contents($this->directory . '/source.php'));

        $this->put('source.php', "<?php\n\ndeclare(strict_types=1);\n\necho 'ok';\n");
        $this->put('.build/ecs.php', '<?php echo "consumer banner"; return \\FastForward\\CodeStandards\\Config\\ECSConfig::configure();');
        $contaminated = $this->cli(['check', '--all', '--format=json', '--config=.build/ecs.php']);
        $report = json_decode($contaminated->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(1, $contaminated->getExitCode());
        self::assertSame('operational-error', $report['status']);
        self::assertFalse($report['complete']);
        self::assertStringNotContainsString('consumer banner', $contaminated->getOutput());
    }

    /** Unsupported formats are rejected before config execution and fix does not acquire a JSON mode. */
    public function testCheckFormatsAreExplicitAndEmptySelectionHasACompleteReport(): void
    {
        $text = $this->cli(['check', '--all', '--format=text']);
        self::assertSame(0, $text->getExitCode());
        self::assertStringContainsString('Selected 0 PHP file(s).', $text->getOutput());
        foreach (['json', 'json-pretty'] as $format) {
            $empty = $this->cli(['check', '--all', '--format=' . $format]);
            $report = json_decode(json: $empty->getOutput(), associative: true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(0, $empty->getExitCode());
            self::assertSame('check', $report['command']);
            self::assertSame('clean', $report['status']);
            self::assertSame(0, $report['selection']['files']);
            self::assertTrue($report['complete']);
        }

        $this->put('.build/ecs.php', '<?php file_put_contents(__DIR__ . "/ran", "unexpected"); return null;');
        $invalid = $this->cli(['check', '--all', '--format=xml', '--config=.build/ecs.php']);
        self::assertSame(2, $invalid->getExitCode());
        self::assertSame('', $invalid->getOutput());
        self::assertFileDoesNotExist($this->directory . '/.build/ran');
        $fix = $this->cli(['fix', '--all', '--format=json']);
        self::assertSame(2, $fix->getExitCode());
    }

    /** Unrepresentable source bytes cause an objective operational failure instead of lossy JSON coercion. */
    public function testJsonReportDoesNotReplaceInvalidUtf8InSourceDiffs(): void
    {
        $source = "<?php\n\ndeclare(strict_types=1);\n\n// invalid byte: \xff\n\$foo=1;\n";
        $this->put('source.php', $source);
        $this->commit();
        $check = $this->cli(['check', '--all', '--format=json']);
        $report = json_decode($check->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(1, $check->getExitCode(), $check->getOutput());
        self::assertSame('operational-error', $report['status']);
        self::assertSame($source, file_get_contents($this->directory . '/source.php'));
    }

    /** Preserves older parameter syntax by default, existing commas and explicit fix/check boundaries. */
    public function testDefaultFormattingDoesNotIntroduceParameterCommasFromTheHostRuntime(): void
    {
        $source = file_get_contents(__DIR__ . '/../Fixtures/consumer-language.php.inc');
        $this->put('source.php', $source);
        $this->commit();

        $check = $this->cli(['check', '--all']);
        self::assertSame(2, $check->getExitCode(), $check->getOutput() . $check->getErrorOutput());
        self::assertSame($source, file_get_contents($this->directory . '/source.php'));
        self::assertSame(['source.php'], $this->trackedAndUntrackedSources());

        $fix = $this->cli(['fix', '--all']);
        self::assertSame(0, $fix->getExitCode(), $fix->getOutput() . $fix->getErrorOutput());
        $fixed = file_get_contents($this->directory . '/source.php');
        self::assertStringContainsString("?string \$name = null\n", $fixed);
        self::assertStringContainsString("string \$label\n", $fixed);
        self::assertStringContainsString("string \$name,\n", $fixed);
        self::assertStringContainsString("'array value',\n", $fixed);
        self::assertStringContainsString("'argument value',\n", $fixed);
        self::assertStringContainsString('(new Example())->run();', $fixed);
        self::assertStringContainsString('(new class', $fixed);
        self::assertStringContainsString('})->run();', $fixed);

        foreach (['check', 'fix', 'check'] as $command) {
            $result = $this->cli([$command, '--all']);
            self::assertSame(0, $result->getExitCode(), $result->getOutput() . $result->getErrorOutput());
            self::assertSame($fixed, file_get_contents($this->directory . '/source.php'));
        }
    }

    /** Allows an explicitly reviewed native override to select parameter commas for PHP 8.0 or later. */
    public function testConsumerCanExplicitlyOverrideTheConservativeParameterCommaPolicy(): void
    {
        $source = file_get_contents(__DIR__ . '/../Fixtures/consumer-language.php.inc');
        $this->put('source.php', $source);
        $this->put('.build/ecs.php', <<<'PHP'
<?php

return \FastForward\CodeStandards\Config\ECSConfig::configure(
    static function (\Symplify\EasyCodingStandard\Configuration\ECSConfigBuilder $config): void {
        $config->withConfiguredRule(
            \PhpCsFixer\Fixer\ControlStructure\TrailingCommaInMultilineFixer::class,
            ['after_heredoc' => true, 'elements' => ['parameters']],
        );
    },
);
PHP);
        $this->commit();

        $check = $this->cli(['check', '--all', '--config=.build/ecs.php']);
        self::assertSame(2, $check->getExitCode(), $check->getOutput() . $check->getErrorOutput());
        self::assertSame($source, file_get_contents($this->directory . '/source.php'));

        $fix = $this->cli(['fix', '--all', '--config=.build/ecs.php']);
        self::assertSame(0, $fix->getExitCode(), $fix->getOutput() . $fix->getErrorOutput());
        $fixed = file_get_contents($this->directory . '/source.php');
        self::assertStringContainsString("?string \$name = null,\n", $fixed);
        self::assertStringContainsString("string \$label,\n", $fixed);
        self::assertStringNotContainsString("'array value',\n", $fixed);
        self::assertStringNotContainsString("'argument value',\n", $fixed);
        self::assertSame(0, $this->cli(['check', '--all', '--config=.build/ecs.php'])->getExitCode());
        self::assertSame(0, $this->cli(['fix', '--all', '--config=.build/ecs.php'])->getExitCode());
        self::assertSame($fixed, file_get_contents($this->directory . '/source.php'));
    }

    /** Proves parsing never executes selected source and syntax failures leave its bytes intact. */
    public function testSyntaxIsParsedWithoutExecutingSource(): void
    {
        $this->put('a.php', "<?php\nfile_put_contents(__DIR__ . '/executed', 'bad');\n");
        $this->commit();
        $this->cli(['check', '--all']);
        self::assertFileDoesNotExist($this->directory . '/executed');
        $this->put('a.php', '<?php function broken( {');
        $bad = file_get_contents($this->directory . '/a.php');
        self::assertNotSame(0, $this->cli(['check', '--all'])->getExitCode());
        self::assertSame($bad, file_get_contents($this->directory . '/a.php'));
    }

    /** Allows documentation-only PRs to complete without invoking the style tool. */
    public function testEmptyPhpSelectionSucceedsWithoutEcs(): void
    {
        $this->put('README.md', 'No PHP');
        $base = $this->commit();
        $this->put('README.md', 'Still no PHP');
        $head = $this->commit();
        $check = $this->cli(['check', '--base=' . $base, '--head=' . $head]);
        self::assertSame(0, $check->getExitCode());
        self::assertStringContainsString('Selected 0 PHP', $check->getOutput());
    }

    /** Preserves complete policy-change checks and rejects ambiguous nested-project Git paths. */
    public function testExplicitCustomConfigChangesTriggerFullScanAndSubdirectoryIsRejected(): void
    {
        $this->put('unchanged.php', '<?php echo 1;');
        $this->put('style-policy.php', '<?php return null;');
        $base = $this->commit();
        $this->put('style-policy.php', '<?php return false;');
        $head = $this->commit();
        $paths = (new FileSelection(new NativeProcessRunner()))->select(
            $this->directory,
            $base,
            $head,
            $this->directory . '/style-policy.php',
        );
        self::assertContains('unchanged.php', $paths);
        mkdir($this->directory . '/nested');
        $check = $this->cli(['check', '--all', '--directory=' . $this->directory . '/nested']);
        self::assertSame(2, $check->getExitCode());
        self::assertStringContainsString('Git checkout root', $check->getErrorOutput());
    }

    /** Keeps PHP symlinks and parent-directory paths outside the permitted source boundary. */
    public function testSymlinksAndTraversalAreRejected(): void
    {
        $this->put('a.php', '<?php echo 1;');
        symlink($this->directory . '/a.php', $this->directory . '/linked.php');
        try {
            (new PhpFiles())->filter($this->directory, ['linked.php']);
            self::fail('Symlink should be rejected.');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('Symlink', $exception->getMessage());
        }
        $this->expectException(\InvalidArgumentException::class);
        (new PhpFiles())->filter($this->directory, ['../a.php']);
    }

    /** Checks that documentation aliases cannot block PHP checks or admit executable symlinks. */
    public function testNonPhpSymlinksAreIgnoredButBinSymlinksAreRejected(): void
    {
        $this->put('AGENTS.md', 'Repository instructions.');
        $this->put('source.php', "<?php\n\ndeclare(strict_types=1);\n\necho 'ok';\n");
        symlink('AGENTS.md', $this->directory . '/CLAUDE.md');
        $this->commit();
        $check = $this->cli(['check', '--all']);
        self::assertSame(0, $check->getExitCode(), $check->getErrorOutput());
        self::assertStringContainsString('Selected 1 PHP', $check->getOutput());
        mkdir($this->directory . '/bin');
        symlink('../source.php', $this->directory . '/bin/tool');
        $this->expectException(\InvalidArgumentException::class);
        (new PhpFiles())->filter($this->directory, ['bin/tool']);
    }

    /** Checks invalid invocations, unavailable history and executable config failures return errors. */
    public function testMalformedArgumentsConfigurationAndHistoryFail(): void
    {
        foreach ([
            ['check'],
            ['check', '--all', '--head=' . str_repeat('a', 40)],
            ['check', '--base=main', '--head=' . str_repeat('a', 40)],
            ['check', '--base=' . str_repeat('a', 40), '--head=' . str_repeat('a', 40)],
            ['check', '--all', '--fix'],
            ['check', '--all', '--config=missing.php'],
            ['check', '--all', '--directory='],
            ['check', '--all', '--config='],
            ['check', '--all', '--unknown'],
            ['check', '--all', 'unexpected'],
            ['check', '--all', '--config'],
            ['unknown'],
        ] as $arguments) {
            self::assertSame(2, $this->cli($arguments)->getExitCode(), json_encode($arguments));
        }
        $this->put('a.php', '<?php echo 1;');
        $this->put('ecs.php', '<?php throw new RuntimeException("broken config");');
        $this->commit();
        self::assertNotSame(0, $this->cli(['check', '--all', '--config=ecs.php'])->getExitCode());

        $this->put('ecs.php', '<?php return [];');
        self::assertNotSame(0, $this->cli(['check', '--all', '--config=ecs.php'])->getExitCode());
    }

    /** Native help needs no checkout, and standard option forms share the same checked behavior. */
    public function testNativeConsoleHelpAndSeparateOptionValues(): void
    {
        $this->put('source.php', "<?php\n\ndeclare(strict_types=1);\n\necho 'ok';\n");
        $this->commit();
        $check = $this->cli(['check', '--all', '--directory', $this->directory, '--no-interaction']);
        self::assertSame(0, $check->getExitCode(), $check->getErrorOutput());
        self::assertStringContainsString('Selected 1 PHP', $check->getOutput());

        $help = new Process([PHP_BINARY, dirname(__DIR__, 2) . '/bin/code-standards', 'help', 'check'], sys_get_temp_dir(), timeout: 10);
        self::assertSame(0, $help->run());
        self::assertStringContainsString('Usage:', $help->getOutput());
        self::assertStringContainsString('--base', $help->getOutput());
    }

    /** A real native-builder override is applied last without replacing the default preset or source bytes. */
    public function testExplicitPresetOverrideUsesNativeEcsConfiguration(): void
    {
        $bad = "<?php\n\ndeclare(strict_types=1);\n\n\$value=1;\n";
        $this->put('source.php', $bad);
        $this->commit();
        self::assertNotSame(0, $this->cli(['check', '--all'])->getExitCode());

        $autoload = var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true);
        $this->put('local-policy.php', '<?php require ' . $autoload . '; return \\FastForward\\CodeStandards\\Config\\ECSConfig::configure('
            . 'static function (\\Symplify\\EasyCodingStandard\\Configuration\\ECSConfigBuilder $config): void {'
            . '$config->withSkip([\\PhpCsFixer\\Fixer\\Operator\\BinaryOperatorSpacesFixer::class]); });');
        $check = $this->cli(['check', '--all', '--config', 'local-policy.php']);
        self::assertSame(0, $check->getExitCode(), $check->getOutput() . $check->getErrorOutput());
        self::assertSame($bad, file_get_contents($this->directory . '/source.php'));
    }

    /** Golden files expose style drift, preserved public documentation and explicit second-pass stability. */
    public function testGoldenPresetIsReadOnlyUntilFixAndPreservesContracts(): void
    {
        $fixtures = dirname(__DIR__) . '/Fixtures/';
        $original = [];

        foreach (['style', 'preservation', 'documentation', 'normative-contract'] as $name) {
            $original[$name] = file_get_contents($fixtures . $name . '.before.php.inc');
            $this->put($name . '.php', $original[$name]);
        }

        $this->commit();
        self::assertNotSame(0, $this->cli(['check', '--all'])->getExitCode());
        foreach ($original as $name => $bytes) {
            self::assertSame($bytes, file_get_contents($this->directory . '/' . $name . '.php'));
        }

        $fixed = $this->cli(['fix', '--all']);
        self::assertSame(0, $fixed->getExitCode(), $fixed->getOutput() . $fixed->getErrorOutput());
        foreach (array_keys($original) as $name) {
            self::assertSame(
                file_get_contents($fixtures . $name . '.after.php.inc'),
                file_get_contents($this->directory . '/' . $name . '.php'),
                $name,
            );
        }

        self::assertSame(0, $this->cli(['check', '--all'])->getExitCode());
        self::assertSame(0, $this->cli(['fix', '--all'])->getExitCode());
        foreach (array_keys($original) as $name) {
            self::assertSame(file_get_contents($fixtures . $name . '.after.php.inc'), file_get_contents($this->directory . '/' . $name . '.php'));
        }
    }

    /** Both formatter modes retain the owner's spacing between attributed command parameter groups. */
    public function testFormatterPreservesAttributedParameterSpacing(): void
    {
        $source = <<<'PHP'
<?php

declare(strict_types=1);

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;

#[AsCommand(
    name: 'example',
    description: 'Formatting fixture; never executed.',
)]
final class ExampleCommand
{
    public function __invoke(
        #[Option(description: 'All tracked files.')]
        bool $all = false,

        #[Option(description: 'Immutable base commit.')]
        ?string $base = null,
    ): int {
        return 0;
    }
}
PHP;
        $source .= "\n";
        $this->put('example.php', $source);
        $this->commit();

        $check = $this->cli(['check', '--all']);
        self::assertSame(0, $check->getExitCode(), $check->getOutput() . $check->getErrorOutput());
        self::assertSame($source, file_get_contents($this->directory . '/example.php'));
        self::assertSame(0, $this->cli(['fix', '--all'])->getExitCode());
        self::assertSame($source, file_get_contents($this->directory . '/example.php'));
    }

    /** ECS already loads the installation autoloader; a symlinked preset needs no vendor beside its real source. */
    public function testPresetCanLoadThroughSymlinkWithoutAnAdjacentVendor(): void
    {
        $this->put('source.php', "<?php\n\ndeclare(strict_types=1);\n\necho 'ok';\n");
        $this->put('package-source/config/ecs.php', file_get_contents(dirname(__DIR__, 2) . '/config/ecs.php'));
        mkdir($this->directory . '/linked');
        symlink('../package-source', $this->directory . '/linked/package');
        $this->commit();

        foreach (['check', 'fix'] as $command) {
            $result = $this->cli([$command, '--all', '--config=linked/package/config/ecs.php']);
            self::assertSame(0, $result->getExitCode(), $result->getOutput() . $result->getErrorOutput());
        }
        self::assertFileDoesNotExist($this->directory . '/package-source/vendor');
        self::assertSame("<?php\n\ndeclare(strict_types=1);\n\necho 'ok';\n", file_get_contents($this->directory . '/source.php'));
    }

    /** Runs the real default preset across two checkouts without erasing the first checkout's cache. */
    public function testDefaultCachesDoNotInvalidateAnotherCheckout(): void
    {
        $source = "<?php\n\ndeclare(strict_types=1);\n\nreturn 1;\n";
        $this->put('source.php', $source);
        $this->commit();
        $this->put('.build/project-b/source.php', $source);
        $second = $this->directory . '/.build/project-b';
        $temporary = $this->directory . '/.build/private-tmp';
        mkdir($temporary);
        $this->git(['init', '-b', 'main', $second]);
        $this->git(['-C', $second, 'add', 'source.php']);
        $environment = ['TMPDIR' => $temporary];
        $cache = $temporary . '/fast-forward-code-standards/' . hash('sha256', $this->directory);

        $first = $this->cli(['check', '--all'], $environment);
        self::assertSame(0, $first->getExitCode(), $first->getOutput() . $first->getErrorOutput());
        self::assertDirectoryExists($cache);
        file_put_contents($cache . '/owned-marker', 'project A cache');

        foreach (['check', 'fix', 'check', 'fix'] as $command) {
            $result = $this->cli([$command, '--all', '--directory=' . $second], $environment);

            self::assertSame(0, $result->getExitCode(), $result->getOutput() . $result->getErrorOutput());
            self::assertSame('project A cache', file_get_contents($cache . '/owned-marker'));
            self::assertSame($source, file_get_contents($second . '/source.php'));
            self::assertSame($source, file_get_contents($this->directory . '/source.php'));
            self::assertFileDoesNotExist($second . '/composer.lock');
        }

        $this->put('.build/explicit-ecs.php', '<?php return \\FastForward\\CodeStandards\\Config\\ECSConfig::configure('
            . 'static function (\\Symplify\\EasyCodingStandard\\Configuration\\ECSConfigBuilder $config): void {'
            . '$config->withCache(__DIR__ . "/explicit-cache", "consumer");});');
        $override = $this->cli(['check', '--all', '--config=.build/explicit-ecs.php'], $environment);

        self::assertSame(0, $override->getExitCode(), $override->getOutput() . $override->getErrorOutput());
        self::assertDirectoryExists($this->directory . '/.build/explicit-cache');
        self::assertSame('project A cache', file_get_contents($cache . '/owned-marker'));
    }

    /** A successful explicit fix must not hide a remaining violation after an EOF-sensitive formatter pass. */
    public function testSuccessfulFixCannotHideRemainingStyleViolations(): void
    {
        $this->put('source.php', '<?php echo 1;');
        $this->commit();
        $fix = $this->cli(['fix', '--all']);
        $after = file_get_contents($this->directory . '/source.php');
        $check = $this->cli(['check', '--all']);

        self::assertNotSame(0, $check->getExitCode(), $check->getOutput() . $check->getErrorOutput());
        self::assertSame($check->getExitCode(), $fix->getExitCode(), $fix->getOutput() . $check->getOutput());
        self::assertSame($after, file_get_contents($this->directory . '/source.php'));
        self::assertSame(0, $this->cli(['fix', '--all'])->getExitCode());
        $clean = file_get_contents($this->directory . '/source.php');

        self::assertSame(0, $this->cli(['check', '--all'])->getExitCode());
        self::assertSame(0, $this->cli(['fix', '--all'])->getExitCode());
        self::assertSame($clean, file_get_contents($this->directory . '/source.php'));
    }

    /** Applies arbitrary consumer patterns to tracked files, preserving Git negation, escape and parent-directory semantics. */
    public function testConsumerGitIgnoresFilterTrackedFilesDynamically(): void
    {
        $source = "<?php\n\ndeclare(strict_types=1);\n\necho 'ok';\n";
        $ignored = [
            'root-only.php', 'deep/scratch-one.php', 'bundle-42/data.php',
            '#tag.php', '!bang.php', 'space name.php', "line\nbreak.php",
            'module/drop.php', 'blocked-parent/keep.php',
        ];
        $eligible = [
            'source.php', 'deep/root-only.php', 'module/keep.php',
            'public/source.php', 'resources/source.php', 'backup/source.php',
            'global.php', 'info.php',
        ];
        $this->put('.gitignore', "# Consumer-owned rules\n/root-only.php\n**/scratch-*.php\nbundle-*/\n\\#tag.php\n\\!bang.php\nspace\\ name.php\nline?break.php\nblocked-parent/\n");
        $this->put('module/.gitignore', "*.php\n!keep.php\n");
        $this->put('blocked-parent/.gitignore', "!keep.php\n");
        foreach ([...$ignored, ...$eligible] as $path) {
            $this->put($path, $source);
        }
        $this->put('.build/global-ignore', "global.php\n");
        $this->git(['config', 'core.excludesFile', $this->directory . '/.build/global-ignore']);
        file_put_contents($this->directory . '/.git/info/exclude', "info.php\n");
        $this->git(['add', '-f', '--all']);
        $base = $this->commit();
        $selection = new FileSelection(new NativeProcessRunner());
        $selected = (new PhpFiles())->filter($this->directory, $selection->select($this->directory, null, null));
        $expected = array_map(fn(string $path): string => $this->directory . '/' . $path, $eligible);
        sort($expected, SORT_STRING);
        self::assertSame($expected, $selected);

        $this->put('root-only.php', str_replace("'ok'", "'ignored edit'", $source));
        $this->put('source.php', str_replace("'ok'", "'visible edit'", $source));
        $head = $this->commit();
        self::assertSame(['source.php'], $selection->select($this->directory, $base, $head));
        self::assertSame(0, $this->cli(['check', '--all'])->getExitCode());
        self::assertStringContainsString('blocked-parent/', file_get_contents($this->directory . '/.gitignore'));
    }

    /** Root and nested ignore changes/removals rescan unchanged eligible tracked code. */
    public function testChangedIgnorePoliciesInvalidateTheSelectedScope(): void
    {
        $this->put('unchanged.php', "<?php\n\ndeclare(strict_types=1);\n\necho 'ok';\n");
        $selection = new FileSelection(new NativeProcessRunner());

        foreach (['.gitignore', 'nested/.gitignore'] as $policy) {
            foreach (['modify', 'delete', 'rename'] as $operation) {
                $ignored = dirname($policy) . '/blocked.php';
                $ignored = str_starts_with($ignored, './') ? substr($ignored, 2) : $ignored;
                $this->put($policy, "blocked.php\n");
                $this->put($ignored, '<?php echo 1;');
                $this->git(['add', '-f', $ignored]);
                $base = $this->commit();
                self::assertNotContains($ignored, $selection->select($this->directory, null, null));

                if ('delete' === $operation) {
                    $this->git(['rm', $policy]);
                } elseif ('rename' === $operation) {
                    $this->git(['mv', $policy, $policy . '.archive']);
                } else {
                    $this->put($policy, "different.php\n");
                }
                $head = $this->commit();
                $selected = $selection->select($this->directory, $base, $head);
                self::assertContains('unchanged.php', $selected, $policy . ':' . $operation);
                self::assertContains($ignored, $selected, $policy . ':' . $operation);
            }
        }
    }

    /** Case-folding filesystems can read mixed-case ignore names; conservatively rescan on every host. */
    public function testCaseVariantIgnorePolicyChangesInvalidateTheSelectedScope(): void
    {
        $this->put('unchanged.php', "<?php\n\ndeclare(strict_types=1);\n\necho 'ok';\n");
        $selection = new FileSelection(new NativeProcessRunner());

        foreach (['.GiTiGnOrE', 'nested/.GiTiGnOrE'] as $policy) {
            $ignored = dirname($policy) . '/bad.php';
            $ignored = str_starts_with($ignored, './') ? substr($ignored, 2) : $ignored;
            $this->put($policy, "bad.php\n");
            $this->put($ignored, "<?php invalid syntax !!!\n");
            $this->git(['add', '-f', $ignored]);
            $base = $this->commit();
            $nativeIgnored = array_filter(explode("\0", $this->git([
                'ls-files', '--cached', '--ignored', '--exclude-per-directory=.gitignore', '-z',
            ])));
            if (is_file(dirname($this->directory . '/' . $policy) . '/.gitignore')) {
                self::assertContains($ignored, $nativeIgnored, 'Git must actually read the mixed-case policy on a case-folding filesystem.');
                self::assertNotContains($ignored, $selection->select($this->directory, null, null));
            } else {
                self::assertNotContains($ignored, $nativeIgnored, 'A case-sensitive filesystem does not activate the differently named policy.');
            }

            $this->put($policy, "different.php\n");
            $head = $this->commit();
            $selected = $selection->select($this->directory, $base, $head);

            self::assertContains('unchanged.php', $selected, $policy);
            self::assertContains($ignored, $selected, $policy);
            self::assertNotSame(0, $this->cli(['check', '--base=' . $base, '--head=' . $head])->getExitCode());
            self::assertSame("<?php invalid syntax !!!\n", file_get_contents($this->directory . '/' . $ignored));
        }
    }

    /** A missing Git executable fails explicitly; no parser fallback silently changes the consumer scope. */
    public function testMissingGitFailsInsteadOfIgnoringConsumerRules(): void
    {
        $result = $this->cli(['check', '--all'], ['PATH' => $this->directory . '/no-executables']);

        self::assertSame(2, $result->getExitCode());
        self::assertStringContainsString('git', strtolower($result->getErrorOutput()));
    }

    /** Linked worktrees use a .git file; a non-Git project still fails explicitly rather than silently passing. */
    public function testLinkedWorktreeMetadataFileAndNonGitProjectScope(): void
    {
        $this->put('source.php', "<?php\n\ndeclare(strict_types=1);\n\necho 'ok';\n");
        $this->commit();
        $linked = $this->directory . '/.build/linked';
        $this->git(['worktree', 'add', '--detach', $linked, 'HEAD']);

        self::assertFileExists($linked . '/.git');
        self::assertFalse(is_dir($linked . '/.git'));
        self::assertSame(0, $this->cli(['check', '--all', '--directory=' . $linked])->getExitCode());

        $plain = $this->directory . '-plain';
        mkdir($plain);
        file_put_contents($plain . '/source.php', '<?php broken source');

        try {
            $identity = new Process(['git', 'rev-parse', '--is-inside-work-tree'], $plain);
            $identity->run();
            self::assertFalse($identity->isSuccessful(), 'The fixture must actually be outside Git.');

            $result = $this->cli(['check', '--all', '--directory=' . $plain]);
            self::assertSame(2, $result->getExitCode());
            self::assertNotSame('', $result->getErrorOutput());
        } finally {
            unlink($plain . '/source.php');
            rmdir($plain);
        }
    }

    /** Writes a synthetic fixture beneath the disposable test root, creating its parents. */
    private function put(string $path, string $content): void
    {
        $parent = dirname($this->directory . '/' . $path);
        if (!is_dir($parent)) {
            mkdir($parent, recursive: true);
        }
        file_put_contents($this->directory . '/' . $path, $content);
    }

    /** Captures Git fixture output through the production shell-free transport. */
    private function git(array $arguments): string
    {
        return (new NativeProcessRunner())->capture(['git', ...$arguments], $this->directory);
    }

    /** Commits fixture changes without hooks and returns the exact resulting commit identity. */
    private function commit(): string
    {
        $this->git(['add', '--all']);
        $this->git(['-c', 'core.hooksPath=/dev/null', 'commit', '--allow-empty', '-m', 'fixture']);

        return trim($this->git(['rev-parse', 'HEAD']));
    }

    /**
     * Runs the real packaged binary in the fixture with bounded timeout and captured diagnostics.
     *
     * @param list<string> $arguments Explicit CLI arguments.
     * @param array<string, string> $environment Invocation-local overrides, including isolated test temp directories.
     */
    private function cli(array $arguments, array $environment = []): Process
    {
        $process = new Process([PHP_BINARY, dirname(__DIR__, 2) . '/bin/code-standards', ...$arguments], $this->directory, $environment, timeout: 60);
        $process->run();

        return $process;
    }

    /** Lists both tracked files and unexpected new files to detect incidental check writes. */
    private function trackedAndUntrackedSources(): array
    {
        return array_values(array_filter(explode("\0", $this->git(['ls-files', '-z', '--cached', '--others', '--exclude-standard']))));
    }
}
