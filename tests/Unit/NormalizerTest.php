<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit;

use EnrolmentSync\Import\Normalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NormalizerTest extends TestCase
{
    #[DataProvider('texts')]
    public function testText(string $input, string $expected): void
    {
        self::assertSame($expected, (new Normalizer())->text($input));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function texts(): iterable
    {
        yield 'trims and collapses' => ["  Ana \t\r\n  Maria ", 'Ana Maria'];
        yield 'no-break and ideographic spaces' => ["\u{A0}Ana\u{A0}\u{3000}Maria\u{A0}", 'Ana Maria'];
        yield 'zero-width space and BOM' => ["\u{FEFF}An\u{200B}a", 'Ana'];
        yield 'soft hyphen, direction marks and word joiner' => [
            "\u{202A}An\u{AD}a\u{202C}\u{200E}\u{200F}\u{2060}\u{2064}\u{2066}\u{2069}",
            'Ana',
        ];
        yield 'invisible character before an accent' => ["Zoe\u{200B}\u{308}", 'Zoë'];
        yield 'control characters' => ["A\x07n\u{85}a\x1F", 'An a'];
        yield 'a control character between spaces' => ["Ana \x07 Maria", 'Ana Maria'];
        yield 'decomposed accent' => ["Zoe\u{308}", 'Zoë'];
        yield 'joiners are kept' => ["\u{0915}\u{094D}\u{200D}\u{0937}", "\u{0915}\u{094D}\u{200D}\u{0937}"];
        yield 'only white space' => [" \u{A0}\t", ''];
    }

    #[DataProvider('emails')]
    public function testEmail(string $input, string $expected, bool $valid): void
    {
        $normalizer = new Normalizer();
        $email = $normalizer->email($input);

        self::assertSame($expected, $email);
        self::assertSame($valid, $normalizer->isEmail($email));
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function emails(): iterable
    {
        yield 'plain' => ['user1@example.com', 'user1@example.com', true];
        yield 'upper case' => ['USER15@EXAMPLE.COM', 'user15@example.com', true];
        yield 'surrounding white space' => ["\u{A0} a@example.com\t", 'a@example.com', true];
        yield 'invisible characters' => [
            "a\u{200E}n\u{2060}a\u{AD}@exam\u{200D}ple\u{200C}.com",
            'ana@example.com',
            true,
        ];
        yield 'mailto' => ['MAILTO:a@example.com', 'a@example.com', true];
        yield 'dots and tags are significant' => ['a.b+c@gmail.com', 'a.b+c@gmail.com', true];
        yield 'international domain' => ['Ana@MÜNCHEN.example', 'ana@xn--mnchen-3ya.example', true];
        yield 'ASCII form of the same domain' => ['ana@xn--mnchen-3ya.example', 'ana@xn--mnchen-3ya.example', true];
        yield 'international local part' => ['ZOË@example.com', 'zoë@example.com', true];
        yield 'two at signs' => ['john@example.com@example.com', 'john@example.com@example.com', false];
        yield 'no at sign' => ['john.example.com', 'john.example.com', false];
        yield 'no local part' => ['@example.com', '@example.com', false];
        yield 'no domain' => ['john@', 'john@', false];
        yield 'domain without a dot' => ['john@localhost', 'john@localhost', false];
        yield 'space inside' => ['john smith@example.com', 'john smith@example.com', false];
        yield 'consecutive dots' => ['john..smith@example.com', 'john..smith@example.com', false];
        yield 'empty' => ['', '', false];
    }

    #[DataProvider('names')]
    public function testName(string $input, string $expected): void
    {
        self::assertSame($expected, (new Normalizer())->name($input));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function names(): iterable
    {
        yield 'upper case' => ['NAKAMURA', 'Nakamura'];
        yield 'lower case' => ['ana', 'Ana'];
        yield 'apostrophe' => ["O'BRIEN", "O'Brien"];
        yield 'typographic apostrophe' => ['o’brien', 'O’Brien'];
        yield 'hyphen' => ['mary-jane', 'Mary-Jane'];
        yield 'initials' => ['J.R.', 'J.R.'];
        yield 'lower case initials' => ['j.r. smith', 'J.R. Smith'];
        yield 'brackets' => ['JOHN (JACK)', 'John (Jack)'];
        yield 'quotes' => ['JOHN "JACK" DOE', 'John "Jack" Doe'];
        yield 'several words' => ['  ANA   MARIA ', 'Ana Maria'];
        yield 'accents' => ['ÉLODIE', 'Élodie'];
        yield 'decomposed accents' => ["E\u{301}LODIE", 'Élodie'];
        yield 'mixed case is kept' => ['McDonald', 'McDonald'];
        yield 'particles are kept' => ['van der Berg', 'van der Berg'];
        yield 'script without case' => ['李', '李'];
        yield 'initial' => ['J', 'J'];
    }

    public function testCourseCodeAndKeyword(): void
    {
        self::assertSame('CS 101', (new Normalizer())->courseCode(" cs\u{A0}101 "));
        self::assertSame('student', (new Normalizer())->keyword(' Student '));
        self::assertSame('CS101', (new Normalizer())->courseCode("cs\u{200D}101\u{200E}"));
        self::assertSame('student', (new Normalizer())->keyword("stu\u{200C}dent\u{AD}"));
    }
}
