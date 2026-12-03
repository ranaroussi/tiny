<?php

/**
 * Tests for the authenticated Cypher helpers: seal() / open() / index().
 *
 * The legacy encrypt()/decrypt() pair is unauthenticated AES-CBC whose key is
 * md5($secret) and whose IV is derived from that same key, so its output is
 * deterministic and malleable. seal()/open() replace it for reversible
 * secrets; index() replaces it for columns that only ever compare ciphertexts.
 *
 * cypher.php registers itself as a tiny helper when loaded, so the facade is
 * stubbed below -- these tests need no framework bootstrap.
 *
 * Run:  php tests/cypher_test.php
 */

declare(strict_types=1);

if (!class_exists('tiny')) {
    class tiny
    {
        public static function registerHelper(string $name, callable $factory): void
        {
        }
    }
}

require __DIR__ . '/../helpers/cypher.php';

$pass = 0;
$fail = 0;
function check(string $name, bool $ok): void
{
    global $pass, $fail;
    if ($ok) {
        $pass++;
        echo "  PASS  $name\n";
    } else {
        $fail++;
        echo "  FAIL  $name\n";
    }
}

// base64url, mirroring the private helpers in Cypher, so a test can take a
// sealed value apart and put it back together again.
function b64u_decode(string $s): string
{
    $d = str_replace(['-', '_'], ['+', '/'], $s);
    $mod4 = strlen($d) % 4;
    if ($mod4) {
        $d .= substr('====', $mod4);
    }
    return (string)base64_decode($d);
}
function b64u_encode(string $s): string
{
    return str_replace(['+', '/', '='], ['-', '_', ''], base64_encode($s));
}

$c = new Cypher();
$secret = 'b3b1e3f0f0e14c6ca6a4bd3e9f2c7a51';
$ctx = 'server_secret_key';

echo "\n-- seal/open round trip --\n";
$payloads = [
    'empty string' => '',
    'single byte' => 'x',
    'token-like' => 'sk_live_51H8xQ2eZvKYlo2C',
    'utf-8' => "key \u{00e9}\u{4e2d}\u{6587} \u{1f511}",
    'binary with NULs' => "\x00\x01\x02\xff\x00bin",
    '64KiB' => str_repeat('a', 65536),
];
foreach ($payloads as $label => $plain) {
    $sealed = $c->seal($plain, $secret, $ctx);
    check("round trip: $label", $c->open($sealed, $secret, $ctx) === $plain);
}

echo "\n-- format --\n";
$sealed = $c->seal('hello', $secret, $ctx);
check('carries the v2: prefix', str_starts_with($sealed, 'v2:'));
check('isSealed() true for sealed value', $c->isSealed($sealed) === true);
check('isSealed() false for legacy value', $c->isSealed($c->encrypt('hello', $secret)) === false);
check('isSealed() false for empty string', $c->isSealed('') === false);
$raw = b64u_decode(substr($sealed, 3));
check('payload is nonce(12) + ct + tag(16)', strlen($raw) === 12 + strlen('hello') + 16);
check('empty plaintext still carries nonce + tag', strlen(b64u_decode(substr($c->seal('', $secret, $ctx), 3))) === 28);

echo "\n-- non-determinism (this is what the legacy pair got wrong) --\n";
check('two seals of the same input differ', $c->seal('same', $secret, $ctx) !== $c->seal('same', $secret, $ctx));
check('legacy encrypt is deterministic (documents the bug)', $c->encrypt('same', $secret) === $c->encrypt('same', $secret));

echo "\n-- open() distinguishes '' from false --\n";
$sealedEmpty = $c->seal('', $secret, $ctx);
check("open() of sealed '' returns ''", $c->open($sealedEmpty, $secret, $ctx) === '');
check("open() of sealed '' is not false", $c->open($sealedEmpty, $secret, $ctx) !== false);

