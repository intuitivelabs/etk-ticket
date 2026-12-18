<?php
/**
 * ETK1 event ticket QR codes: create, sign and verify.
 *
 * One file, no dependencies beyond PHP's own sodium extension (bundled since PHP 7.2).
 * Format: SPEC.md in https://github.com/intuitivelabs/etk-ticket
 *
 * Copyright 2026 ipteles s.r.o. Licensed under the Apache License 2.0.
 */
declare(strict_types=1);

namespace Etk;

/** Thrown for malformed input: a bad key, an over-long field, a broken token. */
class EtkException extends \RuntimeException
{
}

/** Base45 (RFC 9285). Output uses only characters of the QR alphanumeric set. */
final class Base45
{
    const ALPHABET = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ $%*+-./:';

    public static function encode(string $bytes): string
    {
        $out = '';
        $len = strlen($bytes);
        for ($i = 0; $i < $len; $i += 2) {
            if ($i + 1 < $len) {
                $n = ord($bytes[$i]) * 256 + ord($bytes[$i + 1]);
                $out .= self::ALPHABET[$n % 45] . self::ALPHABET[intdiv($n, 45) % 45] . self::ALPHABET[intdiv($n, 2025)];
            } else {
                $n = ord($bytes[$i]);
                $out .= self::ALPHABET[$n % 45] . self::ALPHABET[intdiv($n, 45)];
            }
        }
        return $out;
    }

    public static function decode(string $text): string
    {
        $len = strlen($text);
        if ($len % 3 === 1) {
            throw new EtkException('base45: invalid length');
        }
        $val = function (int $i) use ($text): int {
            $v = strpos(self::ALPHABET, $text[$i]);
            if ($v === false) {
                throw new EtkException('base45: invalid character');
            }
            return $v;
        };
        $out = '';
        for ($i = 0; $i < $len; $i += 3) {
            if ($i + 2 < $len) {
                $n = $val($i) + $val($i + 1) * 45 + $val($i + 2) * 2025;
                if ($n > 0xffff) {
                    throw new EtkException('base45: invalid triplet');
                }
                $out .= chr($n >> 8) . chr($n & 0xff);
            } else {
                $n = $val($i) + $val($i + 1) * 45;
                if ($n > 0xff) {
                    throw new EtkException('base45: invalid pair');
                }
                $out .= chr($n);
            }
        }
        return $out;
    }
}

/** A CBOR byte string. A plain PHP string stands for a CBOR text string. */
final class CborBytes
{
    /** @var string */
    public $bytes;

    public function __construct(string $bytes)
    {
        $this->bytes = $bytes;
    }
}

final class CborTag
{
    /** @var int */
    public $tag;
    public $value;

    public function __construct(int $tag, $value)
    {
        $this->tag = $tag;
        $this->value = $value;
    }
}

/** A CBOR map. Keys are integers or text strings and keep their type (1 is not "1"). */
final class CborMap
{
    private $keys = [];
    private $values = [];

    /** @param array $items optional initial content, key => value */
    public function __construct(array $items = [])
    {
        foreach ($items as $k => $v) {
            $this->set($k, $v);
        }
    }

    public function set($key, $value): void
    {
        $i = $this->index($key);
        if ($i === null) {
            $this->keys[] = $key;
            $this->values[] = $value;
        } else {
            $this->values[$i] = $value;
        }
    }

    public function has($key): bool
    {
        return $this->index($key) !== null;
    }

    public function get($key)
    {
        $i = $this->index($key);
        return $i === null ? null : $this->values[$i];
    }

    /** @return array list of [key, value] */
    public function pairs(): array
    {
        $out = [];
        foreach ($this->keys as $i => $k) {
            $out[] = [$k, $this->values[$i]];
        }
        return $out;
    }

    private function index($key): ?int
    {
        foreach ($this->keys as $i => $k) {
            if ($k === $key) {
                return $i;
            }
        }
        return null;
    }
}

/**
 * Minimal deterministic CBOR (RFC 8949) for the subset ETK1 uses: integers, byte
 * strings, text strings, arrays, maps, tags. No floats, no indefinite lengths.
 *
 * PHP values: int, string (text), CborBytes, list array, CborMap, CborTag.
 */
