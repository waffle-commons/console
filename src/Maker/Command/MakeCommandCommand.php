<?php

declare(strict_types=1);

namespace Waffle\Commons\Console\Maker\Command;

use Waffle\Commons\Console\Exception\InvalidArgumentException;
use Waffle\Commons\Console\Maker\AbstractMakerCommand;
use Waffle\Commons\Console\Maker\TemplateRenderer;
use Waffle\Commons\Contracts\Console\Enum\ExitCode;
use Waffle\Commons\Contracts\Console\InputInterface;
use Waffle\Commons\Contracts\Console\OutputInterface;

/**
 * Console command to scaffold executable CLI commands (RFC-020).
 */
final readonly class MakeCommandCommand extends AbstractMakerCommand
{
    #[\Override]
    public function getName(): string
    {
        return 'make:command';
    }

    #[\Override]
    public function getDescription(): string
    {
        return 'Generates a Waffle console command class.';
    }

    #[\Override]
    public function execute(InputInterface $input, OutputInterface $output): int
    {
        $input = $this->bindArgumentNames($input, ['name']);
        $className = $input->getArgument('name');

        if ($className === null || mb_trim($className) === '') {
            throw new InvalidArgumentException('[ERROR] Command class name is required (e.g. CustomTaskCommand).');
        }
        $this->assertValidIdentifier($className);

        $commandName = $input->getOption('command-name') ?? 'app:custom-task';
        $this->assertSafeForQuotedStub($commandName, 'command name');
        $force = $input->hasOption('force') || $input->hasOption('f');

        $targetDir = $this->resolveTargetDir($input, 'Console/Command');
        $resolution = $this->resolveNamespaceAndPath($targetDir, $className);

        $stub = $this->loadStub('command');
        $renderer = new TemplateRenderer();

        $compiled = $renderer->render($stub, [
            'NAMESPACE' => $resolution['namespace'],
            'CLASS_NAME' => $className,
            'COMMAND_NAME' => $commandName,
        ]);

        $this->writeFile($resolution['filepath'], $compiled, $force, $output);

        return ExitCode::SUCCESS->value;
    }
}
