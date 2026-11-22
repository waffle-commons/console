<?php

declare(strict_types=1);

namespace Waffle\Commons\Console\Maker;

use Waffle\Commons\Console\Command\AbstractCommand;
use Waffle\Commons\Console\Exception\ConsoleException;
use Waffle\Commons\Console\Exception\InvalidArgumentException;
use Waffle\Commons\Console\Input\ArgvInput;
use Waffle\Commons\Contracts\Console\InputInterface;
use Waffle\Commons\Contracts\Console\OutputInterface;
use Waffle\Commons\Utils\File\AtomicFile;
use Waffle\Commons\Utils\File\PhpLint;
use Waffle\Commons\Utils\Service\ClassParser;

/**
 * Base command for all scaffolding makers in Waffle Maker (RFC-020).
 * Implements filesystem security, atomic writing, and PSR-4 namespace discovery.
 */
abstract readonly class AbstractMakerCommand extends AbstractCommand
{
    /** A bare PHP identifier: letter/underscore, then letters/digits/underscores. */
    private const string CLASS_NAME_PATTERN = '/^[a-zA-Z_][a-zA-Z0-9_]*$/';

    /** A bare (optionally negative) integer literal. */
    private const string INTEGER_PATTERN = '/^-?\d+$/';

    protected ClassParser $classParser;

    public function __construct()
    {
        $this->classParser = new ClassParser();
    }

    /**
     * Names the positional arguments of a command line, in order. Only the argv parser holds them by
     * position: any other {@see InputInterface} (a test double, a programmatic call) already carries its
     * arguments by name, and is left as it is.
     *
     * @param list<string> $names
     */
    protected function bindArgumentNames(InputInterface $input, array $names): void
    {
        if (!$input instanceof ArgvInput) {
            return;
        }

        $input->bindArgumentNames($names);
    }

    /**
     * Validates a user-supplied identifier — a class/base name, or any other
     * CLI-derived name a `Make*Command` interpolates into a generated stub or
     * a target file path — before it is ever used for either.
     *
     * This is the same codegen-injection hardening `PropertyHookGenerator`
     * applies to field names: every `Make*Command` interpolates raw CLI
     * strings into stub slots with no surrounding quotes/braces (some, like
     * `MakeRepositoryCommand`'s `{{ IDENTITY }}`, even land as a *bare*
     * `$entity->{{ IDENTITY }}` property-access expression), and
     * {@see resolveNamespaceAndPath()} uses the class name to build the
     * output file path directly. Restricting every such value to a bare
     * identifier closes both the codegen-injection vector (no character the
     * grammar allows can break out of a stub) and path traversal (no `/`,
     * `.`, or null byte can ever reach a filesystem path built from it).
     *
     * @throws InvalidArgumentException When `$name` is not a valid PHP identifier.
     */
    protected function assertValidIdentifier(string $name, string $label = 'name'): void
    {
        if (preg_match(self::CLASS_NAME_PATTERN, $name) !== 1) {
            throw new InvalidArgumentException(sprintf(
                '[ERROR] Invalid %s "%s": must be a valid PHP identifier (e.g. UserController).',
                $label,
                $name,
            ));
        }
    }

    /**
     * Validates a CLI-derived value that a stub embeds inside a single-quoted
     * PHP string literal rather than as a bare identifier — a route path, a
     * console command name, an HTTP client base URI. Unlike
     * {@see assertValidIdentifier()} this is a deny-list, not an allow-list:
     * these values legitimately contain `/`, `{}`, `:`, `.`, `-`, etc., so
     * restricting them to an identifier grammar would reject real input.
     * Inside a PHP single-quoted literal only `'` and `\` are special —
     * rejecting those two (plus control bytes, on general hygiene grounds)
     * is precise for this context and permissive on everything else.
     *
     * @throws InvalidArgumentException When `$value` carries a quote,
     *         backslash, or control character.
     */
    protected function assertSafeForQuotedStub(string $value, string $label): void
    {
        if (str_contains($value, "'") || str_contains($value, '\\') || preg_match('/[\x00-\x1F]/', $value) === 1) {
            throw new InvalidArgumentException(sprintf(
                '[ERROR] Invalid %s "%s": must not contain a quote, backslash, or control character.',
                $label,
                $value,
            ));
        }
    }

    /**
     * Validates a CLI-derived value that lands as a BARE (unquoted) integer
     * literal in a generated stub — e.g. a route's `priority`. The most
     * dangerous of these slots: with no surrounding quotes or grammar of its
     * own, anything that isn't strictly digits (and an optional leading `-`)
     * is arbitrary PHP source at that position.
     *
     * @throws InvalidArgumentException When `$value` is not a plain integer.
     */
    protected function assertValidInteger(string $value, string $label): void
    {
        if (preg_match(self::INTEGER_PATTERN, $value) !== 1) {
            throw new InvalidArgumentException(sprintf('[ERROR] Invalid %s "%s": must be an integer.', $label, $value));
        }
    }

    /**
     * Resolves the target absolute directory path, ensuring it is located within the monorepo.
     * If the target is not explicitly set and resolves to a package root (with composer.json),
     * it automatically defaults to `src/<Subfolder>`.
     */
    protected function resolveTargetDir(InputInterface $input, string $defaultSubfolder = ''): string
    {
        $cwd = getcwd();
        $cwdStr = $cwd === false ? '.' : $cwd;

        $hasTargetOption = $input->getOption('target') !== null;
        $target = $input->getOption('target') ?? $cwdStr;
        $realPath = realpath($target);

        if ($realPath === false) {
            if (str_starts_with($target, '/')) {
                $realPath = $target;
            } else {
                $realPath = $cwdStr . '/' . $target;
            }
        }

        $resolved = rtrim($realPath, '/');

        if (!$hasTargetOption && file_exists($resolved . '/composer.json')) {
            $resolved .= '/src';
            if ($defaultSubfolder !== '') {
                $resolved .= '/' . trim($defaultSubfolder, '/');
            }
        }

        return $resolved;
    }

    /**
     * Resolves the namespace and filepath using the local composer.json's autoload.psr-4 mapping,
     * with an extra validation layer using ClassParser to verify sibling namespaces.
     *
     * @return array{namespace: string, filepath: string}
     */
    protected function resolveNamespaceAndPath(string $targetDir, string $className): array
    {
        $dir = $targetDir;
        $composerJsonPath = null;

        // Traverse upwards to find composer.json
        while ($dir !== '/' && $dir !== '.' && $dir !== '') {
            if (file_exists($dir . '/composer.json')) {
                $composerJsonPath = $dir . '/composer.json';
                break;
            }
            $parent = dirname($dir);
            if ($parent === $dir) {
                break;
            }
            $dir = $parent;
        }

        if ($composerJsonPath === null) {
            throw new ConsoleException("composer.json not found in parent directories of {$targetDir}.");
        }

        $resolvedNamespace = Psr4Roots::of($composerJsonPath)->namespaceOf($targetDir);

        // Cross-check / validation layer using ClassParser with existing sibling files
        if (is_dir($targetDir)) {
            $files = glob($targetDir . '/*.php');
            if ($files !== false && count($files) > 0) {
                foreach ($files as $file) {
                    $siblingClass = $this->classParser->className($file);
                    if ($siblingClass !== '') {
                        $siblingParts = explode('\\', $siblingClass);
                        array_pop($siblingParts);
                        $siblingNamespace = implode('\\', $siblingParts);
                        if ($siblingNamespace !== '' && $resolvedNamespace !== $siblingNamespace) {
                            $resolvedNamespace = $siblingNamespace;
                            break;
                        }
                    }
                }
            }
        }

        if ($resolvedNamespace === '') {
            throw new ConsoleException("Could not resolve PSR-4 namespace for directory {$targetDir}.");
        }

        return [
            'namespace' => $resolvedNamespace,
            'filepath' => $targetDir . '/' . $className . '.php',
        ];
    }

    /**
     * Atomically writes compiled content to the filesystem with strict permissions.
     */
    protected function writeFile(string $filepath, string $content, bool $force, OutputInterface $output): void
    {
        $this->write($filepath, $content, $force, $output, lintAsPhp: true);
    }

    /**
     * The same atomic write for a file that is not PHP source (an SQL migration, say),
     * which `php -l` cannot check.
     */
    protected function writeTextFile(string $filepath, string $content, bool $force, OutputInterface $output): void
    {
        $this->write($filepath, $content, $force, $output, lintAsPhp: false);
    }

    private function write(
        string $filepath,
        string $content,
        bool $force,
        OutputInterface $output,
        bool $lintAsPhp,
    ): void {
        $dir = dirname($filepath);
        if (!is_dir($dir)) {
            if (!mkdir($dir, 0o755, true) && !is_dir($dir)) {
                throw new ConsoleException("Could not create directory: {$dir}");
            }
        }

        if (file_exists($filepath) && !$force) {
            throw new ConsoleException("Target file already exists: {$filepath}. Use --force (-f) to overwrite.");
        }

        // Whole or not at all (utils' AtomicFile: an unpredictable temporary name, removed on failure), and
        // generated PHP is linted out of process before it is ever placed at its final path.
        $lintFailed = false;
        $verify = $lintAsPhp
            ? static function (string $temporary) use (&$lintFailed): bool {
                $lintFailed = !PhpLint::passes($temporary);

                return !$lintFailed;
            }
            : null;
        if (!AtomicFile::write($filepath, $content, verify: $verify)) {
            throw new ConsoleException(
                $lintFailed
                    ? "Generated content for {$filepath} failed a PHP syntax check; refusing to write it."
                    : "Failed to write {$filepath} atomically.",
            );
        }

        $output->writeLine("[SUCCESS] File successfully generated: {$filepath}");
    }

    /**
     * Loads a stub template content from Stubs/ directory.
     */
    protected function loadStub(string $name): string
    {
        $stubPath = __DIR__ . '/Stubs/' . $name . '.stub';
        if (!file_exists($stubPath)) {
            throw new ConsoleException("Stub not found: {$stubPath}");
        }
        $content = file_get_contents($stubPath);
        if ($content === false) {
            throw new ConsoleException("Failed to read stub file: {$stubPath}");
        }
        return $content;
    }
}