echo "\n-- dual read: open() falls back to legacy decrypt() --\n";
$legacy = $c->encrypt('legacy-secret-value', $secret);
check('open() reads a legacy value', $c->open($legacy, $secret, $ctx) === 'legacy-secret-value');
check('legacy fallback ignores context', $c->open($legacy, $secret, 'a_different_context') === 'legacy-secret-value');

echo "\n-- authentication: tampering is rejected --\n";
$sealed = $c->seal('tamper-me-please', $secret, $ctx);
$raw = b64u_decode(substr($sealed, 3));
$flip = function (string $raw, int $pos) use ($c, $secret, $ctx): bool {
    $raw[$pos] = chr(ord($raw[$pos]) ^ 0x01);
    return $c->open('v2:' . b64u_encode($raw), $secret, $ctx) === false;
};
check('flipped nonce byte rejected', $flip($raw, 0));
check('flipped ciphertext byte rejected', $flip($raw, 12));
check('flipped tag byte rejected', $flip($raw, strlen($raw) - 1));
check('truncated payload rejected', $c->open('v2:' . b64u_encode(substr($raw, 0, 20)), $secret, $ctx) === false);
check('empty payload rejected', $c->open('v2:', $secret, $ctx) === false);
check('garbage payload rejected', $c->open('v2:!!!!not-base64!!!!', $secret, $ctx) === false);

echo "\n-- key separation --\n";
check('wrong context rejected', $c->open($sealed, $secret, 'formation_admin_key') === false);
check('wrong secret rejected', $c->open($sealed, 'bb33e3f0f0e14c6ca6a4bd3e9f2c7a51', $ctx) === false);

echo "\n-- index(): deterministic, one-way, context-separated --\n";
$token = 'muxi_cli_7f3a9b2c';
$idx = $c->index($token, $secret, 'cli_token');
check('stable within a process', $c->index($token, $secret, 'cli_token') === $idx);
check('64 lowercase hex chars', preg_match('/^[0-9a-f]{64}$/', $idx) === 1);
check('does not contain the input', !str_contains($idx, $token));
check('differs by context', $c->index($token, $secret, 'api_key') !== $idx);
check('differs by secret', $c->index($token, 'bb33e3f0f0e14c6ca6a4bd3e9f2c7a51', 'cli_token') !== $idx);
check('differs by input', $c->index($token . 'x', $secret, 'cli_token') !== $idx);

// Independent re-derivation: HMAC-SHA256 under HKDF-SHA256(secret, info='index:<context>').
$expected = hash_hmac('sha256', $token, hash_hkdf('sha256', $secret, 32, 'index:cli_token'));
check('matches an independent HKDF+HMAC derivation', $idx === $expected);

// Stability across processes -- the property that makes it usable in WHERE clauses.
$code = 'echo hash_hmac("sha256", ' . var_export($token, true)
      . ', hash_hkdf("sha256", ' . var_export($secret, true) . ', 32, "index:cli_token"));';
$subprocess = (string)shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code));
check('stable across processes', $subprocess === $idx);

// A sealed value can never be used as a lookup key; an indexed one always can.
check('index of a sealed value is not the index of the plaintext', $c->index($c->seal($token, $secret, $ctx), $secret, 'cli_token') !== $idx);

echo "\n-- argument validation --\n";
$throws = function (callable $fn): bool {
    try {
        $fn();
        return false;
    } catch (InvalidArgumentException) {
        return true;
    }
};
check('seal() rejects empty secret', $throws(fn() => $c->seal('x', '', $ctx)));
check('seal() rejects empty context', $throws(fn() => $c->seal('x', $secret, '')));
check('index() rejects empty secret', $throws(fn() => $c->index('x', '', $ctx)));
check('index() rejects empty context', $throws(fn() => $c->index('x', $secret, '')));
check('open() rejects empty context for a v2 value', $throws(fn() => $c->open($sealed, $secret, '')));

echo "\n========================================\n";
echo "  $pass passed, $fail failed\n";
echo "========================================\n";
exit($fail === 0 ? 0 : 1);
