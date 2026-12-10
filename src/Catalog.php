<?php

declare(strict_types=1);

namespace LitePageBlocks;

/**
 * POC port of the premium catalogue server (`@litepageblocks/catalog` server.ts + crypto.ts), for when our
 * catalogue service runs on PHP. Same wire format: the JS editor (`loadCatalog`) opens it.
 *
 * Needs ext-openssl (EC keys, AES-256-GCM) and PHP 8.1+ (hash_hkdf, openssl_pkey_derive).
 *
 *   $res = Catalog::response($request->json()->all(),
 *       findLicence: fn (string $site) => License::where('site', $site)->first()?->only(['site', 'token', 'expires']),
 *       content: fn (array $licence) => ['blocks' => PremiumBlock::pluck('json')->all(), 'themes' => [...], 'templates' => [...]],
 *       signingKey: ['kid' => 'k2026', 'privatePem' => file_get_contents(storage_path('keys/catalog.pem'))],
 *   );
 *   return response()->json($res['body'], $res['status']);
 *
 * Pass content rows as JSON strings (or decoded with objects, not assoc arrays), so `{}` stays `{}`.
 */
final class Catalog
{
    /** DER prefix of a P-256 SubjectPublicKeyInfo; + 65-byte uncompressed point = a PEM-able key. */
    private const P256_SPKI_PREFIX = '3059301306072a8648ce3d020106082a8648ce3d030107034200';

    /**
     * @param array<string, mixed> $request site, token, key (the editor session's public key)
     * @param callable(string, string): (array{site: string, token: string, expires: string}|null) $findLicence
     *        (site, token sent by the site; the returned token must still equal it)
     * @param callable(array): array{blocks?: array, themes?: array, templates?: array} $content
     * @param array{kid: string, privatePem: string} $signingKey
     * @return array{status: int, body: array<string, mixed>}
     */
    public static function response(array $request, callable $findLicence, callable $content, array $signingKey, ?\DateTimeImmutable $now = null): array
    {
        $site = is_string($request['site'] ?? null) ? $request['site'] : '';
        $token = is_string($request['token'] ?? null) ? $request['token'] : '';
        $key = is_string($request['key'] ?? null) ? $request['key'] : '';
        if ($site === '' || $token === '' || $key === '') {
            return ['status' => 400, 'body' => ['error' => 'site, token and key are required']];
        }
        $licence = $findLicence($site, $token);
        if (!is_array($licence) || !hash_equals((string) ($licence['token'] ?? ''), $token)) {
            return ['status' => 403, 'body' => ['error' => 'unknown site or token']];
        }

        $utc = new \DateTimeZone('UTC');
        $now = ($now ?? new \DateTimeImmutable('now'))->setTimezone($utc);
        $status = $now <= new \DateTimeImmutable((string) $licence['expires'], $utc) ? 'active' : 'lapsed';
        $issued = $now->format('Y-m-d\TH:i:s.v\Z');
        $watermark = substr(hash('sha256', $licence['site'] . '|' . $issued), 0, 12);
        $rows = $content($licence);
        $objects = static fn (array $list): array => array_values(array_map(
            static fn ($row) => is_string($row) ? json_decode($row, false, 512, JSON_THROW_ON_ERROR) : json_decode(json_encode($row, JSON_THROW_ON_ERROR), false),
            $list,
        ));
        $basic = static fn (array $list): array => array_values(array_filter($list, static fn ($x) => is_object($x) && ($x->tier ?? null) === 'basic'));
        $stamp = static function ($block) use ($licence, $watermark) {
            if (!is_object($block)) {
                return $block;
            }
            $block = clone $block;
            $block->css = (isset($block->css) && is_string($block->css) ? $block->css : '') . "\n/* premium block licensed to {$licence['site']} · {$watermark} */";
            return $block;
        };

        $payload = [
            'site' => $licence['site'],
            'issued' => $issued,
            'expires' => (string) $licence['expires'],
            'status' => $status,
            'watermark' => $watermark,
            // Lapsed: all blocks still come (premium ones lock in the editor); of themes and templates
            // only the `basic` tier (built-ins) comes.
            'blocks' => array_map($stamp, $objects($rows['blocks'] ?? [])),
            'themes' => $status === 'active' ? $objects($rows['themes'] ?? []) : $basic($objects($rows['themes'] ?? [])),
            'templates' => $status === 'active' ? $objects($rows['templates'] ?? []) : $basic($objects($rows['templates'] ?? [])),
        ];
        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;
        $text = json_encode($payload, $flags);
        $envelope = json_encode(['kid' => $signingKey['kid'], 'payload' => $text, 'sig' => self::sign($text, $signingKey['privatePem'])], $flags);

        return ['status' => 200, 'body' => self::seal($envelope, $key, (string) $licence['site'])];
    }

