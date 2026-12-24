<?php

declare(strict_types=1);

namespace DigiPay\Crawler;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Raised when a JWT fails verification. Carries a machine-readable error code
 * so the transport layer (TokenValidator) can map it to an HTTP status/response.
 */
class JwtException extends \Exception
{
    private string $errorCode;

    public function __construct(string $errorCode, string $message)
    {
        parent::__construct($message);
        $this->errorCode = $errorCode;
    }

    public function getErrorCode(): string
    {
        return $this->errorCode;
    }
}

/**
 * Minimal, dependency-free verifier for EdDSA (Ed25519) JWTs.
 *
 * Verifies signatures locally with PHP's built-in libsodium — no external
 * library and no round-trip to DigiPay. The private key lives only in the
 * DigiPay (Java) backend; this class only ever needs the public key(s).
 *
 * Security choices:
 *  - Only "EdDSA" is accepted. "none", "HS*" and any other alg are rejected
 *    up front to prevent algorithm-confusion attacks.
 *  - `exp` is required; `nbf`/`iat` are validated when present (with leeway).
 *  - `aud` must match this shop, so a token minted for one shop cannot be
 *    replayed against another.
 *  - `kid` in the header selects a key, enabling zero-downtime key rotation.
 */
class JwtVerifier
{
    public const ALG = 'EdDSA';

    /** @var array<string, string> map of kid => raw base64 public key (32 bytes). '' = default key. */
    private array $publicKeys;

    /** Default cap on how far a token's exp may be from now, in seconds. */
    public const DEFAULT_MAX_TTL = 300;

    /** Allowed clock skew, in seconds, for exp/nbf/iat checks. */
    private int $leeway;

    /** Max allowed lifetime from now to exp, in seconds. 0 disables the cap. */
    private int $maxTtl;

    /**
     * @param string|array<string, string> $publicKeys A single base64 raw key,
     *                                                  or a map of kid => key.
     * @param int                          $leeway     Clock-skew tolerance (s).
     * @param int                          $maxTtl     Reject tokens whose exp is
     *                                                 more than this many seconds
     *                                                 in the future. 0 disables.
     */
    public function __construct($publicKeys, int $leeway = 30, int $maxTtl = self::DEFAULT_MAX_TTL)
    {
        if (is_string($publicKeys)) {
            $publicKeys = ['' => $publicKeys];
        }
        $this->publicKeys = $publicKeys;
        $this->leeway = max(0, $leeway);
        $this->maxTtl = max(0, $maxTtl);
    }

    /**
     * Verify a compact JWT and return its claims.
     *
     * @param string $jwt              The compact serialized JWT.
     * @param string $expectedAudience The value the token's `aud` must equal.
     *
     * @return array<string, mixed> The decoded claims.
     *
     * @throws JwtException When the token is malformed, unsigned by us, expired,
     *                      or not intended for this shop.
     */
    public function verify(string $jwt, string $expectedAudience): array
    {
        if (!function_exists('sodium_crypto_sign_verify_detached')) {
            throw new JwtException('crypto_unavailable', 'libsodium Ed25519 support is not available on this server');
        }

        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            throw new JwtException('malformed', 'A JWT must have exactly three segments');
        }
        [$headerB64, $payloadB64, $signatureB64] = $parts;

        $headerJson = self::base64UrlDecode($headerB64);
        $payloadJson = self::base64UrlDecode($payloadB64);
        $signature = self::base64UrlDecode($signatureB64);
        if ($headerJson === null || $payloadJson === null || $signature === null) {
            throw new JwtException('malformed', 'Invalid base64url encoding in JWT');
        }

        $header = json_decode($headerJson, true);
        $claims = json_decode($payloadJson, true);
        if (!is_array($header) || !is_array($claims)) {
            throw new JwtException('malformed', 'Invalid JSON in JWT header or payload');
        }

        // Strict algorithm check — never trust the token's own choice beyond EdDSA.
        $alg = $header['alg'] ?? '';
        if ($alg !== self::ALG) {
            throw new JwtException('bad_alg', 'Unexpected JWT alg; only EdDSA is accepted');
        }
        if (($header['typ'] ?? 'JWT') !== 'JWT') {
            throw new JwtException('bad_typ', 'Unexpected JWT typ');
        }

        // Resolve the verification key (supports kid-based rotation).
        $kid = (isset($header['kid']) && is_string($header['kid'])) ? $header['kid'] : '';
        $rawKey = $this->publicKeys[$kid] ?? ($this->publicKeys[''] ?? null);
        if ($rawKey === null) {
            throw new JwtException('unknown_kid', 'No public key configured for the token kid');
        }
        $key = base64_decode($rawKey, true);
        if ($key === false || strlen($key) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            throw new JwtException('bad_key', 'Configured public key is not a 32-byte Ed25519 key');
        }

        // Verify the signature over the exact "header.payload" bytes we received.
        $signingInput = $headerB64 . '.' . $payloadB64;
        if (!sodium_crypto_sign_verify_detached($signature, $signingInput, $key)) {
            throw new JwtException('bad_signature', 'JWT signature verification failed');
        }

        $this->assertTemporalClaims($claims);
        $this->assertAudience($claims, $expectedAudience);

        return $claims;
    }

    /**
     * @param array<string, mixed> $claims
     *
     * @throws JwtException
     */
    private function assertTemporalClaims(array $claims): void
    {
        $now = time();

        if (isset($claims['nbf']) && is_numeric($claims['nbf']) && $now + $this->leeway < (int) $claims['nbf']) {
            throw new JwtException('not_yet_valid', 'Token is not valid yet (nbf)');
        }

        if (isset($claims['iat']) && is_numeric($claims['iat']) && $now + $this->leeway < (int) $claims['iat']) {
            throw new JwtException('bad_iat', 'Token was issued in the future (iat)');
        }

        if (!isset($claims['exp']) || !is_numeric($claims['exp'])) {
            throw new JwtException('missing_exp', 'Token is missing a required exp claim');
        }
        $exp = (int) $claims['exp'];
        if ($now - $this->leeway >= $exp) {
            throw new JwtException('expired', 'Token has expired');
        }

        // Bound the replay window: a token may not be valid for longer than
        // maxTtl from now, no matter how far out its exp claims to be.
        if ($this->maxTtl > 0 && $exp - $now > $this->maxTtl + $this->leeway) {
            throw new JwtException('exp_too_far', 'Token lifetime exceeds the allowed maximum');
        }
    }

    /**
     * @param array<string, mixed> $claims
     *
     * @throws JwtException
     */
    private function assertAudience(array $claims, string $expectedAudience): void
    {
        $aud = $claims['aud'] ?? null;

        if (is_string($aud)) {
            $matches = hash_equals($expectedAudience, $aud);
        } elseif (is_array($aud)) {
            $matches = in_array($expectedAudience, $aud, true);
        } else {
            $matches = false;
        }

        if (!$matches) {
            throw new JwtException('bad_audience', 'Token audience does not match this shop');
        }
    }

    /**
     * Decode base64url, returning null on failure (strict).
     */
    private static function base64UrlDecode(string $data): ?string
    {
        $remainder = strlen($data) % 4;
        if ($remainder !== 0) {
            $data .= str_repeat('=', 4 - $remainder);
        }
        $decoded = base64_decode(strtr($data, '-_', '+/'), true);

        return $decoded === false ? null : $decoded;
    }
}
