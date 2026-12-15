<?php

declare(strict_types=1);

namespace App\Mcp;

/**
 * The token preview_import gives out and apply_import needs: proof that this file was previewed,
 * and of what the preview showed.
 *
 * A token is "issued_at.file_hash.fingerprint.signature". The parts are readable on purpose;
 * the signature (an HMAC with a secret only this server knows) is what stops anyone from
 * making or changing a token.
 */
final readonly class PreviewToken
{
    private function __construct(
        public int $issuedAt,
        public string $fileHash,
        public string $fingerprint,
    ) {
    }

    /**
     * @param string $fileHash the file's sha256
     * @param string $fingerprint Staging::fingerprint() of the preview
     */
    public static function issue(string $secret, int $issuedAt, string $fileHash, string $fingerprint): string
    {
        $payload = "$issuedAt.$fileHash.$fingerprint";

        return $payload . '.' . hash_hmac('sha256', $payload, $secret);
    }

    /**
     * Checks the signature and the age of a token.
     *
     * @throws ToolError when the token was not made by this server run, or is too old
     */
    public static function read(string $secret, string $token, int $now, int $maxAgeSeconds): self
    {
        $parts = explode('.', $token);

        if (count($parts) !== 4 || !ctype_digit($parts[0])) {
            throw new ToolError('The token is not valid. Call preview_import to get one.');
        }

        [$issuedAt, $fileHash, $fingerprint, $signature] = $parts;
        $expected = hash_hmac('sha256', "$issuedAt.$fileHash.$fingerprint", $secret);

        // hash_equals takes the same time however many characters match, so the signature cannot be guessed bit by bit.
        if (!hash_equals($expected, $signature)) {
            throw new ToolError(
                'The token is not valid. It was not made by this server, or the server has restarted since. '
                . 'Call preview_import again.',
            );
        }

        if ($now - (int) $issuedAt > $maxAgeSeconds) {
            throw new ToolError(
                'The token has expired (it lasts ' . intdiv($maxAgeSeconds, 60) . ' minutes). Call preview_import again.',
            );
        }

        return new self((int) $issuedAt, $fileHash, $fingerprint);
    }
}
