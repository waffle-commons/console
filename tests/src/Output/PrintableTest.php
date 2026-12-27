<?php

declare(strict_types=1);

namespace WaffleTests\Commons\Console\Output;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Waffle\Commons\Console\Output\Printable;
use WaffleTests\Commons\Console\AbstractTestCase;

#[CoversClass(Printable::class)]
final class PrintableTest extends AbstractTestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function texts(): iterable
    {
        yield 'a terminal title sequence' => ["\e]0;x\a", '\\033]0;x\\a'];
        yield 'a colour' => ["\e[31mred\e[0m", '\\033[31mred\\033[0m'];
        yield 'a carriage return that rewrites the line' => ["real\rfake", 'real\\rfake'];
        yield 'a line feed that adds one' => ["one\ntwo", 'one\\ntwo'];
        yield 'NUL, backspace and DEL' => ["a\0b\x08c\x7F", 'a\\000b\\bc\\177'];
        yield 'an 8-bit sequence opener (U+009B)' => ["\u{9B}31m", '\\302\\23331m'];
        yield 'a tab is kept' => ["a\tb", "a\tb"];
        yield 'accents, symbols and backslashes are kept' => ['App\\Échec → « 5 € »', 'App\\Échec → « 5 € »'];
    }

    #[DataProvider('texts')]
    public function testControlCharactersAreShownAndNeverSent(string $text, string $shown): void
    {
        static::assertSame($shown, Printable::text($text));
    }
}
