<?php

declare(strict_types=1);

namespace FsControl\Test\Integrational;

use FsControl\Baseline\Baseline;
use FsControl\Core\PathNormalizer;
use FsControl\Core\Application;
use FsControl\Exception\ExtensionException;
use FsControl\Loader\ConfigurationLoader;
use FsControl\Loader\DirectoryTreeLoader;
use PHPUnit\Framework\TestCase;

use function fopen;
use function is_dir;
use function mkdir;
use function rewind;
use function rmdir;
use function scandir;
use function sort;
use function str_contains;
use function stream_get_contents;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

/**
 * @covers \FsControl\BuiltInExtension\SymfonyExcludeServiceChecker\Extension
 * @covers \FsControl\Core\Application
 */
class SymfonyExtensionTest extends TestCase
{
    private const NOT_EXCLUDED_CATEGORY = 'symfony_exclude_service_checker:not_excluded';
    private const BROKEN_CATEGORY = 'symfony_exclude_service_checker:broken';

    private string $baseDir;

    protected function setUp(): void
    {
        $baseDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('fs-control-ext-', true);
        mkdir($baseDir . '/config', 0777, true);
        mkdir($baseDir . '/src/Domain/Entity', 0777, true);
        mkdir($baseDir . '/src/Domain/View', 0777, true);
        $resolved = realpath($baseDir);
        self::assertNotFalse($resolved);
        $this->baseDir = $resolved;

        file_put_contents(
            $this->baseDir . '/config/services.yaml',
            "services:\n  'App\\\\':\n    resource: '../src'\n    exclude:\n      - '../src/Domain/Entity'\n",
        );
        file_put_contents(
            $this->baseDir . '/config.yaml',
            $this->fsControlConfig($this->baseDir . '/config/services.yaml'),
        );
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->baseDir);
    }

    /**
     * @test
     */
    public function itShouldFailAndReportTheNotExcludedPathWithoutABaseline(): void
    {
        $application = $this->buildApplication(null);
        $application->run();

        [$succeeded, $output] = $this->terminate($application);

        self::assertFalse($succeeded);
        self::assertStringContainsString('Not excluded paths', $output);
        self::assertStringContainsString('src/Domain/View', $this->relativize($output));
        self::assertSame(
            [self::NOT_EXCLUDED_CATEGORY => ['src/Domain/View']],
            $application->collectExtensionBaselineFindings(),
        );
    }

    /**
     * @test
     */
    public function itShouldSuppressABaselinedNotExcludedPath(): void
    {
        $baseline = Baseline::loadFromFile($this->writeBaseline('src/Domain/View'));
        $application = $this->buildApplication($baseline);
        $application->run();

        [$succeeded, $output] = $this->terminate($application);

        self::assertTrue($succeeded);
        self::assertSame('', $output);
    }

    /**
     * @test
     */
    public function itShouldSkipUnresolvableResourcesInsteadOfAborting(): void
    {
        // a glob resource and a parameter resource cannot be realpath()-ed; they must be
        // skipped, not abort the whole run. The valid resource must still be processed.
        file_put_contents(
            $this->baseDir . '/config/services.yaml',
            "services:\n"
            . "  'App\\\\':\n    resource: '../src'\n    exclude:\n      - '../src/Domain/Entity'\n"
            . "  'App\\\\Glob\\\\':\n    resource: '../src/Domain/Nope/*'\n"
            . "  'App\\\\Param\\\\':\n    resource: '%kernel.project_dir%/src'\n",
        );

        // boot() runs inside the constructor; before the fix this threw an ExtensionException.
        $application = $this->buildApplication(null);
        $application->run();

        self::assertSame(
            [self::NOT_EXCLUDED_CATEGORY => ['src/Domain/View']],
            $application->collectExtensionBaselineFindings(),
        );
    }

    /**
     * @test
     */
    public function itShouldAcceptAScalarExcludeAsASinglePattern(): void
    {
        // Symfony allows "exclude" to be a single string as well as a list of strings;
        // before the fix the string was iterated directly and emitted a foreach() warning.
        file_put_contents(
            $this->baseDir . '/config/services.yaml',
            "services:\n  'App\\\\':\n    resource: '../src'\n    exclude: '../src/Domain/Entity'\n",
        );

        $application = $this->buildApplication(null);
        $application->run();

        self::assertSame(
            [self::NOT_EXCLUDED_CATEGORY => ['src/Domain/View']],
            $application->collectExtensionBaselineFindings(),
        );
    }

    /**
     * @test
     */
    public function itShouldExpandBracesInAnExclude(): void
    {
        file_put_contents(
            $this->baseDir . '/config/services.yaml',
            "services:\n  'App\\\\':\n    resource: '../src'\n    exclude: '../src/{Domain/Entity,Kernel.php}'\n",
        );

        $application = $this->buildApplication(null);
        $application->run();

        self::assertSame(
            [self::NOT_EXCLUDED_CATEGORY => ['src/Domain/View']],
            $application->collectExtensionBaselineFindings(),
        );
    }

    /**
     * @test
     */
    public function itShouldExpandNestedBracesInAnExcludeList(): void
    {
        file_put_contents(
            $this->baseDir . '/config/services.yaml',
            "services:\n  'App\\\\':\n    resource: '../src'\n    exclude:\n"
            . "      - '../src/Domain/{Ent{ity,ry},Missing}'\n",
        );

        $application = $this->buildApplication(null);
        $application->run();

        self::assertSame(
            [self::NOT_EXCLUDED_CATEGORY => ['src/Domain/View']],
            $application->collectExtensionBaselineFindings(),
        );
    }

    /**
     * @test
     */
    public function itShouldReportABracePatternAsBrokenWhenNoAlternativeExists(): void
    {
        file_put_contents(
            $this->baseDir . '/config/services.yaml',
            "services:\n  'App\\\\':\n    resource: '../src'\n    exclude: '../src/{Missing,Gone}'\n",
        );

        $application = $this->buildApplication(null);
        $application->run();

        self::assertSame(
            [
                self::NOT_EXCLUDED_CATEGORY => ['src/Domain/Entity', 'src/Domain/View'],
                self::BROKEN_CATEGORY => ['config/services.yaml::../src/{Missing,Gone}'],
            ],
            $this->sortedFindings($application),
        );
    }

    /**
     * @test
     */
    public function itShouldResolveTheProjectDirParameterWhenProjectDirIsConfigured(): void
    {
        $this->useProjectDir($this->baseDir);
        file_put_contents(
            $this->baseDir . '/config/services.yaml',
            "services:\n  'App\\\\':\n    resource: '%kernel.project_dir%/src/'\n"
            . "    exclude: '%kernel.project_dir%/src/{Domain/Entity,Kernel.php}'\n",
        );

        $application = $this->buildApplication(null);
        $application->run();

        self::assertSame(
            [self::NOT_EXCLUDED_CATEGORY => ['src/Domain/View']],
            $application->collectExtensionBaselineFindings(),
        );
    }

    /**
     * @test
     */
    public function itShouldResolveTheProjectDirParameterInAGlobExclude(): void
    {
        $this->useProjectDir($this->baseDir);
        file_put_contents(
            $this->baseDir . '/config/services.yaml',
            "services:\n  'App\\\\':\n    resource: '../src'\n"
            . "    exclude:\n      - '%kernel.project_dir%/src/Domain/E*'\n",
        );

        $application = $this->buildApplication(null);
        $application->run();

        self::assertSame(
            [self::NOT_EXCLUDED_CATEGORY => ['src/Domain/View']],
            $application->collectExtensionBaselineFindings(),
        );
    }

    /**
     * @test
     */
    public function itShouldReportAMissingProjectDirPathAsBrokenWithTheOriginalPattern(): void
    {
        $this->useProjectDir($this->baseDir);
        file_put_contents(
            $this->baseDir . '/config/services.yaml',
            "services:\n  'App\\\\':\n    resource: '../src'\n"
            . "    exclude: '%kernel.project_dir%/src/Missing'\n",
        );

        $application = $this->buildApplication(null);
        $application->run();

        self::assertSame(
            [
                self::NOT_EXCLUDED_CATEGORY => ['src/Domain/Entity', 'src/Domain/View'],
                self::BROKEN_CATEGORY => ['config/services.yaml::%kernel.project_dir%/src/Missing'],
            ],
            $this->sortedFindings($application),
        );
    }

    /**
     * @test
     */
    public function itShouldSkipASectionUsingTheProjectDirParameterWithoutProjectDir(): void
    {
        file_put_contents(
            $this->baseDir . '/config/services.yaml',
            "services:\n"
            . "  'App\\\\':\n    resource: '../src'\n    exclude: '%kernel.project_dir%/src/Domain/Entity'\n"
            . "  'Other\\\\':\n    resource: '%kernel.project_dir%/src'\n    exclude: '../src/Domain/Entity'\n",
        );

        $application = $this->buildApplication(null);
        $application->run();

        [$succeeded] = $this->terminate($application);

        self::assertTrue($succeeded);
        self::assertSame([], $application->collectExtensionBaselineFindings());
    }

    /**
     * @test
     */
    public function itShouldFailOnANonExistentProjectDir(): void
    {
        $this->useProjectDir($this->baseDir . '/missing');

        $this->expectException(ExtensionException::class);
        $this->expectExceptionMessage('Cannot resolve a project_dir');

        $this->buildApplication(null);
    }

    /**
     * @test
     */
    public function itShouldExpandGlobConfigsToMatchingFiles(): void
    {
        // a "*" configs entry is expanded as a glob, so the single services.yaml is still found
        file_put_contents(
            $this->baseDir . '/config.yaml',
            $this->fsControlConfig($this->baseDir . '/config/*.yaml'),
        );

        $application = $this->buildApplication(null);
        $application->run();

        self::assertSame(
            [self::NOT_EXCLUDED_CATEGORY => ['src/Domain/View']],
            $application->collectExtensionBaselineFindings(),
        );
    }

    /**
     * @test
     */
    public function itShouldSkipGlobConfigsThatMatchNothing(): void
    {
        file_put_contents(
            $this->baseDir . '/config.yaml',
            $this->fsControlConfig($this->baseDir . '/config/missing/*.yaml'),
        );

        $application = $this->buildApplication(null);
        $application->run();

        [$succeeded] = $this->terminate($application);

        self::assertTrue($succeeded);
        self::assertSame([], $application->collectExtensionBaselineFindings());
    }

    private function buildApplication(?Baseline $baseline): Application
    {
        $configuration = (new ConfigurationLoader())->loadFromFile($this->baseDir . '/config.yaml');

        return new Application(
            new DirectoryTreeLoader(['.git']),
            $configuration,
            $baseline,
            new PathNormalizer($this->baseDir),
        );
    }

    /**
     * @return array{0: bool, 1: string}
     */
    private function terminate(Application $application): array
    {
        $stream = fopen('php://memory', 'r+');
        self::assertNotFalse($stream);
        $succeeded = $application->terminate($stream);
        rewind($stream);
        $output = stream_get_contents($stream);
        self::assertNotFalse($output);

        return [$succeeded, $output];
    }

    private function writeBaseline(string $notExcludedIdentity): string
    {
        $path = $this->baseDir . '/baseline.yaml';
        file_put_contents(
            $path,
            "extensions:\n    symfony_exclude_service_checker:\n        not_excluded:\n            - "
            . $notExcludedIdentity . "\n",
        );
        return $path;
    }

    /**
     * The directory listing order depends on the filesystem, so the findings are compared sorted.
     *
     * @return array<string, string[]>
     */
    private function sortedFindings(Application $application): array
    {
        $findings = $application->collectExtensionBaselineFindings();
        foreach ($findings as $category => $identities) {
            sort($identities);
            $findings[$category] = $identities;
        }
        return $findings;
    }

    private function useProjectDir(string $projectDir): void
    {
        file_put_contents(
            $this->baseDir . '/config.yaml',
            $this->fsControlConfig($this->baseDir . '/config/services.yaml', $projectDir),
        );
    }

    private function relativize(string $output): string
    {
        return str_replace($this->baseDir . DIRECTORY_SEPARATOR, '', $output);
    }

    private function fsControlConfig(string $configsEntry, ?string $projectDir = null): string
    {
        $projectDirLine = $projectDir === null ? '' : "\n    project_dir: " . $projectDir;

        return <<<YAML
        fs_control:
          extensions:
            - FsControl\\BuiltInExtension\\SymfonyExcludeServiceChecker\\Extension
          symfony_exclude_service_checker:{$projectDirLine}
            configs:
              - {$configsEntry}
          paths:
            - {$this->baseDir}/src
          groups:
            Domain: ~
          bindings:
            \$/Domain/**: Domain
          rule_attributes:
            Entity: { symfony_service: false }
            View: { symfony_service: false }
          rules:
            Entity:
              - Domain
            View:
              - Domain
        YAML;
    }

    private function removeDirectory(string $directory): void
    {
        if (! is_dir($directory)) {
            return;
        }
        $entries = scandir($directory);
        if ($entries === false) {
            return;
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $directory . DIRECTORY_SEPARATOR . $entry;
            if (is_dir($path)) {
                $this->removeDirectory($path);
                continue;
            }
            unlink($path);
        }
        rmdir($directory);
    }
}
