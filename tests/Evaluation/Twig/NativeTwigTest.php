<?php

declare(strict_types=1);

namespace FastForward\CodeStandards\Tests\Evaluation\Twig;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/** Exercises the locked Twig tools without loading their dependencies into PHPUnit. */
final class NativeTwigTest extends TestCase
{
    private string $autoload;
    private string $directory;

    /** @var array<string, string|false> */
    private array $environment;

    /** @var list<string> */
    private array $selected;

    /** @var array<string, string> */
    private array $dependencies;

    protected function setUp(): void
    {
        $this->autoload = $this->runtime(getenv('TWIG_EVALUATION_AUTOLOAD'));
        $temporary = realpath(getenv('TWIG_EVALUATION_TEMP') ?: sys_get_temp_dir());
        $repository = dirname(__DIR__, 3) . '/';
        if (false === $temporary || !is_dir($temporary) || str_starts_with($temporary . '/', $repository) || str_starts_with($this->autoload, $repository)) {
            throw new InvalidArgumentException('Evaluation runtime and temporary fixtures must be provisioned outside the checkout.');
        }

        $this->dependencies = $this->hashes(__DIR__, ['composer.json', 'composer.lock']);
        $this->directory = $temporary . '/code-standards-twig-' . bin2hex(random_bytes(12)) . '/consumer';
        $directory = $this->directory;
        (new Filesystem())->mkdir([$directory . '/templates', $directory . '/vendor', $directory . '/.runtime/tmp'], 0700);
        $this->environment = [
            'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
            'PHPRC' => getenv('PHPRC'),
            'PHP_INI_SCAN_DIR' => getenv('PHP_INI_SCAN_DIR'),
            'HOME' => $directory . '/.runtime',
            'TMPDIR' => $directory . '/.runtime/tmp',
            'GIT_CONFIG_GLOBAL' => '/dev/null',
            'GIT_CONFIG_NOSYSTEM' => '1',
        ] + array_fill_keys(array_keys(getenv()), false);

        file_put_contents($directory . '/composer.json', '{"name":"fixture/twig-consumer"}');
        file_put_contents($directory . '/composer.lock', '{"packages":[]}');
        file_put_contents($directory . '/.gitignore', "/vendor/\n/.runtime/\n/templates/gitignored.twig\n");
        file_put_contents($directory . '/vendor/autoload.php', '<?php file_put_contents(__DIR__."/../autoload-executed", "unexpected");');
        foreach (['keep a.twig', "keep\nline.twig", 'excluded.twig', 'unselected.twig', 'gitignored.twig'] as $name) {
            file_put_contents($directory . '/templates/' . $name, "{{value}}\n");
        }
        file_put_contents($directory . '/templates/grammar.twig', "{% if true %}\n");
        file_put_contents($directory . '/templates/custom.twig', "{% fixture_mark %}{{ application_function() }}{% include 'not-present.twig' %}\n");
        file_put_contents($directory . '/../outside.twig', "{{outside}}\n");
        copy(__DIR__ . '/fixtures/native-config.php', $directory . '/native-config.php');

        $this->git('init', '-q');
        $this->git('add', '--all');
        $this->git('add', '-f', '--', 'templates/gitignored.twig');
        $ignored = explode("\0", $this->git('ls-files', '--cached', '--ignored', '--exclude-per-directory=.gitignore', '-z'));
        $tracked = explode("\0", $this->git('ls-files', '-z'));
        $this->selected = array_values(array_intersect(array_diff($tracked, $ignored), [
            'templates/keep a.twig', "templates/keep\nline.twig", 'templates/excluded.twig', 'templates/gitignored.twig',
        ]));
    }

    protected function tearDown(): void
    {
        if (!isset($this->directory)) {
            return;
        }
        try {
            self::assertFileDoesNotExist($this->directory . '/autoload-executed');
            self::assertFileDoesNotExist($this->directory . '/.twig-cs-fixer.cache');
            self::assertSame($this->dependencies, $this->hashes(__DIR__, ['composer.json', 'composer.lock']));
        } finally {
            (new Filesystem())->remove(dirname($this->directory));
        }
    }

    public function testPublishedRuntimeMatchesTheReviewedSources(): void
    {
        $installed = json_decode(file_get_contents(dirname($this->autoload) . '/composer/installed.json'), true, flags: JSON_THROW_ON_ERROR);
        $packages = array_column($installed['packages'], null, 'name');
        foreach ([
            'vincentlanglet/twig-cs-fixer' => ['4.1.1', '53c1234b6e5d87ac2beaf686774bba013697f9c5'],
            'twig/twig' => ['3.30.0', '8c737079b726af72ff8ef3c595be9f6a810ea1ef'],
        ] as $name => [$version, $reference]) {
            self::assertArrayHasKey($name, $packages);
            self::assertSame($version, ltrim($packages[$name]['version'], 'v'));
            self::assertSame($reference, $packages[$name]['source']['reference']);
        }
    }

    public function testMissingLoaderRequiresExplicitProvisioning(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('never installs dependencies');
        $this->runtime(false);
    }

