<?php

declare(strict_types=1);

class Cypher
{
    private const NONCE_TTL = 60; // nonce time to live in seconds
    private const DEFAULT_CRYPTO_ALGO = 'aes-256-cbc';

    private const AEAD_ALGO = 'aes-256-gcm';
    private const AEAD_PREFIX = 'v2:';
    private const AEAD_NONCE_BYTES = 12;
    private const AEAD_TAG_BYTES = 16;
    private const SUBKEY_BYTES = 32;

    private function urlsafe_b64encode(string $string): string
    {
        $data = base64_encode($string);
        return str_replace(['+', '/', '='], ['-', '_', ''], $data);
    }

    private function urlsafe_b64decode(string $string): false|string
    {
        $data = str_replace(['-', '_'], ['+', '/'], $string);
        $mod4 = strlen($data) % 4;
        if ($mod4) {
            $data .= substr('====', $mod4);
        }
        return base64_decode($data);
    }

    /**
     * @deprecated Use seal() / open() instead.
     *
     * Unauthenticated AES-CBC with a key of md5($secret) and an IV derived
     * from that same key, so the output is deterministic: the same plaintext
     * and secret always produce the same ciphertext, there is no integrity
     * tag, and the effective key entropy is that of an MD5 digest rendered as
     * hex. Kept byte-for-byte compatible so stored values stay readable --
     * open() falls back to it -- but do not use it for new data.
     */
    public function encrypt(string $data, string $secret): string
    {
        $key = md5($secret);
        $iv = substr(strrev($key), 0, 16);

        $algo = @$_SERVER['TINY_CRYPTO_ALGO'] ?? self::DEFAULT_CRYPTO_ALGO;
        return $this->urlsafe_b64encode(@openssl_encrypt($data, $algo, $key, OPENSSL_RAW_DATA, $iv));
    }

    /**
     * @deprecated Use seal() / open() instead.
     *
     * Unauthenticated AES-CBC with a key of md5($secret) and an IV derived
     * from that same key, so the output is deterministic: the same plaintext
     * and secret always produce the same ciphertext, there is no integrity
     * tag, and the effective key entropy is that of an MD5 digest rendered as
     * hex. Kept byte-for-byte compatible so stored values stay readable --
     * open() falls back to it -- but do not use it for new data.
     */
    public function decrypt(string $data, string $secret): false|string
    {
        $data = $this->urlsafe_b64decode($data);
        $key = md5($secret);
        $iv = substr(strrev($key), 0, 16);

        $algo = @$_SERVER['TINY_CRYPTO_ALGO'] ?? self::DEFAULT_CRYPTO_ALGO;
        return @openssl_decrypt($data, $algo, $key, OPENSSL_RAW_DATA, $iv);
    }

    /**
     * Derive a per-context subkey from the root secret via HKDF-SHA256.
     *
     * $purpose separates primitives ('aead' vs 'index') so the same $context
     * never yields the same key for both; $context separates call sites, so a
     * value sealed as a 'github_oauth_token' cannot be opened, or indexed, as
     * a 'cli_token'. Both are part of the stored format: changing either makes
     * existing values unreadable.
     */
    private function subkey(string $secret, string $context, string $purpose): string
    {
        if ($secret === '') {
            throw new InvalidArgumentException('Cypher: secret must not be empty.');
        }
        if ($context === '') {
            throw new InvalidArgumentException('Cypher: context must not be empty.');
        }

        return hash_hkdf('sha256', $secret, self::SUBKEY_BYTES, $purpose . ':' . $context);
    }

    /**
     * Encrypt a value that must be recoverable, with authentication.
     *
     * AES-256-GCM under an HKDF-derived subkey, random 12-byte nonce, with
     * $context as additional authenticated data. Output is
     * 'v2:' . base64url(nonce . ciphertext . tag) -- non-deterministic, so it
     * cannot be used for lookups by ciphertext equality; use index() for that.
     */
    public function seal(string $data, string $secret, string $context): string
    {
        $key = $this->subkey($secret, $context, 'aead');
        $nonce = random_bytes(self::AEAD_NONCE_BYTES);
        $tag = '';

        $ciphertext = openssl_encrypt(
            $data,
            self::AEAD_ALGO,
            $key,
            OPENSSL_RAW_DATA,
            $nonce,
            $tag,
            $context,
            self::AEAD_TAG_BYTES
        );

        if ($ciphertext === false) {
            throw new RuntimeException('Cypher: seal failed for context "' . $context . '".');
        }

        return self::AEAD_PREFIX . $this->urlsafe_b64encode($nonce . $ciphertext . $tag);
    }

