<?php

declare(strict_types=1);

namespace Waffle\Commons\Console\Maker\Command;

use Waffle\Commons\Console\Exception\InvalidArgumentException;
use Waffle\Commons\Console\Maker\AbstractMakerCommand;
use Waffle\Commons\Console\Maker\Generator\PropertyHookGenerator;
use Waffle\Commons\Console\Maker\TemplateRenderer;
use Waffle\Commons\Contracts\Console\Enum\ExitCode;
use Waffle\Commons\Contracts\Console\InputInterface;
use Waffle\Commons\Contracts\Console\OutputInterface;

/**
 * Console command to scaffold immutable RFC-022 persistence entities with
 * native PHP 8.5 property hooks (RFC-020).
 */
final readonly class MakeEntityCommand extends AbstractMakerCommand
{
    #[\Override]
    public function getName(): string
    {
        return 'make:entity';
    }

    #[\Override]
    public function getDescription(): string
    {
        return 'Generates an immutable persistence entity with validation hooks (RFC-022).';
    }

    #[\Override]
    public function execute(InputInterface $input, OutputInterface $output): int
    {
        $rawArgs = $input->getRawArguments();
        $positionals = [];

        foreach ($rawArgs as $arg) {
            if (str_starts_with($arg, '-')) {
                continue;
            }
            $positionals[] = $arg;
        }

        $className = array_shift($positionals);

        if ($className === null || mb_trim($className) === '') {
            throw new InvalidArgumentException('[ERROR] Entity name is required (e.g. User).');
        }
        $this->assertValidIdentifier($className);

        $fields = $positionals;
        $force = $input->hasOption('force') || $input->hasOption('f');

        $targetDir = $this->resolveTargetDir($input, 'Entity');
        $resolution = $this->resolveNamespaceAndPath($targetDir, $className);

        $stub = $this->loadStub('entity');
        $generator = new PropertyHookGenerator();
        $generated = $generator->generate($fields);

        $renderer = new TemplateRenderer();
        $compiled = $renderer->render($stub, [
            'NAMESPACE' => $resolution['namespace'],
            'CLASS_NAME' => $className,
            'PROPERTIES' => $generated['properties'],
            'CONSTRUCTOR_PARAMS' => $generated['constructorParams'],
            'ASSIGNMENTS' => $generated['assignments'],
        ]);

        $this->writeFile($resolution['filepath'], $compiled, $force, $output);

        return ExitCode::SUCCESS->value;
    }
}
