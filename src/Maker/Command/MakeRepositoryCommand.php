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
 * Console command to scaffold a stateless RFC-022 repository together with its
 * pure data-mapper pair (RFC-020) — the persistence twin of `make:entity`.
 */
final readonly class MakeRepositoryCommand extends AbstractMakerCommand
{
    #[\Override]
    public function getName(): string
    {
        return 'make:repository';
    }

    #[\Override]
    public function getDescription(): string
    {
        return 'Generates a stateless repository and its data mapper pair (RFC-022).';
    }

    #[\Override]
    public function execute(InputInterface $input, OutputInterface $output): int
    {
        $positionals = self::positionals($input);
        [$repositoryName, $entityName] = $this->names(array_shift($positionals));

        $mapperName = $entityName . 'Mapper';
        $force = $input->hasOption('force') || $input->hasOption('f');
        $identity = $input->getOption('identity') ?? 'id';
        $table = $input->getOption('table') ?? strtolower($entityName) . 's';

        // $identity lands as a BARE `$entity->{{ IDENTITY }}` property-access
        // expression in the mapper stub (no surrounding quotes at all) — the
        // most dangerous of these slots, so it gets the same identifier
        // grammar as a class name. $table is always quote-wrapped in the
        // stubs, but validated the same way for simplicity/consistency
        // rather than escaping a string literal.
        $this->assertValidIdentifier($identity, 'identity field');
        $this->assertValidIdentifier($table, 'table name');
        $fieldNames = $this->fieldNames($identity, $positionals);

        $targetDir = $this->resolveTargetDir($input, 'Repository');
        $resolution = $this->resolveNamespaceAndPath($targetDir, $repositoryName);
        $namespace = $resolution['namespace'];
        $entityFqcn = self::entityNamespace($namespace) . '\\' . $entityName;

        $renderer = new TemplateRenderer();

        $repository = $renderer->render($this->loadStub('repository'), [
            'NAMESPACE' => $namespace,
            'CLASS_NAME' => $repositoryName,
            'ENTITY_FQCN' => $entityFqcn,
            'ENTITY_NAME' => $entityName,
            'MAPPER_NAME' => $mapperName,
            'TABLE' => $table,
            'IDENTITY' => $identity,
        ]);
        $mapper = $renderer->render($this->loadStub('repository_mapper'), [
            'NAMESPACE' => $namespace,
            'CLASS_NAME' => $mapperName,
            'ENTITY_FQCN' => $entityFqcn,
            'ENTITY_NAME' => $entityName,
            'TABLE' => $table,
            'IDENTITY' => $identity,
            'FIELDS_LIST' => implode(', ', array_map(
                static fn(string $name): string => "'" . $name . "'",
                $fieldNames,
            )),
            'ROW_LINES' => implode("\n", array_map(
                static fn(string $name): string => "            '" . $name . "' => \$entity->" . $name . ',',
                $fieldNames,
            )),
        ]);

        $this->writeFile($resolution['filepath'], $repository, $force, $output);
        $this->writeFile($targetDir . '/' . $mapperName . '.php', $mapper, $force, $output);
        $output->writeLine("Set DIALECT in {$repositoryName} to the SQL dialect of your database (now MySQL).");

        return ExitCode::SUCCESS->value;
    }

    /**
     * The raw arguments that are not options: the repository name first, then the fields.
     *
     * @return list<string>
     */
    private static function positionals(InputInterface $input): array
    {
        return array_values(array_filter(
            $input->getRawArguments(),
            static fn(string $arg): bool => !str_starts_with($arg, '-'),
        ));
    }

    /**
     * The repository's class name (suffixed `Repository`) and its entity's.
     *
     * @return array{0: string, 1: string}
     *
     * @throws InvalidArgumentException When the name is missing, not an identifier, or only `Repository`.
     */
    private function names(?string $requestedName): array
    {
        if ($requestedName === null || mb_trim($requestedName) === '') {
            throw new InvalidArgumentException('[ERROR] Repository name is required (e.g. User or UserRepository).');
        }
        $this->assertValidIdentifier($requestedName, 'repository name');

        $repositoryName = str_ends_with($requestedName, 'Repository') ? $requestedName : $requestedName . 'Repository';
        $entityName = substr($repositoryName, 0, -strlen('Repository'));

        if ($entityName === '') {
            throw new InvalidArgumentException(
                '[ERROR] Repository name must carry an entity prefix (e.g. UserRepository).',
            );
        }

        return [$repositoryName, $entityName];
    }

    /**
     * Field names for the mapper projection; the identity always leads. Each name lands as both a quoted array
     * entry (FIELDS_LIST) and a bare `$entity->{name}` property access (ROW_LINES), so each gets the identifier
     * grammar.
     *
     * @param list<string> $fields
     *
     * @return non-empty-list<string>
     *
     * @throws InvalidArgumentException When a field name is not an identifier.
     */
    private function fieldNames(string $identity, array $fields): array
    {
        $fieldNames = [$identity];
        foreach ($fields as $field) {
            $name = explode(':', $field)[0];
            if ($name !== '' && $name !== $identity) {
                $this->assertValidIdentifier($name, 'field name');
                $fieldNames[] = $name;
            }
        }

        return $fieldNames;
    }

    /**
     * Convention: the entity lives in the sibling Entity namespace (src/Repository ⇒ src/Entity); the same
     * namespace otherwise.
     */
    private static function entityNamespace(string $namespace): string
    {
        return str_ends_with($namespace, '\\Repository')
            ? substr($namespace, 0, -strlen('\\Repository')) . '\\Entity'
            : $namespace;
    }
}
