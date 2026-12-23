<?php

declare(strict_types=1);

namespace FastForward\CodeStandards\Config;

use FastForward\CodeStandards\Sniff\MultilineBooleanConditionSniff;
use FastForward\CodeStandards\Sniff\MultilineConditionSpacingSniff;
use PhpCsFixer\Fixer\ControlStructure\TrailingCommaInMultilineFixer;
use PhpCsFixer\Fixer\FunctionNotation\MethodArgumentSpaceFixer;
use PhpCsFixer\Fixer\Phpdoc\GeneralPhpdocAnnotationRemoveFixer;
use PhpCsFixer\Fixer\Phpdoc\NoEmptyPhpdocFixer;
use PhpCsFixer\Fixer\Phpdoc\NoSuperfluousPhpdocTagsFixer;
use PhpCsFixer\Fixer\Phpdoc\PhpdocAlignFixer;
use PhpCsFixer\Fixer\Phpdoc\PhpdocNoEmptyReturnFixer;
use PhpCsFixer\Fixer\Whitespace\NoExtraBlankLinesFixer;
use RuntimeException;
use Symplify\EasyCodingStandard\Configuration\ECSConfigBuilder;

/** A deliberately non-risky PER Coding Style 3.0 preset for extraction. */
final class ECSConfig
{
    /**
     * Returns native ECS defaults with explicit consumer overrides applied last.
     *
     * @param callable(ECSConfigBuilder):void|null $customize Native rule imports, skips or overrides; null uses the preset unchanged.
     * @return ECSConfigBuilder The native builder, ready to return from an explicit ECS configuration file.
     * @throws RuntimeException When the checkout or owned policy source cannot be identified for cache isolation.
     */
    public static function configure(?callable $customize = null): ECSConfigBuilder
    {
        $config = (new ECSConfigBuilder())
            ->withPreparedSets(perCs: true)
            ->withRules([MultilineBooleanConditionSniff::class, MultilineConditionSpacingSniff::class])
            ->withSkip([
                NoSuperfluousPhpdocTagsFixer::class,
                NoEmptyPhpdocFixer::class,
                PhpdocNoEmptyReturnFixer::class,
                GeneralPhpdocAnnotationRemoveFixer::class,
            ])
            ->withConfiguredRule(TrailingCommaInMultilineFixer::class, [
                'after_heredoc' => true,
                'elements' => ['arguments', 'array_destructuring', 'arrays', 'match'],
            ])
            ->withConfiguredRule(MethodArgumentSpaceFixer::class, ['on_multiline' => 'ignore'])
            ->withConfiguredRule(PhpdocAlignFixer::class, ['align' => 'left'])
            ->withConfiguredRule(NoExtraBlankLinesFixer::class, ['tokens' => ['use']])
            ->withCache(self::cacheDirectory())
            ->withoutParallel();
        if (null !== $customize) {
            $customize($config);
        }

        return $config;
    }

    /** Source installations reuse temporary caches; extracted distributions keep caches within their exclusive lifetime. */
    private static function cacheDirectory(): string
    {
        $directory = getcwd();
        if (false === $directory) {
            throw new RuntimeException('Cannot determine the checkout directory for the ECS cache.');
        }

        $installation = dirname(__DIR__, 2);
        $cacheRoot = is_file($installation . '/.phar-runtime')
            ? $installation . '/.cache/ecs'
            : sys_get_temp_dir() . '/fast-forward-code-standards';

        return $cacheRoot . '/' . hash('sha256', $directory) . '/' . self::policyFingerprint();
    }

    /** Includes both source bytes and installation paths so an unchanged consumer cannot retain an older owned rule result. */
    private static function policyFingerprint(): string
    {
        $paths = [
            __FILE__,
            dirname(__DIR__) . '/Sniff/MultilineBooleanConditionSniff.php',
            dirname(__DIR__) . '/Sniff/MultilineConditionSpacingSniff.php',
        ];
        $sources = [];
        foreach ($paths as $path) {
            $hash = hash_file('sha256', $path);
            if (false === $hash) {
                throw new RuntimeException('Cannot fingerprint formatter policy source: ' . $path);
            }

            $sources[$path] = $hash;
        }

        return hash('sha256', serialize($sources));
    }
}
