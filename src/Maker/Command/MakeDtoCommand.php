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
 * Console command to scaffold secure Waffle DTOs with native PHP 8.5 property hooks (RFC-020).
 */
final readonly class MakeDtoCommand extends AbstractMakerCommand
{
    #[\Override]
    public function getName(): string
    {
        return 'make:dto';
    }

    #[\Override]
    public function getDescription(): string
    {
        return 'Generates a final DTO with promoted properties and validation hooks.';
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
            throw new InvalidArgumentException('[ERROR] DTO name is required (e.g. UserRegistrationDto).');
        }
        $this->assertValidIdentifier($className);

        $fields = $positionals;
        $force = $input->hasOption('force') || $input->hasOption('f');

        $targetDir = $this->resolveTargetDir($input, 'Dto');
        $resolution = $this->resolveNamespaceAndPath($targetDir, $className);

        $stub = $this->loadStub('dto');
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
