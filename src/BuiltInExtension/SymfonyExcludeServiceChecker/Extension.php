<?php

declare(strict_types=1);

namespace FsControl\BuiltInExtension\SymfonyExcludeServiceChecker;

use FsControl\Core\Application;
use FsControl\Core\PathHandleContext;
use FsControl\Exception\ExtensionException;
use FsControl\Extension\BaselineAwareExtension;
use FsControl\Extension\ExtensionInterface;
use Symfony\Component\Yaml\Yaml;
use Webmozart\Glob\Glob;

use function str_starts_with;

class Extension implements ExtensionInterface, BaselineAwareExtension
{
    private const CONFIG_KEY = 'symfony_exclude_service_checker';
    private const EXTENSION_INFO_KEY_CONFIG = self::class . ':config';
    private const EXTENSION_INFO_KEY_RESULT = self::class . ':result';
    private const BASELINE_CATEGORY_NOT_EXCLUDED = self::CONFIG_KEY . ':not_excluded';
    private const BASELINE_CATEGORY_BROKEN = self::CONFIG_KEY . ':broken';

    /**
     * {@inheritDoc}
     */
    public function boot(Application $application): void
    {
        /**
         * @var array{
         *     fs_control?: array{
         *         symfony_exclude_service_checker?: array{
         *             configs?: string[],
         *             project_dir?: string,
         *         },
         *     },
         * } $rawConfiguration
         */
        $rawConfiguration = $application->getConfiguration()->getRawConfiguration();
        $cwd = getcwd();
        if ($cwd === false) {
            throw new ExtensionException(
                self::class,
                'Cannot fetch a current working directory!',
            );
        }
        $projectDir = $this->resolveProjectDir(
            $rawConfiguration['fs_control'][self::CONFIG_KEY]['project_dir'] ?? null,
        );
        $config = new Config();
        $application->setExtensionInfo(self::EXTENSION_INFO_KEY_CONFIG, $config);
        foreach ($rawConfiguration['fs_control'][self::CONFIG_KEY]['configs'] ?? [] as $rawConfigPath) {
            foreach ($this->resolveConfigPaths($rawConfigPath, $cwd) as $configPath) {
                $this->processConfig($config, $configPath, $cwd, $projectDir);
            }
        }
    }

    /**
     * @throws ExtensionException
     */
    private function resolveProjectDir(?string $rawProjectDir): ?string
    {
        if ($rawProjectDir === null) {
            return null;
        }
        $projectDir = realpath($rawProjectDir);
        if ($projectDir === false || ! is_dir($projectDir)) {
            throw new ExtensionException(
                self::class,
                'Cannot resolve a project_dir "' . $rawProjectDir . '"!',
            );
        }
        return $projectDir;
    }

    /**
     * Resolves a single "configs" entry to one or more Symfony config files. A "*" entry is
     * expanded as a glob (so one services.yaml per context need not be listed by hand); a
     * literal entry is resolved as before and must exist.
     *
     * @return string[]
     *
     * @throws ExtensionException
     */
    private function resolveConfigPaths(string $rawConfigPath, string $cwd): array
    {
        if (str_contains($rawConfigPath, '*')) {
            $glob = str_starts_with($rawConfigPath, DIRECTORY_SEPARATOR)
                ? $rawConfigPath
                : $cwd . DIRECTORY_SEPARATOR . $rawConfigPath;
            return Glob::glob($glob);
        }
        $configPath = realpath($rawConfigPath);
        if ($configPath === false) {
            throw new ExtensionException(
                self::class,
                'Cannot resolve a symfony config path "' . $rawConfigPath . '"!',
            );
        }
        return [$configPath];
    }