    /**
     * Decrypt a seal()ed value, falling back to legacy decrypt().
     *
     * A value carrying the 'v2:' prefix is authenticated: any change to the
     * nonce, ciphertext, tag or $context returns false. A value without the
     * prefix is read with the deprecated decrypt(), which ignores $context --
     * this is what makes a dual-read migration cheap. Returns false on a
     * malformed or tampered value, so callers must distinguish false from ''.
     */
    public function open(string $data, string $secret, string $context): false|string
    {
        if (!str_starts_with($data, self::AEAD_PREFIX)) {
            return $this->decrypt($data, $secret);
        }

        $raw = $this->urlsafe_b64decode(substr($data, strlen(self::AEAD_PREFIX)));
        if ($raw === false || strlen($raw) < self::AEAD_NONCE_BYTES + self::AEAD_TAG_BYTES) {
            return false;
        }

        $nonce = substr($raw, 0, self::AEAD_NONCE_BYTES);
        $ciphertext = substr($raw, self::AEAD_NONCE_BYTES, -self::AEAD_TAG_BYTES);
        $tag = substr($raw, -self::AEAD_TAG_BYTES);

        $key = $this->subkey($secret, $context, 'aead');

        return openssl_decrypt(
            $ciphertext,
            self::AEAD_ALGO,
            $key,
            OPENSSL_RAW_DATA,
            $nonce,
            $tag,
            $context
        );
    }

    /**
     * Derive a stable, one-way lookup value for a secret-bearing column.
     *
     * HMAC-SHA256 under an HKDF-derived subkey, hex-encoded (64 chars). For
     * columns that store an API key, token or session id only to find the row
     * again: deterministic, so WHERE col = ? still works, but one-way, so a
     * database dump yields no usable credentials. Compare in SQL, or with
     * hash_equals() in PHP -- never with ==.
     */
    public function index(string $data, string $secret, string $context): string
    {
        return hash_hmac('sha256', $data, $this->subkey($secret, $context, 'index'));
    }

    /**
     * Whether a stored value is already in the seal() format.
     *
     * For idempotent backfills and lazy upgrades: a value that is already
     * sealed can be skipped without attempting to decrypt it.
     */
    public function isSealed(string $data): bool
    {
        return str_starts_with($data, self::AEAD_PREFIX);
    }

    private function nonce(): string
    {
        $nonce = explode(' ', microtime());
        return $nonce[1] . substr($nonce[0], 2, 3);
    }

    /**
     * @deprecated Built on encrypt() / decrypt(); inherits their weaknesses.
     */
    public function encryptWithNonce(string $data, string $secret): string
    {
        $nonce = $this->nonce();
        $data = $data . ';' . $nonce;
        return $this->encrypt($data, $secret);
    }

    /**
     * @deprecated Built on encrypt() / decrypt(); inherits their weaknesses.
     */
    public function decryptWithNonce(string $data, string $secret, int $ttl = -1): false|string
    {
        if ($ttl == -1) {
            $ttl = @$_SERVER['TINY_NONCE_TTL'] ?? self::NONCE_TTL;
        }
        try {
            [$data, $nonce] = explode(';', $this->decrypt($data, $secret));
            $diff = (int)$this->nonce() - (int)$nonce;
            if ($diff > $ttl * 1000) {
                return false;
            }
            return $data;
        } catch (\Exception $e) {
            return false;
        }
    }
}

// --------------------------------

// example usage

// $secret = '1a1c73fe1b244366bfb76e463c26c8fe';
// $data = 'string to hash';

// $output = tiny::cypher()->encrypt($data, $secret);
// echo $output . "\n";

// $plaintext = tiny::cypher()->decrypt($output, $secret);
// echo $plaintext . "\n";

tiny::registerHelper('cypher', function() {
    return new Cypher();
});