final class Cbor
{
    const MAX_SAFE_INTEGER = 9007199254740991;

    public static function encode($v): string
    {
        if (is_int($v)) {
            return $v >= 0 ? self::head(0, $v) : self::head(1, -1 - $v);
        }
        if (is_string($v)) {
            if (!Text::isUtf8($v)) {
                throw new EtkException('cbor: text is not valid UTF-8');
            }
            return self::head(3, strlen($v)) . $v;
        }
        if ($v instanceof CborBytes) {
            return self::head(2, strlen($v->bytes)) . $v->bytes;
        }
        if ($v instanceof CborMap) {
            $entries = [];
            foreach ($v->pairs() as $pair) {
                if (!is_int($pair[0]) && !is_string($pair[0])) {
                    throw new EtkException('cbor: unsupported map key');
                }
                $entries[] = [self::encode($pair[0]), self::encode($pair[1])];
            }
            usort($entries, function (array $a, array $b): int {
                if (strlen($a[0]) !== strlen($b[0])) {
                    return strlen($a[0]) - strlen($b[0]);
                }
                return strcmp($a[0], $b[0]);
            });
            $out = self::head(5, count($entries));
            foreach ($entries as $e) {
                $out .= $e[0] . $e[1];
            }
            return $out;
        }
        if ($v instanceof CborTag) {
            return self::head(6, $v->tag) . self::encode($v->value);
        }
        if (is_array($v)) {
            $out = self::head(4, count($v));
            foreach ($v as $x) {
                $out .= self::encode($x);
            }
            return $out;
        }
        throw new EtkException('cbor: unsupported value');
    }

    private static function head(int $major, int $n): string
    {
        $m = $major << 5;
        if ($n < 0 || $n > self::MAX_SAFE_INTEGER) {
            throw new EtkException('cbor: unsupported integer');
        }
        if ($n < 24) {
            return chr($m | $n);
        }
        if ($n < 0x100) {
            return chr($m | 24) . chr($n);
        }
        if ($n < 0x10000) {
            return chr($m | 25) . pack('n', $n);
        }
        if ($n < 0x100000000) {
            return chr($m | 26) . pack('N', $n);
        }
        return chr($m | 27) . pack('N', $n >> 32) . pack('N', $n & 0xffffffff);
    }

    public static function decode(string $bytes)
    {
        $pos = 0;
        $v = self::item($bytes, $pos, 0);
        if ($pos !== strlen($bytes)) {
            throw new EtkException('cbor: trailing data');
        }
        return $v;
    }

    private static function need(string $bytes, int $pos, int $n): void
    {
        if ($n < 0 || $pos + $n > strlen($bytes)) {
            throw new EtkException('cbor: truncated');
        }
    }