    /**
     * @throws ExtensionException
     */
    private function processConfig(Config $config, string $configPath, string $cwd, ?string $projectDir): void
    {
        $configDir = dirname($configPath);
        $result = chdir($configDir);
        if ($result === false) {
            throw new ExtensionException(
                self::class,
                'Cannot change current working directory to "' . $configDir . '!"',
            );
        }
        /** @var array{
         *     services?: array<string, array{
         *         resource?: string,
         *         exclude?: string|string[],
         *     }>
         * } $yamlConfig
         */
        $yamlConfig = Yaml::parseFile($configPath, Yaml::PARSE_CUSTOM_TAGS);
        foreach ($yamlConfig['services'] ?? [] as $serviceName => $serviceConfig) {
            $resource = $serviceConfig['resource'] ?? null;
            if ($resource === null) {
                continue;
            }
            // A section using %kernel.project_dir% is skipped when "project_dir" is not configured.
            $resource = self::resolveParameters($resource, $projectDir);
            if ($resource === null) {
                continue;
            }
            $excludePatterns = [];
            // Symfony accepts "exclude" both as a single string and as a list of strings.
            foreach ((array) ($serviceConfig['exclude'] ?? []) as $excludePattern) {
                $resolvedPattern = self::resolveParameters($excludePattern, $projectDir);
                if ($resolvedPattern === null) {
                    continue 2;
                }
                $excludePatterns[] = [$excludePattern, $resolvedPattern];
            }
            $resourcePath = realpath($resource);
            if ($resourcePath === false) {
                // Unresolvable resource (a glob like ".../Controller/*", an unknown parameter,
                // or a path that no longer exists). It can never equal a scanned root,
                // so it cannot participate in the exclude check — skip it instead of aborting.
                continue;
            }
            $excludePaths = [];
            $brokePaths = [];
            foreach ($excludePatterns as [$excludePattern, $resolvedPattern]) {
                $isResolved = false;
                foreach (self::expandBraces($resolvedPattern) as $excludePathPattern) {
                    $excludePath = $this->resolveExcludePath($excludePathPattern, $configDir);
                    if ($excludePath === null) {
                        continue;
                    }
                    $excludePaths[] = $excludePath;
                    $isResolved = true;
                }
                if (! $isResolved) {
                    $brokePaths[] = $excludePattern;
                }
            }
            if (count($excludePaths) === 0 && count($brokePaths) === 0) {
                continue;
            }
            $excludePackage = new ExcludePackage(
                $serviceName,
                $configPath,
                $resourcePath,
                $excludePaths,
                $brokePaths,
            );
            $config->addExcludePackage($excludePackage);
        }
        $result = chdir($cwd);
        if ($result === false) {
            throw new ExtensionException(
                self::class,
                'Cannot change current working directory to "' . $cwd . '!"',
            );
        }
    }

    /**
     * @throws ExtensionException
     */
    private function resolveExcludePath(string $excludePathPattern, string $configDir): ?string
    {
        if (str_contains($excludePathPattern, '*')) {
            $regexp = '/^((?:\.\.\/)+)/';
            if (preg_match($regexp, $excludePathPattern, $matches) === 1) {
                $tempDir = realpath($configDir . '/' . $matches[0]);
                if ($tempDir === false) {
                    throw new ExtensionException(
                        self::class,
                        'Cannot resolve an exclude path "' . $excludePathPattern . '"!',
                    );
                }
                return $tempDir . str_replace($matches[0], '/', $excludePathPattern);
            }
            return $excludePathPattern;
        }
        $excludePath = realpath($excludePathPattern);
        return $excludePath === false ? null : $excludePath;
    }

    /**
     * Substitutes %kernel.project_dir% and unescapes "%%" the way Symfony does.
     * Returns null when the value uses %kernel.project_dir% but no project dir is configured.
     */
    private static function resolveParameters(string $value, ?string $projectDir): ?string
    {
        $isUnresolved = false;
        $resolved = preg_replace_callback(
            '/%%|%kernel\.project_dir%/',
            static function (array $matches) use ($projectDir, &$isUnresolved): string {
                if ($matches[0] === '%%') {
                    return '%';
                }
                if ($projectDir === null) {
                    $isUnresolved = true;
                    return $matches[0];
                }
                return $projectDir;
            },
            $value,
        );
        if ($resolved === null || $isUnresolved) {
            return null;
        }
        return $resolved;
    }

