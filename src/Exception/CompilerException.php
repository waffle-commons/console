<?php

declare(strict_types=1);

namespace Waffle\Commons\Console\Exception;

/**
 * Raised by the AOT-01 {@see \Waffle\Commons\Console\Compiler\ContainerCompiler}
 * when a service graph cannot be compiled to static PHP source (e.g. a
 * container that does not implement `CompilableContainerInterface`).
 *
 * @deprecated since 0.1.0-beta8, with the compiler, its only source; removed in 1.0.0-RC1
 */
final class CompilerException extends ConsoleException {}
