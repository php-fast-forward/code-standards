<?php

declare(strict_types=1);

namespace FastForward\CodeStandards\Tests\Distribution;

use DOMDocument;
use FilesystemIterator;
use Phar;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/** Exercises one freshly built executable through all three Composer installation routes. */
final class PharConsumerTest extends TestCase
{
    private string $root;

    private float $deadline;

    /** @var array<string, string|false> */
    private array $environment;

    /** Isolates Composer, Git and the extracted runtimes from the contributor's settings. */
    protected function setUp(): void
    {
        $this->deadline = microtime(true) + 600;
        $this->root = realpath(sys_get_temp_dir()) . '/standards-package-' . bin2hex(random_bytes(12));
        mkdir($this->root, 0700);
        mkdir($this->root . '/temporary', 0700);
        $this->environment = [
            'COMPOSER_HOME' => $this->root . '/composer-home',
            'COMPOSER_CACHE_DIR' => $this->root . '/composer-cache',
            'GIT_CONFIG_GLOBAL' => '/dev/null',
            'GIT_CONFIG_SYSTEM' => '/dev/null',
            'GIT_TERMINAL_PROMPT' => '0',
            'TMPDIR' => $this->root . '/temporary',
        ];
        foreach (array_keys(getenv()) as $name) {
            if (str_starts_with($name, 'COMPOSER') || str_starts_with($name, 'GIT_')) {
                $this->environment[$name] ??= false;
            }
        }
    }

    /** Removes only this test's private tree, including incomplete installs. */
    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    /** Checks the candidate before installing from either its archive or its Git commit. */
    public function testCompiledDistributionRunsInDisposableConsumers(): void
    {
        $binary = getenv('STANDARDS_PHAR');
        self::assertIsString($binary, 'Set STANDARDS_PHAR to the freshly compiled executable.');
        self::assertNotSame('', $binary);
        self::assertFileExists($binary);
        self::assertTrue(is_executable($binary), $binary);
        self::assertFalse(is_link($binary));

        $source = dirname(__DIR__, 2);
        $this->assertPayload($binary, $source);
        $metadata = $this->package($binary, $source);
        foreach (['local', 'global', 'source'] as $mode) {
            $consumer = $this->root . '/' . $mode;
            $this->environment['COMPOSER_HOME'] = 'global' === $mode ? $consumer : $this->root . '/composer-home';
            $proxy = $this->install($consumer, $mode, $metadata);
            $this->assertCommands($consumer, $proxy);
            $this->assertConsumerRules($proxy);
        }
    }

    /** Verifies source and resource bytes and compares every installed library with the lock. */
    private function assertPayload(string $binary, string $source): void
    {
        copy($binary, $this->root . '/inspect.phar');
        $payload = new Phar($this->root . '/inspect.phar');
        self::assertFalse(isset($payload['vendor/povils/phpmnd/demo.gif']));
        foreach ($this->inputHashes($source) as $path => $expected) {
            self::assertTrue(isset($payload[$path]), $path);
            self::assertSame($expected, hash('sha256', $payload[$path]->getContent()), $path);
        }

        $installed = json_decode($payload['vendor/composer/installed.json']->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $lock = json_decode(file_get_contents($source . '/composer.lock'), true, flags: JSON_THROW_ON_ERROR);
        $locked = array_column(array_merge($lock['packages'], $lock['packages-dev']), 'version', 'name');
        self::assertFalse($installed['dev']);
        foreach ($installed['packages'] as $package) {
            self::assertNotSame('phpunit/phpunit', $package['name']);
            self::assertSame($locked[$package['name']] ?? null, $package['version'], $package['name']);
        }
    }

    /** @return array<string, mixed> One fixture version with both dist and source install routes. */
    private function package(string $binary, string $source): array
    {
        $package = $this->root . '/package';
        mkdir($package);
        foreach (['src', 'config', 'bin', 'docs', 'composer.json', 'composer.lock', 'LICENSE', 'README.md', 'resources', '.gitattributes'] as $path) {
            $this->copyTree($source . '/' . $path, $package . '/' . $path);
        }
        $this->copyTree($binary, $package . '/dist/code-standards');
        chmod($package . '/dist/code-standards', 0755);

        $this->execute(['git', 'init', '-q', '-b', 'main'], $package);
        $this->execute(['git', 'add', '-f', '.'], $package);
        $this->execute(['git', '-c', 'user.name=Package Fixture', '-c', 'user.email=fixture@example.invalid', '-c', 'commit.gpgsign=false', '-c', 'core.hooksPath=/dev/null', 'commit', '-qm', 'Disposable compiled fixture'], $package);
        $reference = trim($this->execute(['git', 'rev-parse', 'HEAD'], $package));
        $this->execute(['git', 'archive', '--format=zip', '--output=' . $this->root . '/git.zip', 'HEAD'], $package);
        $this->execute(['composer', 'archive', '--format=zip', '--dir=' . $this->root, '--file=composer', '--no-plugins', '--no-scripts'], $package);

        $git = ArchiveContents::hashes($this->root . '/git.zip');
        self::assertSame($git, ArchiveContents::hashes($this->root . '/composer.zip'));
        self::assertSame(hash_file('sha256', $binary), $git['dist/code-standards'] ?? null);
        foreach (array_keys($git) as $path) {
            self::assertDoesNotMatchRegularExpression('~^(?:src|config|bin|tests|scripts)/~', $path);
        }
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source . '/resources', FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile()) {
                $path = substr($file->getPathname(), strlen($source) + 1);
                self::assertSame(hash_file('sha256', $file->getPathname()), $git[$path] ?? null, $path);
            }
        }