    /**
     * Expands "{a,b}" alternatives (nested ones too) like Symfony's glob does:
     * "../src/{Entity,Kernel.php}" becomes ["../src/Entity", "../src/Kernel.php"].
     *
     * @return string[]
     */
    private static function expandBraces(string $pattern): array
    {
        $start = strpos($pattern, '{');
        if ($start === false) {
            return [$pattern];
        }
        $depth = 0;
        $alternatives = [];
        $alternativeStart = $start + 1;
        $length = strlen($pattern);
        for ($i = $start; $i < $length; $i++) {
            $char = $pattern[$i];
            if ($char === '{') {
                $depth++;
                continue;
            }
            if ($char === ',' && $depth === 1) {
                $alternatives[] = substr($pattern, $alternativeStart, $i - $alternativeStart);
                $alternativeStart = $i + 1;
                continue;
            }
            if ($char !== '}') {
                continue;
            }
            $depth--;
            if ($depth > 0) {
                continue;
            }
            $alternatives[] = substr($pattern, $alternativeStart, $i - $alternativeStart);
            $prefix = substr($pattern, 0, $start);
            $suffix = substr($pattern, $i + 1);
            $expanded = [];
            foreach ($alternatives as $alternative) {
                foreach (self::expandBraces($prefix . $alternative . $suffix) as $expandedPattern) {
                    $expanded[] = $expandedPattern;
                }
            }
            return $expanded;
        }
        return [$pattern];
    }

    /**
     * {@inheritDoc}
     */
    public function handle(Application $application, PathHandleContext $context): void
    {
        $rule = $context->rule;
        if ($rule === null) {
            return;
        }
        /** @var Config $config */
        $config = $application->getExtensionInfo(self::EXTENSION_INFO_KEY_CONFIG);
        $attributes = $application->getAttributesForRule($rule);
        $isSymfonyService = $attributes['symfony_service'] ?? null;
        if ($isSymfonyService === null) {
            return;
        }
        if ($isSymfonyService !== false) {
            return;
        }
        $excludePackage = $config->findExcludePackageByResourcePath($context->rootPath);
        if ($excludePackage === null) {
            return;
        }
        /** @var Result|null $result */
        $result = $application->getExtensionInfo(self::EXTENSION_INFO_KEY_RESULT);
        if ($result === null) {
            $result = new Result();
            $application->setExtensionInfo(self::EXTENSION_INFO_KEY_RESULT, $result);
        }
        if (! $excludePackage->isPathExcluded($context->path)) {
            $result->addPath(
                new NotExcludedPath($context->path, $excludePackage),
            );
        }
    }

    /**
     * {@inheritDoc}
     */
    public function terminate(Application $application, $stream): bool
    {
        $violations = $this->filterBaselined($application, $this->collectViolations($application));
        if (count($violations) === 0) {
            return true;
        }
        fwrite($stream, PHP_EOL . PHP_EOL);
        foreach ($violations as $violation) {
            $this->reportViolationsForExcludePackage(
                $stream,
                $violation['notExcludedPaths'],
                $violation['brokePaths'],
                $violation['excludePackage'],
            );
            fwrite($stream, PHP_EOL);
        }
        return false;
    }

    /**
     * {@inheritDoc}
     */
    public function collectBaselineFindings(Application $application): array
    {
        $notExcluded = [];
        $broken = [];
        foreach ($this->collectViolations($application) as $violation) {
            foreach ($violation['notExcludedPaths'] as $path) {
                $notExcluded[] = $application->toProjectRelativePath($path);
            }
            foreach ($violation['brokePaths'] as $pattern) {
                $broken[] = $this->brokenIdentity($application, $violation['excludePackage'], $pattern);
            }
        }

        $findings = [];
        if ($notExcluded !== []) {
            $findings[self::BASELINE_CATEGORY_NOT_EXCLUDED] = $notExcluded;
        }
        if ($broken !== []) {
            $findings[self::BASELINE_CATEGORY_BROKEN] = $broken;
        }
        return $findings;
    }

