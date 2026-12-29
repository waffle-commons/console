<?php

declare(strict_types=1);

namespace Waffle\Commons\Console\Command;

use RuntimeException;
use Waffle\Commons\Console\Compiler\ContainerCompiler;
use Waffle\Commons\Console\Output\Printable;
use Waffle\Commons\Contracts\Console\Enum\ExitCode;
use Waffle\Commons\Contracts\Console\Enum\Verbosity;
use Waffle\Commons\Contracts\Console\InputInterface;
use Waffle\Commons\Contracts\Console\OutputInterface;
use Waffle\Commons\Contracts\Container\ContainerInterface;
use Waffle\Commons\Contracts\Container\Exception\ContainerExceptionInterface;
use Waffle\Commons\Utils\File\AtomicFile;

/**
 * `waffle container:compile` — emits the AOT-01 compiled-container artifact.
 *
 * Runs {@see ContainerCompiler} over the booted, locked runtime container and
 * writes the generated `CompiledContainer` class to disk (default:
 * `var/cache/CompiledContainer.php`, overridable with a positional argument).
 * The application boots and locks the container, then wires it into this command;
 * the kernel later loads the artifact on the AOT fast path (`WAFFLE_AOT=1`).
 *
 * @deprecated since 0.1.0-beta8: the compiled container is retired (RFC-019). Behind the `SecureContainer` the kernel
 *             boots with, it hands every service back to the runtime container; removed in 1.0.0-RC1
 */
final readonly class ContainerCompileCommand extends AbstractCommand
{
    private const string DEFAULT_ARTIFACT = 'var/cache/CompiledContainer.php';

    private const string DEPRECATION =
        'container:compile is deprecated since 0.1.0-beta8 and removed in 1.0.0-RC1: behind the '
            . 'security decorator the kernel boots with, the compiled container saves nothing. Drop this step, and delete '
            . 'the file it wrote.';

    public function __construct(
        private ContainerInterface $container,
        private ContainerCompiler $compiler = new ContainerCompiler(),
        private string $namespace = 'Waffle\\Generated',
        private string $className = 'CompiledContainer',
        private string $runtimeContainer = ContainerCompiler::DEFAULT_RUNTIME_CONTAINER,
    ) {}

    #[\Override]
    public function getName(): string
    {
        return 'container:compile';
    }

    #[\Override]
    public function getDescription(): string
    {
        return 'Deprecated: compiles the service container to a PHP class (AOT-01).';
    }

    #[\Override]
    public function getSynopsis(): string
    {
        return 'container:compile [<artifact-path>]';
    }

    #[\Override]
    public function getHelp(): string
    {
        return (
            "Reads the booted, locked container's service definitions and emits a\n"
            . "generated CompiledContainer class with hardcoded constructor wiring\n"
            . "(default artifact: var/cache/CompiledContainer.php). The kernel loads\n"
            . "it when WAFFLE_AOT=1, and keeps the runtime container otherwise.\n"
            . 'Deprecated since 0.1.0-beta8, removed in 1.0.0-RC1.'
        );
    }

    #[\Override]
    public function execute(InputInterface $input, OutputInterface $output): int
    {
        $output->writeError(self::DEPRECATION);

        // A command line holds its arguments by position: name the first one, on a bound copy (D-061). An
        // input that already carries its arguments by name keeps them.
        $input = $input->withArgumentNames(['artifact-path']);

        $artifactPath = $input->getArgument('artifact-path') ?? self::DEFAULT_ARTIFACT;

        $output->write(sprintf('Compiling container to "%s"… ', $artifactPath), Verbosity::NORMAL);

        try {
            $source = $this->compiler->compile(
                $this->container,
                $this->namespace,
                $this->className,
                $this->runtimeContainer,
            );

            $directory = dirname($artifactPath);
            if (!is_dir($directory) && !mkdir($directory, 0o775, true) && !is_dir($directory)) {
                $output->writeError(sprintf('Failed to create the artifact directory "%s".', $directory));
                return ExitCode::CONFIG->value;
            }

            // Whole or not at all: a worker booting during the write keeps reading the previous artefact.
            if (!AtomicFile::write($artifactPath, $source)) {
                $output->writeError(sprintf('Failed to write the container artifact to "%s".', $artifactPath));
                return ExitCode::CONFIG->value;
            }
        } catch (ContainerExceptionInterface|RuntimeException $e) {
            $output->writeError(sprintf('Container compilation failed: %s', Printable::text($e->getMessage())));
            return ExitCode::FAILURE->value;
        }

        $output->writeLine(sprintf('done (%s\\%s).', $this->namespace, $this->className), Verbosity::NORMAL);
        return ExitCode::SUCCESS->value;
    }
}
