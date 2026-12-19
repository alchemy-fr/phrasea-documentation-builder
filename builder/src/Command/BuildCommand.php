<?php

namespace App\Command;

use PHLAK\SemVer;
use SplFileInfo;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

#[AsCommand(name: 'build')]
class BuildCommand extends Command
{
    private const string NO_LOCALE = '_';
    private const string DEFAULT_LOCALE = 'en';
    // The i18n.locales of docusaurus.config.ts
    private const array LOCALES = [self::DEFAULT_LOCALE, 'fr'];
    private const string DEFAULT_PROJECT_DIR = '/srv/docusaurus/phrasea';
    private const string DEFAULT_DOC_DIR = '/srv/downloads';
    private Filesystem $filesystem;

    public function __construct(?string $name = null, ?Filesystem $filesystem = null)
    {
        $this->filesystem = $filesystem ?? new Filesystem();
        parent::__construct($name);
    }

    protected function configure(): void
    {
        parent::configure();
        $this
            ->addArgument('docusaurus-project-dir', InputArgument::OPTIONAL, 'Path to docusaurus project directory', self::DEFAULT_PROJECT_DIR)
            ->addArgument('doc-dir', InputArgument::OPTIONAL, 'Path to directory where documentation versions are downloaded', self::DEFAULT_DOC_DIR)
            ->setDescription('Build documentation with data fetched from phrasea image');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $projectDir = $input->getArgument('docusaurus-project-dir');
        $docDir = $input->getArgument('doc-dir');

        $output->writeln('-------- running php build -------');
        foreach (['PHRASEA_REFNAME', 'PHRASEA_REFTYPE', 'PHRASEA_DATETIME'] as $env) {
            $output->writeln($env . '=' . getenv($env));
        }

        $versions = [];
        foreach (new \FilesystemIterator($docDir, \FilesystemIterator::SKIP_DOTS) as $versionDir) {
            if (!$versionDir->isDir()) {
                continue;
            }
            $tag = $versionDir->getFilename();
            $output->writeln('Download dir contains: ' . $tag);
            try {
                $versions[$tag] = new Semver\Version($tag);
            } catch (SemVer\Exceptions\InvalidVersionException $e) {
                $versions[$tag] = null;
            }
        }
        uasort($versions, function ($a, $b) {
            if ($a === null || $b === null) {
                return $a === $b ? 0 : ($a === null ? -1 : 1);
            }
            return $a->eq($b) ? 0 : ($a->gt($b) ? 1 : -1);
        });

        $strictMode = filter_var(getenv('DOCS_BUILD_STRICT') ?: 'false', FILTER_VALIDATE_BOOL);
        $triggerTag = getenv('PHRASEA_REFNAME') ?: null;
        $latestTag = $this->getLatestTag($versions);

        $output->writeln(sprintf('DOCS_BUILD_STRICT=%s', $strictMode ? 'true' : 'false'));
        $output->writeln(sprintf('Latest detected version=%s', $latestTag ?? 'n/a'));

        $this->filesystem->remove($projectDir . '/versioned_docs');
        $this->filesystem->remove($projectDir . '/versioned_sidebars');
        $this->filesystem->remove($projectDir . '/i18n');
        file_put_contents($projectDir . '/versions.json', json_encode([], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        $built = [];
        $skipped = [];

        foreach ($versions as $tag => $semver) {
            $isCritical = $strictMode || $this->isCriticalTag($tag, $triggerTag, $latestTag);

            try {
                $this->filesystem->remove($projectDir . '/docs');
                $this->filesystem->mkdir($projectDir . '/docs', 0777);
                // docs:version snapshots the current translations of every locale, they must not leak from the previous version
                $this->filesystem->remove(array_merge(
                    glob($projectDir . '/i18n/*/docusaurus-plugin-content-docs/current') ?: [],
                    glob($projectDir . '/i18n/*/docusaurus-plugin-content-docs/current.json') ?: [],
                ));

                $tagDir = $docDir.'/'.$tag;
                $mergedDir = $tagDir.'/_merged';
                if ($this->filesystem->exists($mergedDir)) {
                    $this->filesystem->remove($mergedDir);
                }

                // list specific applications
                $apps = [];
                $generatedDir = $tagDir.'/_generated';
                if (!$this->filesystem->exists($generatedDir)) {
                    $this->filesystem->mkdir($generatedDir);
                }
                $di2 = new \FilesystemIterator($generatedDir, \FilesystemIterator::SKIP_DOTS);
                foreach ($di2 as $appDir) {
                    if ($appDir->isDir()) {
                        $apps[] = $appDir->getFilename();
                    }
                }

                $this->filesystem->mirror(
                    $tagDir. '/src',
                    $mergedDir,
                );

                foreach ($apps as $app) {
                    $originDir = $generatedDir.'/'.$app.'/doc';
                    if (!$this->filesystem->exists($originDir)) {
                        continue;
                    }

                    $appDocDir = $mergedDir.'/doc/_'.$app;
                    $this->filesystem->mirror(
                        $originDir,
                        $appDocDir
                    );

                    $output->writeln(sprintf(
                        'Merged app "%s" to %s',
                        $app,
                        realpath($appDocDir)
                    ));
                }

                $this->compileFiles($tag, $projectDir, $mergedDir.'/doc', $output);

                $versionName = $semver ? ($semver->major . '.' . $semver->minor) : $tag;
                $this->runCommand(
                    ['pnpm', 'run', 'docusaurus', 'docs:version', $versionName],
                    $projectDir,
                    $output
                );

                // docs:version copies current.json to version-<name>.json for the other locales only
                $defaultLocaleTranslations = $projectDir . '/i18n/' . self::DEFAULT_LOCALE . '/docusaurus-plugin-content-docs';
                if ($this->filesystem->exists($defaultLocaleTranslations . '/current.json')) {
                    $this->filesystem->copy(
                        $defaultLocaleTranslations . '/current.json',
                        $defaultLocaleTranslations . '/version-' . $versionName . '.json',
                        true
                    );
                }

                $built[] = $tag;
                $output->writeln(sprintf('<info>Version %s built successfully.</info>', $tag));
            } catch (\Throwable $e) {
                $reason = sprintf('%s: %s', $e::class, $e->getMessage());
                if ($isCritical) {
                    $this->printBuildSummary($output, $built, $skipped, [
                        ['tag' => $tag, 'critical' => true, 'reason' => $reason],
                    ]);

                    throw $e;
                }

                $skipped[] = [
                    'tag' => $tag,
                    'critical' => false,
                    'reason' => $reason,
                ];

                $output->writeln(sprintf('<comment>Skipping non-critical version %s (%s)</comment>', $tag, $reason));
            }
        }

        $this->printBuildSummary($output, $built, $skipped, []);

        if (empty($built)) {
            throw new \RuntimeException('No version could be built successfully.');
        }

        $originalConfig = file_get_contents($projectDir . '/docusaurus.config.ts');
        $patchedConfig = str_replace('includeCurrentVersion: true', 'includeCurrentVersion: false', $originalConfig);
        file_put_contents($projectDir . '/docusaurus.config.ts', $patchedConfig);

        try {
            if (!$strictMode) {
                $this->createMissingImportedMarkdownFiles($projectDir, $output);
            } else {
                $output->writeln('<info>Prebuild placeholders disabled because DOCS_BUILD_STRICT=true.</info>');
            }

            // Size of what is bundled, per version and for the generated API reference pages
            $this->runCommand(
                ['sh', '-c', 'for d in versioned_docs/*/ i18n/*/docusaurus-plugin-content-docs/*/; do [ -d "$d" ] || continue; echo "$(find "$d" -type f \( -name "*.md" -o -name "*.mdx" \) | wc -l) pages, $(du -sh "$d" | cut -f1), API pages: $(find "$d" -path "*_api/*" -type f | wc -l) $(du -shc "$d"*_api 2>/dev/null | tail -1 | cut -f1) - $d"; done'],
                $projectDir,
                $output,
                120,
                true
            );

            $this->filesystem->mkdir($projectDir . '/build');
            // One process per locale: a single "docusaurus build" builds the locales one after the
            // other in the same process, which ran out of memory with every version of a release.
            // The default locale goes first, its build empties build/ (the others go to build/<locale>).
            $buildOutput = '';
            $buildErrorOutput = '';
            foreach (self::LOCALES as $locale) {
                $process = $this->runCommand(
                    ['pnpm', 'run', 'build', '--locale', $locale],
                    $projectDir,
                    $output,
                    3600,
                    true
                );
                $buildOutput .= $process->getOutput();
                $buildErrorOutput .= $process->getErrorOutput();
            }
            file_put_contents(
                $projectDir . '/build/build.html',
                '<html lang="en"><pre>'.htmlspecialchars($buildOutput).'</pre></html>'
            );
            file_put_contents(
                $projectDir . '/build/build-error.html',
                '<html lang="en"><pre>'.htmlspecialchars($buildErrorOutput).'</pre></html>'
            );
            file_put_contents(
                $projectDir . '/build/version.html',
                sprintf(
                    "<html lang=\"en\"><pre>REFNAME:%s\nREFTYPE:%s\nDATETIME:%s</pre></html>",
                    htmlspecialchars((string) getenv('PHRASEA_REFNAME')),
                    htmlspecialchars((string) getenv('PHRASEA_REFTYPE')),
                    htmlspecialchars((string) getenv('PHRASEA_DATETIME'))
                )
            );

            file_put_contents($projectDir . '/docusaurus.config.ts', $originalConfig);

            return Command::SUCCESS;
        } catch (\Throwable $e) {
            // Restore config to prevent side effects on next runs
            file_put_contents($projectDir . '/docusaurus.config.ts', $originalConfig);

            throw $e;
        }
    }

    /**
     * @param bool $stream Print the output of the command as it comes, instead of a dot per chunk
     *                     and the error output at the end
     */
    private function runCommand(array $command, string $workingDir, OutputInterface $output, int $timeout = 60, bool $stream = false): Process
    {
        $output->writeln('<info>Running command:</info> ' . implode(' ', $command));
        $process = new Process($command, $workingDir);
        $process->setTimeout($timeout);
        $process->setIdleTimeout($timeout);

        $process->run(function (string $type, string $buffer) use ($output, $stream): void {
            if ($stream) {
                $output->write($buffer, false, OutputInterface::OUTPUT_RAW);
            } else {
                $output->write('.');
            }
        });
        $output->writeln('');
        $errorOutput = $process->getErrorOutput();
        if (!$stream && trim($errorOutput)) {
            $output->writeln(sprintf('<error>%s</error>', $errorOutput));
        }

        if (!$process->isSuccessful()) {
            throw new ProcessFailedException($process);
        }

        return $process;
    }

    private function getLatestTag(array $versions): ?string
    {
        $latestTag = null;
        foreach ($versions as $tag => $version) {
            if ($version !== null) {
                $latestTag = $tag;
            }
        }

        return $latestTag;
    }

    private function isCriticalTag(string $tag, ?string $triggerTag, ?string $latestTag): bool
    {
        return ($triggerTag !== null && $tag === $triggerTag)
            || ($latestTag !== null && $tag === $latestTag);
    }

    private function printBuildSummary(OutputInterface $output, array $built, array $skipped, array $failed): void
    {
        $output->writeln('');
        $output->writeln('<info>Build summary</info>');
        $output->writeln(sprintf('Built versions: %d', count($built)));
        foreach ($built as $tag) {
            $output->writeln(sprintf(' - built: %s', $tag));
        }

        $output->writeln(sprintf('Skipped versions: %d', count($skipped)));
        foreach ($skipped as $entry) {
            $output->writeln(sprintf(' - skipped: %s (%s)', $entry['tag'], $entry['reason']));
        }

        $output->writeln(sprintf('Failed critical versions: %d', count($failed)));
        foreach ($failed as $entry) {
            $output->writeln(sprintf(' - failed: %s (%s)', $entry['tag'], $entry['reason']));
        }
    }

    private function createMissingImportedMarkdownFiles(string $projectDir, OutputInterface $output): void
    {
        $versionedDocsDir = $projectDir . '/versioned_docs';
        if (!$this->filesystem->exists($versionedDocsDir)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($versionedDocsDir, \FilesystemIterator::SKIP_DOTS)
        );

        $created = [];
        foreach ($iterator as $file) {
            if (!$file->isFile()) {
                continue;
            }

            $extension = strtolower($file->getExtension());
            if (!in_array($extension, ['md', 'mdx'], true)) {
                continue;
            }

            $content = $this->filesystem->readFile($file->getPathname());
            if (!preg_match_all('/^\s*import\s+.+?\s+from\s+[\"\']([^\"\']+\.(?:md|mdx))[\"\'];?\s*$/m', $content, $matches)) {
                continue;
            }

            foreach ($matches[1] as $importPath) {
                // Only resolve relative imports used inside docs content.
                if (!str_starts_with($importPath, './') && !str_starts_with($importPath, '../')) {
                    continue;
                }

                $resolvedPath = $this->normalizePath(dirname($file->getPathname()) . '/' . $importPath);
                $projectRoot = rtrim($projectDir, '/');
                if (!str_starts_with($resolvedPath, $projectRoot . '/')) {
                    continue;
                }

                if ($this->filesystem->exists($resolvedPath)) {
                    continue;
                }

                $this->filesystem->mkdir(dirname($resolvedPath));
                $this->filesystem->dumpFile(
                    $resolvedPath,
                    "# Missing generated documentation\n\nThis placeholder was auto-generated during prebuild to satisfy a legacy relative import.\n"
                );
                $created[] = $resolvedPath;
            }
        }

        if (!empty($created)) {
            $output->writeln(sprintf('<comment>Prebuild: created %d placeholder file(s) for missing MD/MDX imports.</comment>', count($created)));
            foreach ($created as $path) {
                $output->writeln(sprintf('<comment> - %s</comment>', $path));
            }
        }
    }

    private function normalizePath(string $path): string
    {
        $isAbsolute = str_starts_with($path, '/');
        $parts = explode('/', $path);
        $normalized = [];

        foreach ($parts as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }

            if ($part === '..') {
                if (!empty($normalized)) {
                    array_pop($normalized);
                }
                continue;
            }

            $normalized[] = $part;
        }

        return ($isAbsolute ? '/' : '') . implode('/', $normalized);
    }

    private function compileFiles(string $tag, string $projectDir, string $dir, OutputInterface $output): void
    {
        // ---- dispatch the files in the documentation directory
        $translations = [];
        $scan = function (string $subDir, int $depth = 0) use (&$scan, $dir, &$translations, $output, $projectDir, $tag) {
            $tab = str_repeat('  ', $depth);
            $scanDir =  $dir . $subDir;

            $output->writeln(sprintf(
                "%sScanning .%s",
                $tab,
                $subDir
            ));

            /** @var SplFileInfo $file */
            foreach (new \FilesystemIterator($scanDir, \FilesystemIterator::SKIP_DOTS) as $file) {
                if ($file->isFile()) {
                    if ($file->getFilename() === '_locales.yml' || $file->getFilename() === '.gitkeep') {
                        continue;
                    }

                    $filename = $file->getFilename();
                    $locale = self::NO_LOCALE;
                    // find locale, e.g. "foobar.fr.md"
                    $matches = [];
                    if (preg_match('/^(.+)\.('.implode('|', self::LOCALES).')(\.[^.]+)$/', $filename, $matches)) {
                        $filename = $matches[1].$matches[3];
                        if ($matches[2] !== self::DEFAULT_LOCALE) {
                            $locale = $matches[2];
                        }
                    }

                    if ($locale === self::NO_LOCALE) {
                        $subTargetDir = 'docs'. $subDir;
                    } else {
                        $subTargetDir = 'i18n/' . $locale . '/docusaurus-plugin-content-docs/current'. $subDir;
                    }
                    $output->writeln(sprintf(
                        "%s  copy %s to %s/%s",
                        $tab,
                        $file->getFilename(),
                        $subTargetDir,
                        $filename
                    ));
                    $targetDir = $projectDir . '/' . $subTargetDir;
                    $this->filesystem->mkdir($targetDir, 0777);
                    $destination = $targetDir.'/'.$filename;

                    $this->filesystem->dumpFile(
                        $destination,
                        preg_replace(
                            "#\(@phrasea-repo/#",
                            sprintf('(https://github.com/alchemy-fr/phrasea/blob/%s/', $tag),
                            $this->filesystem->readFile($file->getPathname())
                        )
                    );
                } elseif ($file->isDir()) {
                    if (file_exists($file->getPathname() . '/_locales.yml')) {
                        foreach (Yaml::parse(file_get_contents($file->getPathname() . '/_locales.yml')) as $locale => $translation) {
                            if (!isset($translations[$locale])) {
                                $translations[$locale] = [];
                            }
                            $t = [
                                'message' => $translation,
                                'description' => 'Sidebar title for directory ' . $file->getPathname(),
                            ];
                            $translations[$locale]['sidebar.techdocSidebar.category.'.$file->getFilename()] = $t;
                            $translations[$locale]['sidebar.userdocSidebar.category.'.$file->getFilename()] = $t;
                        }
                    }

                    $scan($subDir . '/' . $file->getFilename(), $depth + 1);
                }
            }
        };

        $output->writeln(sprintf("Compiling %s to %s", realpath($dir), realpath($projectDir)));
        $scan('');

        // Dump version
        $target = $projectDir . '/version.json';
        $version = [
            'refname' => getenv('PHRASEA_REFNAME'),
            'reftype' => getenv('PHRASEA_REFTYPE'),
            'datetime' => getenv('PHRASEA_DATETIME'),
        ];
        file_put_contents($target, json_encode($version, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $output->writeln("Wrote version to: " . realpath($target));

        // Dump translations to json files
        foreach ($translations as $locale => $translation) {
            $target = $projectDir . '/i18n/' . $locale . '/docusaurus-plugin-content-docs/current.json';
            if (!file_exists(dirname($target))) {
                $this->filesystem->mkdir(dirname($target));
            }
            file_put_contents($target, json_encode($translation, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            $output->writeln('Wrote translations to: ' . realpath($target));
        }

        $apps = ['databox', 'expose', 'uploader'];

        // Create the API documentation from the JSON schema
        foreach ($apps as $app) {
            if (!$this->filesystem->exists($projectDir . '/docs/_' . $app.'/_schema.json')) {
                continue;
            }

            $this->runCommand(
                ['pnpm', 'run', 'gen-api-docs', $app],
                $projectDir,
                $output
            );

            $docDir = $projectDir . '/docs/' . $app . '_api';
            // Fix API auto-generated sidebar (https://github.com/facebook/docusaurus/discussions/11458)
            $sideBarSrc = $docDir.'/sidebar.ts';
            $output->writeln(sprintf('Adding key props to %s', $sideBarSrc));

            $this->filesystem->copy(
                $sideBarSrc,
                $docDir . '/sidebar-bkp.ts',
                true
            );
            $this->filesystem->dumpFile(
                $sideBarSrc,
                // A category link (to its tag page) does not accept a key
                preg_replace(
                    '/(link:\s*\{\s*type:\s*(["\'])doc\2\s*,\s*id:(["\'])(?:(?!\3).)*\3), key:\3(?:(?!\3).)*\3/m',
                    '$1',
                    preg_replace_callback(
                        '/\Wid:\s*(["\'])((?:\\\1|(?:(?!\1)).)*)(\1)/m',
                        function (array $regs) use ($app) {
                            return sprintf(
                                'id:%1$s%2$s%3$s, key:%1$s%4$s_%2$s_%3$s',
                                $regs[1],
                                $regs[2],
                                $regs[3],
                                $app,
                            );
                        },
                        preg_replace_callback(
                            '/type:\s*"category"\s*,\s*label:\s*(["\'])((?:\\\1|(?:(?!\1)).)*)(\1)/m',
                            function (array $regs) use ($app) {
                                return sprintf(
                                    'type: "category", label:%1$s%2$s%3$s, key:%1$s%4$s_%2$s_%3$s',
                                    $regs[1],
                                    $regs[2],
                                    $regs[3],
                                    $app,
                                );
                            },
                            $this->filesystem->readFile($sideBarSrc)
                        )
                    )
                )
            );
        }
    }
}