    /**
     * Drops findings that are recorded in the baseline; a package with nothing left is removed.
     *
     * @param array{notExcludedPaths: string[], brokePaths: string[], excludePackage: ExcludePackage}[] $violations
     *
     * @return array{notExcludedPaths: string[], brokePaths: string[], excludePackage: ExcludePackage}[]
     */
    private function filterBaselined(Application $application, array $violations): array
    {
        $active = [];
        foreach ($violations as $violation) {
            $excludePackage = $violation['excludePackage'];
            $notExcludedPaths = [];
            foreach ($violation['notExcludedPaths'] as $path) {
                $identity = $application->toProjectRelativePath($path);
                if ($application->isFindingBaselined(self::BASELINE_CATEGORY_NOT_EXCLUDED, $identity)) {
                    continue;
                }
                $notExcludedPaths[] = $path;
            }
            $brokePaths = [];
            foreach ($violation['brokePaths'] as $pattern) {
                $identity = $this->brokenIdentity($application, $excludePackage, $pattern);
                if ($application->isFindingBaselined(self::BASELINE_CATEGORY_BROKEN, $identity)) {
                    continue;
                }
                $brokePaths[] = $pattern;
            }
            if ($notExcludedPaths === [] && $brokePaths === []) {
                continue;
            }
            $active[] = [
                'notExcludedPaths' => $notExcludedPaths,
                'brokePaths' => $brokePaths,
                'excludePackage' => $excludePackage,
            ];
        }
        return $active;
    }

    private function brokenIdentity(Application $application, ExcludePackage $excludePackage, string $pattern): string
    {
        return $application->toProjectRelativePath($excludePackage->configPath) . '::' . $pattern;
    }

    /**
     * @param resource $stream
     * @param string[] $notExcludePaths
     * @param string[] $brokePaths
     */
    private function reportViolationsForExcludePackage(
        $stream,
        array $notExcludePaths,
        array $brokePaths,
        ExcludePackage $excludePackage,
    ): void {
        fwrite($stream, 'Found violations for config: ' . $excludePackage->configPath . PHP_EOL);
        fwrite($stream, '   Section ' . $excludePackage->name . ':' . PHP_EOL);
        if (count($notExcludePaths) > 0) {
            fwrite($stream, '       Not excluded paths:' . PHP_EOL);
            foreach ($notExcludePaths as $path) {
                fwrite($stream, '           ' . $path . PHP_EOL);
            }
        }
        if (count($brokePaths) > 0) {
            fwrite($stream, '       Broken paths:' . PHP_EOL);
            foreach ($brokePaths as $path) {
                fwrite($stream, '           ' . $path . PHP_EOL);
            }
        }
    }

    /**
     * @return array{notExcludedPaths: string[], brokePaths: string[], excludePackage: ExcludePackage}[]
     */
    private function collectViolations(Application $application): array
    {
        $violations = [];
        /** @var Config $config */
        $config = $application->getExtensionInfo(self::EXTENSION_INFO_KEY_CONFIG);
        foreach ($config->getExcludePackages() as $excludePackage) {
            $hash = spl_object_hash($excludePackage);
            $violations[$hash] = [
                'notExcludedPaths' => [],
                'brokePaths' => $excludePackage->brokePaths,
                'excludePackage' => $excludePackage,
            ];
        }
        /** @var Result|null $result */
        $result = $application->getExtensionInfo(self::EXTENSION_INFO_KEY_RESULT);
        if ($result !== null) {
            foreach ($result->getPathsGroupedByExcludePackage() as $excludePathResult) {
                $hash = spl_object_hash($excludePathResult['package']);
                if (! array_key_exists($hash, $violations)) {
                    $violations[$hash] = [
                        'notExcludedPaths' => $excludePathResult['paths'],
                        'brokePaths' => $excludePathResult['package']->brokePaths,
                        'excludePackage' => $excludePathResult['package'],
                    ];
                    continue;
                }
                $violations[$hash]['notExcludedPaths'] = $excludePathResult['paths'];
            }
        }
        $collected = [];
        foreach ($violations as $violation) {
            if (count($violation['notExcludedPaths']) === 0 && count($violation['brokePaths']) === 0) {
                continue;
            }
            $collected[] = $violation;
        }
        return $collected;
    }
}