        $metadata = json_decode(file_get_contents($package . '/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        $metadata['version'] = 'dev-fixture';
        $metadata['dist'] = ['type' => 'zip', 'url' => $this->root . '/git.zip'];
        $metadata['source'] = ['type' => 'git', 'url' => $package, 'reference' => $reference];

        return $metadata;
    }

    /** @param array<string, mixed> $metadata Fixture metadata with Packagist disabled. */
    private function install(string $consumer, string $mode, array $metadata): string
    {
        mkdir($consumer);
        $this->writeJson($consumer . '/composer.json', [
            'name' => 'fixture/consumer',
            'repositories' => [['type' => 'package', 'package' => $metadata], ['packagist.org' => false]],
        ]);
        $prefix = 'global' === $mode ? ['composer', 'global'] : ['composer'];
        $this->execute([...$prefix, 'require', 'source' === $mode ? '--prefer-source' : '--prefer-dist', '--no-scripts', '--no-plugins', '--no-interaction', 'fast-forward/code-standards:dev-fixture'], $consumer);
        $this->execute([...$prefix, 'install', '--no-dev', '--no-scripts', '--no-plugins', '--no-interaction'], $consumer);
        $lock = json_decode(file_get_contents($consumer . '/composer.lock'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['fast-forward/code-standards'], array_column($lock['packages'], 'name'));
        self::assertSame('source' === $mode, is_dir($consumer . '/vendor/fast-forward/code-standards/src'));
        $proxy = $consumer . '/vendor/bin/code-standards';
        self::assertStringContainsString('dist/code-standards', file_get_contents($proxy));

        return $proxy;
    }

    /** Checks native diagnostics, read-only previews, repeat fixes and cache lifetime. */
    private function assertCommands(string $consumer, string $proxy): void
    {
        $this->execute([PHP_BINARY, $proxy, 'list', '--raw'], $consumer);
        $this->execute(['git', 'init', '-q'], $consumer);
        file_put_contents($consumer . '/source.php', '<?php function values($value) { if ($value === 42) { return array(1, 2); } return array(); }' . PHP_EOL);
        file_put_contents($consumer . '/policy.php', '<?php return \\Rector\\Config\\RectorConfig::configure()->withPhpVersion(80300)->withoutParallel()->withCache(__DIR__."/.cache")->withPaths([__DIR__."/source.php"])->withRules([\\Rector\\Php54\\Rector\\Array_\\LongArrayToShortArrayRector::class]);');
        file_put_contents($consumer . '/ecs.php', <<<'CONFIG'
<?php
if (getcwd() !== __DIR__) {
    throw new RuntimeException('Consumer cwd changed');
}
$runtime = dirname((new ReflectionClass(FastForward\CodeStandards\Config\ECSConfig::class))->getFileName(), 3);
file_put_contents(__DIR__ . '/probe.json', json_encode(['runtime' => $runtime, 'mode' => fileperms($runtime) & 0777]));
return FastForward\CodeStandards\Config\ECSConfig::configure();
CONFIG);
        file_put_contents($consumer . '/composer.lock', '{"fixture":"untouched"}');
        $this->execute(['git', 'add', 'source.php'], $consumer);
        $inputs = ['source.php', 'policy.php', 'ecs.php', 'composer.json', 'composer.lock'];
        $before = array_map(static fn(string $path) => hash_file('sha256', $consumer . '/' . $path), $inputs);
        $check = $this->execute([PHP_BINARY, $proxy, 'check', '--all', '--config=ecs.php'], $consumer, 2);
        $probe = json_decode(file_get_contents($consumer . '/probe.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(0700, $probe['mode']);
        self::assertFileDoesNotExist($probe['runtime']);
        self::assertStringContainsString('begin diff', $check);

        $rector = $this->execute([PHP_BINARY, $proxy, 'refactor', '--config=policy.php'], $consumer, 2);
        self::assertStringContainsString('LongArrayToShortArrayRector', $rector);
        $mnd = $this->execute([PHP_BINARY, $proxy, 'magic-numbers', '--all'], $consumer, 1);
        self::assertStringContainsString('42', $mnd);
        $normalized = $this->execute([PHP_BINARY, $proxy, 'normalize-composer'], $consumer, 1);
        self::assertStringContainsString('composer.lock is not fresh', $normalized);
        if (extension_loaded('dom')) {
            $xml = $this->execute([PHP_BINARY, $proxy, 'magic-numbers', '--all', '--format=xml'], $consumer, 1);
            $document = new DOMDocument();
            self::assertTrue($document->loadXML($xml));
            self::assertGreaterThanOrEqual(1, (int) $document->documentElement->getAttribute('errorCount'));
        }
        self::assertSame($before, array_map(static fn(string $path) => hash_file('sha256', $consumer . '/' . $path), $inputs));

        $fixedSource = null;
        foreach (['fix', 'check', 'fix', 'check'] as $operation) {
            $this->execute([PHP_BINARY, $proxy, $operation, '--all', '--config=ecs.php'], $consumer);
            $sourceHash = hash_file('sha256', $consumer . '/source.php');
            $fixedSource ??= $sourceHash;
            self::assertSame($fixedSource, $sourceHash);
            $repeatProbe = json_decode(file_get_contents($consumer . '/probe.json'), true, flags: JSON_THROW_ON_ERROR);
            self::assertFileDoesNotExist($repeatProbe['runtime']);
            self::assertDirectoryDoesNotExist($this->root . '/temporary/fast-forward-code-standards');
        }
        file_put_contents($consumer . '/override.php', '<?php return FastForward\\CodeStandards\\Config\\ECSConfig::configure()->withCache(__DIR__ . "/explicit-cache");');
        $this->execute([PHP_BINARY, $proxy, 'check', '--all', '--config=override.php'], $consumer);
        self::assertDirectoryExists($consumer . '/explicit-cache');

        file_put_contents($consumer . '/vendor/autoload.php', '<?php throw new RuntimeException("Unexpected consumer loader");');
        $this->execute([PHP_BINARY, $proxy, 'list', '--raw'], $consumer);
    }

    /** Exercises explicit runtime, development and dependency autoloading through the installed proxy. */
    private function assertConsumerRules(string $executable): void
    {
        $directory = $this->root . '/temporary/consumer-rules-' . bin2hex(random_bytes(8));
        mkdir($directory, 0700);
        $template = file_get_contents(dirname(__DIR__, 2) . '/tests/Fixtures/BootstrapFixer.php.inc');
        $rules = [
            'FixtureRuntime' => 'runtime-rules',
            'FixtureDevelopment' => 'development-rules',
            'FixturePackage' => 'package/src',
        ];
        foreach ($rules as $namespace => $path) {
            mkdir($directory . '/' . $path, 0755, true);
            file_put_contents($directory . '/' . $path . '/BootstrapFixer.php', str_replace(
                ['CodeStandardsFixture', 'Fixture/replace_marker', 'needs-fix', "'fixed'"],
                [$namespace, $namespace . '/replace_marker', $namespace . '-before', "'" . $namespace . "-after'"],
                $template,
            ));
        }
        $this->writeJson($directory . '/package/composer.json', [
            'name' => 'fixture/development-rules',
            'version' => '1.0.0',
            'autoload' => ['psr-4' => ['FixturePackage\\' => 'src/']],
        ]);
        $this->writeJson($directory . '/composer.json', [
            'name' => 'fixture/consumer-rules',
            'repositories' => [['type' => 'path', 'url' => 'package', 'options' => ['symlink' => false]], ['packagist.org' => false]],
            'require-dev' => ['fixture/development-rules' => '1.0.0'],
            'autoload' => ['psr-4' => ['FixtureRuntime\\' => 'runtime-rules/']],
            'autoload-dev' => ['psr-4' => ['FixtureDevelopment\\' => 'development-rules/']],
        ]);
        $this->execute(['composer', 'update', '--no-plugins', '--no-scripts', '--no-interaction', '--no-progress', '--no-audit'], $directory);
        $installed = json_decode(file_get_contents($directory . '/vendor/composer/installed.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertContains('fixture/development-rules', $installed['dev-package-names']);

        $source = "<?php\n\ndeclare(strict_types=1);\n\n";
        foreach (array_keys($rules) as $namespace) {
            $source .= "echo '" . $namespace . "-before';\n";
        }
        file_put_contents($directory . '/source.php', $source);
        file_put_contents($directory . '/ecs.php', <<<'CONFIG'
<?php

require __DIR__ . '/vendor/autoload.php';
file_put_contents(__DIR__ . '/config-executed', 'explicit');

return FastForward\CodeStandards\Config\ECSConfig::configure()->withRules([
    FixtureRuntime\BootstrapFixer::class,
    FixtureDevelopment\BootstrapFixer::class,
    FixturePackage\BootstrapFixer::class,
]);
CONFIG);
        $this->execute(['git', 'init', '-q'], $directory);
        $this->execute(['git', 'add', 'source.php'], $directory);
        $metadata = ['composer.json', 'composer.lock', 'vendor/autoload.php', 'ecs.php'];
        $before = array_map(static fn(string $path) => hash_file('sha256', $directory . '/' . $path), $metadata);
        $this->execute([PHP_BINARY, $executable, 'check', '--all'], $directory);
        self::assertFileDoesNotExist($directory . '/config-executed');
        $output = $this->execute([PHP_BINARY, $executable, 'check', '--all', '--config=ecs.php'], $directory, 2);
        self::assertFileExists($directory . '/config-executed');
        self::assertSame($source, file_get_contents($directory . '/source.php'));
        foreach (array_keys($rules) as $namespace) {
            self::assertStringContainsString($namespace . '-after', $output);
        }
        $this->execute([PHP_BINARY, $executable, 'fix', '--all', '--config=ecs.php'], $directory);
        $fixed = file_get_contents($directory . '/source.php');
        foreach (array_keys($rules) as $namespace) {
            self::assertStringContainsString("'" . $namespace . "-after'", $fixed);
            self::assertStringNotContainsString($namespace . '-before', $fixed);
        }
        $this->execute([PHP_BINARY, $executable, 'check', '--all', '--config=ecs.php'], $directory);
        self::assertSame($fixed, file_get_contents($directory . '/source.php'));
        self::assertSame($before, array_map(static fn(string $path) => hash_file('sha256', $directory . '/' . $path), $metadata));
    }

    /** Copies complete package inputs without following symbolic links. */
    private function copyTree(string $source, string $target): void
    {
        self::assertFalse(is_link($source), $source);
        $filesystem = new Filesystem();
        if (!is_dir($source)) {
            $filesystem->copy($source, $target, true);

            return;
        }

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST) as $file) {
            self::assertFalse($file->isLink(), $file->getPathname());
        }
        $filesystem->mirror($source, $target);
    }

    /** @param array<mixed> $value */
    private function writeJson(string $path, array $value): void
    {
        file_put_contents($path, json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL);
    }

    /** @return array<string, string> Maintained inputs bound to the compiled payload. */
    private function inputHashes(string $root): array
    {
        $hashes = ['LICENSE' => hash_file('sha256', $root . '/LICENSE')];
        foreach (['src', 'config', 'bin', 'resources'] as $path) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $path, FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file->isFile()) {
                    $hashes[substr($file->getPathname(), strlen($root) + 1)] = hash_file('sha256', $file->getPathname());
                }
            }
        }
        ksort($hashes);

        return $hashes;
    }

    /** @param list<string> $arguments Native command with separate arguments and a bounded lifetime. */
    private function execute(array $arguments, string $directory, int $expected = 0): string
    {
        $remaining = $this->deadline - microtime(true);
        self::assertGreaterThan(0, $remaining, 'Consumer qualification exceeded 600 seconds.');
        $process = new Process($arguments, $directory, $this->environment, timeout: min(300, $remaining));
        $process->run();
        self::assertSame($expected, $process->getExitCode(), $process->getCommandLine() . PHP_EOL . $process->getOutput() . $process->getErrorOutput());

        return $process->getOutput();
    }
}