    /** ECDSA P-256 / SHA-256, as raw r‖s (what WebCrypto verifies), base64. */
    public static function sign(string $text, string $privatePem): string
    {
        if (!openssl_sign($text, $der, $privatePem, OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('wpb catalog: signing failed');
        }
        return base64_encode(self::derToRaw($der));
    }

    /**
     * Encrypt for the editor session that sent `$clientPublic` (base64 raw P-256 point):
     * fresh ECDH key → shared secret → HKDF-SHA256 (salt, info "wpb-catalog-v1|site") → AES-256-GCM, site as AAD.
     *
     * @return array{v: int, key: string, salt: string, iv: string, data: string}
     */
    public static function seal(string $text, string $clientPublic, string $site): array
    {
        $raw = base64_decode($clientPublic, true);
        if ($raw === false || strlen($raw) !== 65 || $raw[0] !== "\x04") {
            throw new \InvalidArgumentException('wpb catalog: invalid session key');
        }
        $peer = openssl_pkey_get_public(self::pem('PUBLIC KEY', hex2bin(self::P256_SPKI_PREFIX) . $raw));
        $mine = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        if ($peer === false || $mine === false) {
            throw new \RuntimeException('wpb catalog: EC key setup failed');
        }
        $shared = openssl_pkey_derive($peer, $mine, 32);
        if ($shared === false) {
            throw new \RuntimeException('wpb catalog: key agreement failed');
        }
        $salt = random_bytes(16);
        $iv = random_bytes(12);
        $aes = hash_hkdf('sha256', $shared, 32, 'wpb-catalog-v1|' . $site, $salt);
        $data = openssl_encrypt($text, 'aes-256-gcm', $aes, OPENSSL_RAW_DATA, $iv, $tag, $site, 16);
        if ($data === false) {
            throw new \RuntimeException('wpb catalog: encryption failed');
        }
        $ec = openssl_pkey_get_details($mine)['ec'];
        $point = "\x04" . str_pad($ec['x'], 32, "\0", STR_PAD_LEFT) . str_pad($ec['y'], 32, "\0", STR_PAD_LEFT);

        return ['v' => 1, 'key' => base64_encode($point), 'salt' => base64_encode($salt), 'iv' => base64_encode($iv), 'data' => base64_encode($data . $tag)];
    }

    private static function pem(string $label, string $der): string
    {
        return "-----BEGIN {$label}-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END {$label}-----\n";
    }

    /** DER `SEQUENCE { INTEGER r, INTEGER s }` → 64-byte r‖s. */
    private static function derToRaw(string $der): string
    {
        $pos = 2 + (ord($der[1]) & 0x80 ? ord($der[1]) & 0x7f : 0);
        $out = '';
        for ($i = 0; $i < 2; $i++) {
            if (ord($der[$pos]) !== 0x02) {
                throw new \RuntimeException('wpb catalog: bad signature encoding');
            }
            $len = ord($der[$pos + 1]);
            $int = ltrim(substr($der, $pos + 2, $len), "\0");
            $out .= str_pad($int, 32, "\0", STR_PAD_LEFT);
            $pos += 2 + $len;
        }
        return $out;
    }
}
