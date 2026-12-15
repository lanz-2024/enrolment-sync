<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit;

use EnrolmentSync\Exception\InvalidToken;
use EnrolmentSync\Import\PreviewToken;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PreviewTokenTest extends TestCase
{
    private const string ISSUED = '2026-03-01T00:00:00Z';

    public function testATokenIsValidForWhatItWasIssuedFor(): void
    {
        $issued = self::tokens()->issue('file', 'plan', false, new \DateTimeImmutable(self::ISSUED));

        self::assertStringStartsWith('v1.', $issued['token']);
        self::assertSame('2026-03-01T01:00:00+00:00', $issued['expiresAt']->format('c'));

        // Throws when the token is refused.
        self::tokens()->verify($issued['token'], 'file', 'plan', false, new \DateTimeImmutable('2026-03-01T00:59:59Z'));
    }

    #[DataProvider('misuses')]
    public function testItIsRefusedForAnythingElse(
        string $file,
        string $plan,
        bool $keepMissing,
        string $secret,
        string $time,
        string $message,
    ): void {
        $token = self::tokens()->issue('file', 'plan', false, new \DateTimeImmutable(self::ISSUED))['token'];

        $this->expectException(InvalidToken::class);
        $this->expectExceptionMessage($message);

        self::tokens($secret)->verify($token, $file, $plan, $keepMissing, new \DateTimeImmutable($time));
    }

    /**
     * @return iterable<string, array{string, string, bool, string, string, string}>
     */
    public static function misuses(): iterable
    {
        $mismatch = 'does not belong to this file and plan';

        yield 'another file' => ['other', 'plan', false, 'secret', self::ISSUED, $mismatch];
        yield 'another plan' => ['file', 'other', false, 'secret', self::ISSUED, $mismatch];
        yield 'another option' => ['file', 'plan', true, 'secret', self::ISSUED, $mismatch];
        yield 'another secret' => ['file', 'plan', false, 'guess', self::ISSUED, $mismatch];
        yield 'too late' => ['file', 'plan', false, 'secret', '2026-03-01T01:00:00Z', 'has expired'];
    }

    public function testTheExpiryCannotBeExtended(): void
    {
        [$version, $expires, $signature] = explode('.', self::tokens()->issue('file', 'plan', false)['token']);

        $this->expectException(InvalidToken::class);
        $this->expectExceptionMessage('does not belong');

        self::tokens()->verify(implode('.', [$version, (int) $expires + 1, $signature]), 'file', 'plan', false);
    }

    #[DataProvider('malformed')]
    public function testMalformedTokens(string $token): void
    {
        $this->expectException(InvalidToken::class);
        $this->expectExceptionMessage('malformed');

        self::tokens()->verify($token, 'file', 'plan', false);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function malformed(): iterable
    {
        $signature = str_repeat('a', 43);

        yield 'empty' => [''];
        yield 'text' => ['please'];
        yield 'other version' => ["v2.1.{$signature}"];
        yield 'no expiry' => ["v1..{$signature}"];
        yield 'short signature' => ['v1.1.abc'];
        yield 'trailing newline' => ["v1.1.{$signature}\n"];
    }

    private static function tokens(string $secret = 'secret'): PreviewToken
    {
        return new PreviewToken($secret, 3600);
    }
}