    private static function item(string $bytes, int &$pos, int $depth)
    {
        if ($depth > 8) {
            throw new EtkException('cbor: nesting too deep');
        }
        self::need($bytes, $pos, 1);
        $b = ord($bytes[$pos++]);
        $major = $b >> 5;
        $info = $b & 0x1f;
        if ($info < 24) {
            $n = $info;
        } else {
            $sizes = [24 => 1, 25 => 2, 26 => 4, 27 => 8];
            if (!isset($sizes[$info])) {
                throw new EtkException('cbor: unsupported length encoding');
            }
            self::need($bytes, $pos, $sizes[$info]);
            $n = 0;
            for ($i = 0; $i < $sizes[$info]; $i++) {
                if ($n > (self::MAX_SAFE_INTEGER >> 8)) {
                    throw new EtkException('cbor: integer too large');
                }
                $n = $n * 256 + ord($bytes[$pos++]);
            }
            if ($n > self::MAX_SAFE_INTEGER) {
                throw new EtkException('cbor: integer too large');
            }
        }
        switch ($major) {
            case 0:
                return $n;
            case 1:
                return -1 - $n;
            case 2:
                self::need($bytes, $pos, $n);
                $v = new CborBytes((string) substr($bytes, $pos, $n));
                $pos += $n;
                return $v;
            case 3:
                self::need($bytes, $pos, $n);
                $v = (string) substr($bytes, $pos, $n);
                $pos += $n;
                if (!Text::isUtf8($v)) {
                    throw new EtkException('cbor: text is not valid UTF-8');
                }
                return $v;
            case 4:
                if ($n > strlen($bytes)) {
                    throw new EtkException('cbor: truncated');
                }
                $arr = [];
                for ($i = 0; $i < $n; $i++) {
                    $arr[] = self::item($bytes, $pos, $depth + 1);
                }
                return $arr;
            case 5:
                if ($n > strlen($bytes)) {
                    throw new EtkException('cbor: truncated');
                }
                $map = new CborMap();
                for ($i = 0; $i < $n; $i++) {
                    $k = self::item($bytes, $pos, $depth + 1);
                    if (!is_int($k) && !is_string($k)) {
                        throw new EtkException('cbor: unsupported map key');
                    }
                    if ($map->has($k)) {
                        throw new EtkException('cbor: duplicate map key');
                    }
                    $map->set($k, self::item($bytes, $pos, $depth + 1));
                }
                return $map;
            case 6:
                return new CborTag($n, self::item($bytes, $pos, $depth + 1));
            default:
                throw new EtkException('cbor: unsupported type');
        }
    }
}

/** UTF-8 helpers that need no extension. Lengths in ETK1 are counted in bytes. */
final class Text
{
    public static function isUtf8(string $s): bool
    {
        return preg_match('//u', $s) === 1;
    }

    /** Shortens text to at most $max UTF-8 bytes without cutting a character in half. */
    public static function truncate(string $s, int $max): string
    {
        if (strlen($s) <= $max) {
            return $s;
        }
        $cut = $max;
        // Step back while the first dropped byte is a continuation byte (10xxxxxx).
        while ($cut > 0 && (ord($s[$cut]) & 0xc0) === 0x80) {
            $cut--;
        }
        return (string) substr($s, 0, $cut);
    }
}

final class Uuid
{
    const PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/Di';

    public static function isValid($s): bool
    {
        return is_string($s) && preg_match(self::PATTERN, $s) === 1;
    }

    /** @return string 16 raw bytes */
    public static function toBytes(string $uuid): string
    {
        if (!self::isValid($uuid)) {
            throw new EtkException('invalid UUID: ' . $uuid);
        }
        return (string) hex2bin(str_replace('-', '', $uuid));
    }

    public static function fromBytes(string $bytes): string
    {
        if (strlen($bytes) !== 16) {
            throw new EtkException('UUID must be 16 bytes');
        }
        $h = bin2hex($bytes);
        return substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-' . substr($h, 12, 4) . '-' . substr($h, 16, 4) . '-' . substr($h, 20);
    }

    /** A random UUID (version 4). */
    public static function v4(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        return self::fromBytes($b);
    }

    /** A name-based UUID (version 5, SHA-1). */
    public static function v5(string $namespace, string $name): string
    {
        $h = substr(sha1(self::toBytes($namespace) . $name, true), 0, 16);
        $h[6] = chr((ord($h[6]) & 0x0f) | 0x50);
        $h[8] = chr((ord($h[8]) & 0x3f) | 0x80);
        return self::fromBytes($h);
    }

    /**
     * The event UUID is derived from the organizer's UUID and the organizer's own
     * event ID, so it can be computed without asking the verification service.
     */
    public static function eventId(string $organizerId, string $organizerEventId): string
    {
        return self::v5($organizerId, $organizerEventId);
    }
}

/**
 * Ed25519 keys. In text form a key is 32 bytes written as 43 characters of base64url.
 * The private key is the 32-byte seed; keep it secret.
 */
final class Keys
{
    /** @return array{privateKey: string, publicKey: string, kid: string} */
    public static function generate(): array
    {
        self::requireSodium();
        $seed = random_bytes(32);
        $pub = self::publicKeyBytes($seed);
        return [
            'privateKey' => self::toBase64Url($seed),
            'publicKey' => self::toBase64Url($pub),
            'kid' => bin2hex(self::kid($pub)),
        ];
    }

