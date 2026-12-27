<?php

declare(strict_types=1);

namespace Waffle\Commons\Console\Output;

use function addcslashes;
use function preg_replace_callback;

/**
 * Text a command did not write itself (a stored failure, an exception message), as it may reach a terminal: each
 * control character but the tab is shown as its C escape (`\r`, `\033`), so the text can neither drive the terminal
 * nor rewrite or add a line. The 8-bit controls, U+0080 to U+009F, count: U+009B opens an escape sequence alone.
 *
 * @internal The commands' own plumbing, not part of the console's public API.
 */
final readonly class Printable
{
    /** The C0 controls but TAB, DEL, and the C1 controls as UTF-8 writes them (0xC2 and one byte). */
    private const string CONTROL = '/[\x00-\x08\x0A-\x1F\x7F]|\xC2[\x80-\x9F]/';

    public static function text(string $text): string
    {
        return (
            preg_replace_callback(
                self::CONTROL,
                static fn(array $control): string => addcslashes($control[0] ?? '', "\0..\377"),
                $text,
            ) ?? ''
        );
    }
}
