<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit;

use EnrolmentSync\Cli\Arguments;
use EnrolmentSync\Exception\UsageError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ArgumentsTest extends TestCase
{
    public function testImportDefaults(): void
    {
        $arguments = Arguments::parse(['import', '--file', 'a.csv']);

        self::assertSame('import', $arguments->command);
        self::assertSame('a.csv', $arguments->file);
        self::assertFalse($arguments->json);
        self::assertFalse($arguments->dryRun);
        self::assertFalse($arguments->keepMissing);
    }

    public function testBothOptionStylesInAnyOrder(): void
    {
        foreach (
            [
                ['import', '--dry-run', '--format=json', '--file=a=b.csv', '--keep-missing'],
                ['import', '--keep-missing', '--file', 'a=b.csv', '--format', 'json', '--dry-run'],
            ] as $line
        ) {
            $arguments = Arguments::parse($line);

            self::assertSame('a=b.csv', $arguments->file);
            self::assertTrue($arguments->json && $arguments->dryRun && $arguments->keepMissing);
        }
    }

    public function testHelp(): void
    {
        foreach ([['help'], ['--help'], ['-h'], ['import', '--help']] as $line) {
            self::assertSame('help', Arguments::parse($line)->command);
        }
    }

    /**
     * @param list<string> $line
     */
    #[DataProvider('mistakes')]
    public function testMistakes(array $line, string $message): void
    {
        $this->expectException(UsageError::class);
        $this->expectExceptionMessage($message);

        Arguments::parse($line);
    }

    /**
     * @return iterable<string, array{list<string>, string}>
     */
    public static function mistakes(): iterable
    {
        yield 'nothing' => [[], 'no command'];
        yield 'unknown command' => [['export'], 'unknown command "export"'];
        yield 'no file' => [['import', '--dry-run'], 'import needs --file'];
        yield 'empty file' => [['import', '--file='], 'import needs --file'];
        yield 'file without value' => [['import', '--file'], '--file needs a value'];
        yield 'option instead of value' => [['import', '--file', '--dry-run'], '--file needs a value'];
        yield 'bad format' => [['import', '--file=a', '--format=xml'], '--format must be json or text, got "xml"'];
        yield 'mistyped option' => [['import', '--file=a', '--dryrun'], 'unknown option "--dryrun"'];
        yield 'value for a switch' => [['import', '--file=a', '--dry-run=no'], '--dry-run does not take a value'];
        yield 'twice' => [['import', '--file=a', '--file=b'], '--file is given twice'];
        yield 'stray argument' => [['import', 'a.csv'], 'unexpected argument "a.csv"'];
        yield 'create-schema with options' => [['create-schema', '--force'], 'takes no arguments'];
    }
}
