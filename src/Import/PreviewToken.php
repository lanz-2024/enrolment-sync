<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use EnrolmentSync\Exception\InvalidToken;

/**
 * Proof that a particular plan for a particular file was previewed.
 *
 * Format: v1.<expiry, unix time>.<base64url HMAC-SHA256>. The plan digest is signed but not part of
 * the token, so whoever checks a token recomputes the plan first.
 */
final readonly class PreviewToken
{
    private const string VERSION = 'v1';

    public function __construct(
        #[\SensitiveParameter]
        private string $secret,
        private int $ttlSeconds,
    ) {
    }

    /**
     * @return array{token: string, expiresAt: \DateTimeImmutable}
     */
    public function issue(
        string $fileSha256,
        string $planDigest,
        bool $keepMissing,
        \DateTimeImmutable $now = new \DateTimeImmutable(),
    ): array {
        $expires = $now->getTimestamp() + $this->ttlSeconds;

        return [
            'token' => implode('.', [
                self::VERSION,
                $expires,
                $this->sign($fileSha256, $planDigest, $keepMissing, $expires),
            ]),
            'expiresAt' => new \DateTimeImmutable('@' . $expires),
        ];
    }

    /**
     * @throws InvalidToken
     */
    public function verify(
        string $token,
        string $fileSha256,
        string $planDigest,
        bool $keepMissing,
        \DateTimeImmutable $now = new \DateTimeImmutable(),
    ): void {
        if (preg_match('/^v1\.(\d{1,12})\.([A-Za-z0-9_-]{43})$/D', $token, $part) !== 1) {
            throw new InvalidToken('the preview token is malformed');
        }

        $expires = (int) $part[1];
        if (!hash_equals($this->sign($fileSha256, $planDigest, $keepMissing, $expires), $part[2])) {
            throw new InvalidToken(
                'the preview token does not belong to this file and plan: preview the file again',
            );
        }
        if ($now->getTimestamp() >= $expires) {
            throw new InvalidToken('the preview token has expired: preview the file again');
        }
    }

    private function sign(string $fileSha256, string $planDigest, bool $keepMissing, int $expires): string
    {
        $payload = implode('|', [$fileSha256, $planDigest, $keepMissing ? '1' : '0', $expires]);

        return rtrim(strtr(base64_encode(hash_hmac('sha256', $payload, $this->secret, true)), '+/', '-_'), '=');
    }
}