    /** The public key (base64url) that belongs to a private key (base64url). */
    public static function publicKey(string $privateKey): string
    {
        return self::toBase64Url(self::publicKeyBytes(self::seed($privateKey)));
    }

    /** Key ID: the first 4 bytes of SHA-256 over the raw public key. Returns 4 raw bytes. */
    public static function kid(string $publicKeyBytes): string
    {
        if (strlen($publicKeyBytes) !== 32) {
            throw new EtkException('Ed25519 public key must be 32 bytes');
        }
        return substr(hash('sha256', $publicKeyBytes, true), 0, 4);
    }

    /** Key ID as 8 hex characters, from a public key in base64url. */
    public static function kidOf(string $publicKey): string
    {
        return bin2hex(self::kid(self::fromBase64Url($publicKey)));
    }

    /** @return string the 32 raw bytes of a private key given in base64url */
    public static function seed(string $privateKey): string
    {
        $seed = self::fromBase64Url($privateKey);
        if (strlen($seed) !== 32) {
            throw new EtkException('Ed25519 private key must be 32 bytes (43 base64url characters)');
        }
        return $seed;
    }

    public static function publicKeyBytes(string $seed): string
    {
        self::requireSodium();
        if (strlen($seed) !== 32) {
            throw new EtkException('Ed25519 private seed must be 32 bytes');
        }
        return sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($seed));
    }

    /** @return string 64-byte signature */
    public static function sign(string $seed, string $data): string
    {
        self::requireSodium();
        $secret = sodium_crypto_sign_secretkey(sodium_crypto_sign_seed_keypair($seed));
        return sodium_crypto_sign_detached($data, $secret);
    }

    public static function verify(string $publicKeyBytes, string $signature, string $data): bool
    {
        self::requireSodium();
        if (strlen($publicKeyBytes) !== 32 || strlen($signature) !== 64) {
            return false;
        }
        try {
            return sodium_crypto_sign_verify_detached($signature, $data, $publicKeyBytes);
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function toBase64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    public static function fromBase64Url(string $text): string
    {
        $text = rtrim(trim($text), '=');
        if (preg_match('/^[A-Za-z0-9_-]*$/D', $text) !== 1) {
            throw new EtkException('not base64url text');
        }
        $bytes = base64_decode(strtr($text, '-_', '+/'), true);
        if ($bytes === false) {
            throw new EtkException('not base64url text');
        }
        return $bytes;
    }

    private static function requireSodium(): void
    {
        if (!function_exists('sodium_crypto_sign_detached')) {
            throw new EtkException('the PHP sodium extension is missing; enable it, or install paragonie/sodium_compat');
        }
    }
}

/** The signed text carried by the QR code. */
final class Token
{
    const PREFIX = 'ETK1:';
    const COSE_SIGN1_TAG = 18;
    const COSE_ALG_EDDSA = -8;
    const HDR_ALG = 1;
    const HDR_KID = 4;
    /** Field limits in UTF-8 bytes. */
    const LIMITS = ['organizerEventId' => 32, 'title' => 48, 'seating' => 32, 'category' => 16, 'holder' => 48];

    /**
     * Builds and signs a ticket. Returns the text to put in the QR code ("ETK1:…").
     *
     * @param array $payload ticketId, eventId (UUID strings), organizerEventId, title,
     *                       startsAt, validFrom, validUntil (Unix seconds, int),
     *                       and optionally seating, category, holder
     * @param string $seed   the private key as 32 raw bytes (see Keys::seed)
     */
    public static function sign(array $payload, string $seed): string
    {
        $kid = Keys::kid(Keys::publicKeyBytes($seed));
        $protected = Cbor::encode(new CborMap([self::HDR_ALG => self::COSE_ALG_EDDSA, self::HDR_KID => new CborBytes($kid)]));
        $payloadBytes = self::encodePayload($payload);
        $signature = Keys::sign($seed, self::sigStructure($protected, $payloadBytes));
        $envelope = new CborTag(self::COSE_SIGN1_TAG, [
            new CborBytes($protected),
            new CborMap(),
            new CborBytes($payloadBytes),
            new CborBytes($signature),
        ]);
        return self::PREFIX . Base45::encode(Cbor::encode($envelope));
    }

    /**
     * Parses a token WITHOUT checking its signature. Throws EtkException if malformed.
     *
     * @return array{payload: array, kid: string, signature: string, signedBytes: string}
     */
    public static function decode(string $token): array
    {
        if (strncmp($token, self::PREFIX, strlen(self::PREFIX)) !== 0) {
            throw new EtkException('not an ETK1 ticket');
        }
        $env = Cbor::decode(Base45::decode((string) substr($token, strlen(self::PREFIX))));
        if ($env instanceof CborTag) {
            if ($env->tag !== self::COSE_SIGN1_TAG) {
                throw new EtkException('unexpected CBOR tag');
            }
            $env = $env->value;
        }
        if (!is_array($env) || count($env) !== 4) {
            throw new EtkException('not a COSE_Sign1 structure');
        }
        list($prot, , $payloadBytes, $signature) = $env;
        if (!($prot instanceof CborBytes) || !($payloadBytes instanceof CborBytes) || !($signature instanceof CborBytes)) {
            throw new EtkException('malformed COSE_Sign1 structure');
        }
        $hdr = Cbor::decode($prot->bytes);
        if (!($hdr instanceof CborMap) || $hdr->get(self::HDR_ALG) !== self::COSE_ALG_EDDSA) {
            throw new EtkException('unsupported signature algorithm');
        }
        $kid = $hdr->get(self::HDR_KID);
        if (!($kid instanceof CborBytes) || strlen($kid->bytes) !== 4) {
            throw new EtkException('missing key ID');
        }
        return [
            'payload' => self::decodePayload($payloadBytes->bytes),
            'kid' => bin2hex($kid->bytes),
            'signature' => $signature->bytes,
            'signedBytes' => self::sigStructure($prot->bytes, $payloadBytes->bytes),
        ];
    }

    /**
     * Verifies format and signature. Does not check dates, event or cancellation.
     *
     * @param callable $resolveKey function (string $kidHex): ?string — the trusted
     *                             public key for that key ID, as base64url text or
     *                             32 raw bytes; null when the key is not trusted
     * @return array ['ok' => true, 'payload' => array, 'kid' => string]
     *            or ['ok' => false, 'reason' => 'format'|'unknown_key'|'bad_signature', 'detail' => ?string]
     */
    public static function verify(string $token, callable $resolveKey): array
    {
        try {
            $d = self::decode(trim($token));
        } catch (EtkException $e) {
            return ['ok' => false, 'reason' => 'format', 'detail' => $e->getMessage()];
        }
        $key = $resolveKey($d['kid']);
        if ($key === null || $key === '') {
            return ['ok' => false, 'reason' => 'unknown_key', 'detail' => null];
        }
        if (strlen($key) !== 32) {
            try {
                $key = Keys::fromBase64Url($key);
            } catch (EtkException $e) {
                return ['ok' => false, 'reason' => 'unknown_key', 'detail' => 'the trusted key is malformed'];
            }
        }
        if (!Keys::verify($key, $d['signature'], $d['signedBytes'])) {
            return ['ok' => false, 'reason' => 'bad_signature', 'detail' => null];
        }
        return ['ok' => true, 'payload' => $d['payload'], 'kid' => $d['kid']];
    }

    /** True when $now (Unix seconds) is inside the ticket's validity window, allowing for clock error. */
    public static function isWithinValidity(array $payload, int $now, int $toleranceSeconds = 300): bool
    {
        return $now >= $payload['validFrom'] - $toleranceSeconds && $now <= $payload['validUntil'] + $toleranceSeconds;
    }

    private static function sigStructure(string $protected, string $payloadBytes): string
    {
        return Cbor::encode(['Signature1', new CborBytes($protected), new CborBytes(''), new CborBytes($payloadBytes)]);
    }

    private static function checkText(string $name, $v, int $max): string
    {
        if (!is_string($v)) {
            throw new EtkException($name . ' must be text');
        }
        if (!Text::isUtf8($v)) {
            throw new EtkException($name . ' is not valid UTF-8');
        }
        if (strlen($v) > $max) {
            throw new EtkException($name . ' is longer than ' . $max . ' bytes');
        }
        return $v;
    }

    private static function checkTime(string $name, $v): int
    {
        if (!is_int($v) || $v < 0 || $v > Cbor::MAX_SAFE_INTEGER) {
            throw new EtkException($name . ' must be Unix seconds');
        }
        return $v;
    }

    private static function field(array $p, string $name)
    {
        return array_key_exists($name, $p) ? $p[$name] : null;
    }

    private static function encodePayload(array $p): string
    {
        foreach (['ticketId', 'eventId'] as $id) {
            if (!is_string(self::field($p, $id))) {
                throw new EtkException($id . ' must be a UUID');
            }
        }
        $m = new CborMap();
        $m->set(1, new CborBytes(Uuid::toBytes($p['ticketId'])));
        $m->set(2, new CborBytes(Uuid::toBytes($p['eventId'])));
        $m->set(3, self::checkText('organizerEventId', self::field($p, 'organizerEventId'), self::LIMITS['organizerEventId']));
        $m->set(4, Text::truncate(self::checkText('title', self::field($p, 'title'), 1024), self::LIMITS['title']));
        $m->set(5, self::checkTime('startsAt', self::field($p, 'startsAt')));
        $m->set(6, self::checkTime('validFrom', self::field($p, 'validFrom')));
        $m->set(7, self::checkTime('validUntil', self::field($p, 'validUntil')));
        if ($p['validUntil'] < $p['validFrom']) {
            throw new EtkException('validUntil is before validFrom');
        }
        $seating = self::field($p, 'seating');
        if ($seating !== null && $seating !== '') {
            $m->set(8, self::checkText('seating', $seating, self::LIMITS['seating']));
        }
        $category = self::field($p, 'category');
        if ($category !== null && $category !== '') {
            $m->set(9, self::checkText('category', $category, self::LIMITS['category']));
        }
        $holder = self::field($p, 'holder');
        if ($holder !== null && $holder !== '') {
            $m->set(10, Text::truncate(self::checkText('holder', $holder, 1024), self::LIMITS['holder']));
        }
        return Cbor::encode($m);
    }

    private static function decodePayload(string $bytes): array
    {
        $m = Cbor::decode($bytes);
        if (!($m instanceof CborMap)) {
            throw new EtkException('payload is not a map');
        }
        $id = function (int $k) use ($m): string {
            $v = $m->get($k);
            if (!($v instanceof CborBytes) || strlen($v->bytes) !== 16) {
                throw new EtkException('field ' . $k . ' must be a 16-byte ID');
            }
            return Uuid::fromBytes($v->bytes);
        };
        $p = [
            'ticketId' => $id(1),
            'eventId' => $id(2),
            'organizerEventId' => self::checkText('organizerEventId', $m->get(3), self::LIMITS['organizerEventId']),
            'title' => self::checkText('title', $m->get(4), self::LIMITS['title']),
            'startsAt' => self::checkTime('startsAt', $m->get(5)),
            'validFrom' => self::checkTime('validFrom', $m->get(6)),
            'validUntil' => self::checkTime('validUntil', $m->get(7)),
        ];
        if ($m->has(8)) {
            $p['seating'] = self::checkText('seating', $m->get(8), self::LIMITS['seating']);
        }
        if ($m->has(9)) {
            $p['category'] = self::checkText('category', $m->get(9), self::LIMITS['category']);
        }
        if ($m->has(10)) {
            $p['holder'] = self::checkText('holder', $m->get(10), self::LIMITS['holder']);
        }
        return $p;
    }
}

/**
 * Issues tickets on the organizer's own system, without calling the verification
 * service. The matching public key must be registered with the service once, so
 * that scanners trust tickets signed here.
 */
final class TicketIssuer
{
    const HOURS_6 = 21600;

    private $organizerId;
    private $seed;

    /**
     * @param string $organizerId your organizer UUID, assigned by the verification service
     * @param string $privateKey  your private key, 43 characters of base64url
     */
    public function __construct(string $organizerId, string $privateKey)
    {
        if (!Uuid::isValid($organizerId)) {
            throw new EtkException('organizerId must be a UUID');
        }
        $this->organizerId = $organizerId;
        $this->seed = Keys::seed($privateKey);
        Keys::publicKeyBytes($this->seed); // fails now, not at the first sale, if sodium is missing
    }

    /** The public key (base64url) to register with the verification service. */
    public function publicKey(): string
    {
        return Keys::toBase64Url(Keys::publicKeyBytes($this->seed));
    }

    /** Key ID (8 hex characters) of the key this issuer signs with. */
    public function kid(): string
    {
        return bin2hex(Keys::kid(Keys::publicKeyBytes($this->seed)));
    }

    /** The event UUID for one of your event identifiers. Needed to cancel tickets. */
    public function eventId(string $organizerEventId): string
    {
        return Uuid::eventId($this->organizerId, $organizerEventId);
    }

    /**
     * Signs one ticket.
     *
     * @param array $event   organizerEventId (your own event identifier), title,
     *                       startsAt, endsAt; optionally validFrom, validUntil.
     *                       Times are DateTimeInterface objects or Unix seconds (int).
     *                       Entry is allowed from 6 hours before the start until
     *                       6 hours after the end unless validFrom/validUntil say otherwise.
     * @param array $options optional: seating, category, holder, ticketId
     * @return array{ticketId: string, eventId: string, token: string}
     */
    public function issue(array $event, array $options = []): array
    {
        self::onlyKeys('event', $event, ['organizerEventId', 'title', 'startsAt', 'endsAt', 'validFrom', 'validUntil']);
        self::onlyKeys('options', $options, ['seating', 'category', 'holder', 'ticketId']);
        foreach (['organizerEventId', 'title', 'startsAt'] as $required) {
            if (!isset($event[$required])) {
                throw new EtkException('event.' . $required . ' is required');
            }
        }
        if (!is_string($event['organizerEventId'])) {
            throw new EtkException('event.organizerEventId must be text');
        }
        $startsAt = self::seconds('startsAt', $event['startsAt']);
        if (isset($event['validUntil'])) {
            $validUntil = self::seconds('validUntil', $event['validUntil']);
        } elseif (isset($event['endsAt'])) {
            $validUntil = self::seconds('endsAt', $event['endsAt']) + self::HOURS_6;
        } else {
            throw new EtkException('event.endsAt is required');
        }
        $validFrom = isset($event['validFrom']) ? self::seconds('validFrom', $event['validFrom']) : max(0, $startsAt - self::HOURS_6);

        $payload = [
            'ticketId' => isset($options['ticketId']) ? strtolower((string) $options['ticketId']) : Uuid::v4(),
            'eventId' => $this->eventId($event['organizerEventId']),
            'organizerEventId' => $event['organizerEventId'],
            'title' => $event['title'],
            'startsAt' => $startsAt,
            'validFrom' => $validFrom,
            'validUntil' => $validUntil,
            'seating' => isset($options['seating']) ? $options['seating'] : null,
            'category' => isset($options['category']) ? $options['category'] : null,
            'holder' => isset($options['holder']) ? $options['holder'] : null,
        ];
        return [
            'ticketId' => $payload['ticketId'],
            'eventId' => $payload['eventId'],
            'token' => Token::sign($payload, $this->seed),
        ];
    }

    private static function seconds(string $name, $v): int
    {
        if ($v instanceof \DateTimeInterface) {
            return $v->getTimestamp();
        }
        if (is_int($v)) {
            return $v;
        }
        throw new EtkException($name . ' must be a DateTimeInterface or Unix seconds (int)');
    }

    private static function onlyKeys(string $what, array $given, array $allowed): void
    {
        $unknown = array_diff(array_keys($given), $allowed);
        if ($unknown) {
            throw new EtkException('unknown ' . $what . ' field: ' . implode(', ', $unknown));
        }
    }
}