    public function testFinderNarrowsGitSelectionAndEmitsDeterministicJson(): void
    {
        self::assertNotContains('templates/gitignored.twig', $this->selected);
        $before = $this->snapshot();
        $check = $this->evaluate(1);
        $json = json_decode($check, true, flags: JSON_THROW_ON_ERROR);
        $reported = array_values(array_unique(array_column(array_column($json, 'location'), 'path')));
        self::assertSame(["templates/keep\nline.twig", 'templates/keep a.twig'], $reported);
        self::assertStringContainsString('keep\\nline.twig', $check);
        self::assertSame($check, $this->evaluate(1));
        self::assertSame($before, $this->snapshot());
    }

    public function testNativeCliPathsReplaceFinderAndCacheIsDisabled(): void
    {
        $probe = $this->evaluate(0, 'resolve', [$this->directory . '/templates/excluded.twig']);
        self::assertSame(['files' => 1, 'cacheManager' => null, 'cacheFile' => null], json_decode($probe, true, flags: JSON_THROW_ON_ERROR));
    }

    public function testConsumerOverridesAndRemovalsTakePrecedence(): void
    {
        $before = $this->snapshot();
        $config = file_get_contents($this->directory . '/native-config.php');
        foreach ([
            'overrideRule(new TwigCsFixer\\Rules\\Delimiter\\DelimiterSpacingRule(beforeOverride: ["}}" => 0], afterOverride: ["{{" => 0]))',
            'removeRule(TwigCsFixer\\Rules\\Delimiter\\DelimiterSpacingRule::class)',
        ] as $rule) {
            $policy = str_replace('return $config;', '$config->getRuleset()->' . $rule . '; return $config;', $config, $count);
            self::assertSame(1, $count);
            file_put_contents($this->directory . '/policy.php', $policy);
            $this->evaluate(0, config: 'policy.php');
            self::assertSame($before, $this->snapshot());
        }
    }

    public function testExplicitFixOnlyChangesSelectedFilesAndIsIdempotent(): void
    {
        $before = $this->snapshot();
        $this->evaluate(0, 'fix');
        $fixed = $this->snapshot();
        foreach (["templates/keep\nline.twig", 'templates/keep a.twig'] as $path) {
            self::assertSame("{{ value }}\n", file_get_contents($this->directory . '/' . $path));
            $before[$path] = $fixed[$path];
        }
        self::assertSame($before, $fixed);
        $this->evaluate(0);
        $this->evaluate(0, 'fix');
        self::assertSame($fixed, $this->snapshot());
    }

    public function testGrammarErrorsPreventAllWrites(): void
    {
        $before = $this->snapshot();
        $grammar = $this->evaluate(1, 'fix', ['templates/grammar.twig', 'templates/keep a.twig']);
        $syntax = json_decode($grammar, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('critical', $syntax[0]['severity']);
        self::assertSame($before, $this->snapshot());
    }

    public function testCustomTagsRequireRegistrationAndParsingNeverRenders(): void
    {
        $custom = ['templates/custom.twig'];
        $this->evaluate(0, paths: $custom);
        self::assertFileExists($this->directory . '/tag-parsed');
        self::assertFileDoesNotExist($this->directory . '/function-called');
        file_put_contents($this->directory . '/bare.php', '<?php $config = new TwigCsFixer\\Config\\Config(); $config->setFinder((new TwigCsFixer\\File\\Finder())->in(__DIR__."/templates")); return $config;');
        $this->evaluate(1, paths: $custom, config: 'bare.php');
    }

    private function runtime(string|false $autoload): string
    {
        $path = false !== $autoload && str_starts_with($autoload, '/') ? realpath($autoload) : false;
        if (false === $path || !is_file($path)) {
            throw new InvalidArgumentException('Set TWIG_EVALUATION_AUTOLOAD to the isolated absolute vendor/autoload.php. The evaluation never installs dependencies.');
        }

        return $path;
    }

    private function git(string ...$arguments): string
    {
        return (new Process(['git', ...$arguments], $this->directory, $this->environment, timeout: 20))->mustRun()->getOutput();
    }

    /** @param list<string>|null $paths Git-eligible paths before applying the native Finder. */
    private function evaluate(int $status, string $mode = 'check', ?array $paths = null, string $config = 'native-config.php'): string
    {
        $worker = new Process(
            [PHP_BINARY, __DIR__ . '/worker.php', $this->autoload, $this->directory, $config, $mode, ...($paths ?? $this->selected)],
            $this->directory,
            $this->environment,
            timeout: 20,
        );
        self::assertSame($status, $worker->run(), $worker->getErrorOutput());
        self::assertJson($worker->getOutput());

        return $worker->getOutput();
    }

    /** @return array<string, string> Hash all owned inputs, including paths outside the effective selection. */
    private function snapshot(): array
    {
        return $this->hashes($this->directory, [
            'composer.json', 'composer.lock', 'native-config.php', 'templates/keep a.twig', "templates/keep\nline.twig",
            'templates/excluded.twig', 'templates/unselected.twig', 'templates/gitignored.twig', 'templates/grammar.twig',
            'templates/custom.twig', '../outside.twig',
        ]);
    }

    /**
     * @param list<string> $paths
     * @return array<string, string>
     */
    private function hashes(string $directory, array $paths): array
    {
        $result = [];
        foreach ($paths as $path) {
            $result[$path] = hash_file('sha256', $directory . '/' . $path);
        }

        return $result;
    }
}
