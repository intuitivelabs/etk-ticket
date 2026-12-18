<?php
// Runs the shared conformance vectors and a few unit checks. No test framework needed:
//   php php/test/run.php
declare(strict_types=1);

require __DIR__ . '/../src/EtkTicket.php';

use Etk\Base45;
use Etk\EtkException;
use Etk\Keys;
use Etk\Text;
use Etk\TicketIssuer;
use Etk\Token;
use Etk\Uuid;

$failed = 0;
$passed = 0;
$check = function (string $name, bool $ok) use (&$failed, &$passed): void {
    if ($ok) {
        $passed++;
    } else {
        $failed++;
        echo "FAIL  $name\n";
    }
};
$throws = function (callable $f): bool {
    try {
        $f();
    } catch (EtkException $e) {
        return true;
    }
    return false;
};

// --- shared conformance vectors -------------------------------------------------
$vectors = json_decode((string) file_get_contents(__DIR__ . '/../../test-vectors/vectors.json'), true);
$seed = Keys::seed($vectors['privateKey']);
$check('vector key: public key', Keys::publicKey($vectors['privateKey']) === $vectors['publicKey']);
$check('vector key: kid', Keys::kidOf($vectors['publicKey']) === $vectors['kid']);

$resolve = function (string $kid) use ($vectors): ?string {
    return $kid === $vectors['kid'] ? $vectors['publicKey'] : null;
};
foreach ($vectors['cases'] as $case) {
    $r = Token::verify($case['token'], $resolve);
    $check("verify: {$case['name']}", $r['ok'] === $case['valid']);
    if (!$case['valid']) {
        continue;
    }
    $expected = array_filter($case['payload'], function ($v) {
        return $v !== null;
    });
    ksort($expected);
    $got = $r['ok'] ? $r['payload'] : [];
    ksort($got);
    $check("fields: {$case['name']}", $got === $expected);
    $check("sign: {$case['name']}", Token::sign($case['payload'], $seed) === $case['token']);
}

// --- Base45 (RFC 9285 examples) -------------------------------------------------
$check('base45 AB', Base45::encode('AB') === 'BB8');
$check('base45 Hello!!', Base45::encode('Hello!!') === '%69 VD92EX0');
$check('base45 base-45', Base45::encode('base-45') === 'UJCLQE7W581');
$check('base45 decode', Base45::decode('QED8WEX0') === 'ietf!');
$check('base45 rejects bad text', $throws(function () {
    Base45::decode('GGW');
}));

// --- UUID ------------------------------------------------------------------------
$check('uuid v5 (RFC 4122 DNS example)', Uuid::v5('6ba7b810-9dad-11d1-80b4-00c04fd430c8', 'www.example.com') === '2ed6657d-e927-568b-95e1-2665a8aea6a2');
$check('uuid v4 shape', preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', Uuid::v4()) === 1);

// --- text ------------------------------------------------------------------------
$check('truncate keeps whole characters', Text::truncate(str_repeat('ž', 30), 47) === str_repeat('ž', 23));
$check('truncate leaves short text', Text::truncate('Gala', 48) === 'Gala');

// --- issuer ----------------------------------------------------------------------
$keys = Keys::generate();
$issuer = new TicketIssuer('7d9c2b1a-3e4f-4a5b-8c6d-9e0f1a2b3c4d', $keys['privateKey']);
$event = [
    'organizerEventId' => '279901',
    'title' => 'Galavečer jachtingu',
    'startsAt' => new DateTimeImmutable('2027-01-30 19:00', new DateTimeZone('Europe/Prague')),
    'endsAt' => new DateTimeImmutable('2027-01-30 23:59', new DateTimeZone('Europe/Prague')),
];
$t = $issuer->issue($event, ['holder' => 'Jana Nováková', 'category' => 'VIP']);
$r = Token::verify($t['token'], function () use ($keys) {
    return $keys['publicKey'];
});
$check('issuer: ticket verifies', $r['ok'] === true);
$check('issuer: kid', $r['ok'] && $r['kid'] === $keys['kid'] && $issuer->kid() === $keys['kid']);
$check('issuer: event id', $t['eventId'] === Uuid::v5('7d9c2b1a-3e4f-4a5b-8c6d-9e0f1a2b3c4d', '279901'));
$check('issuer: default window', $r['ok'] && $r['payload']['validFrom'] === $r['payload']['startsAt'] - 21600
    && $r['payload']['validUntil'] === $event['endsAt']->getTimestamp() + 21600);
$check('issuer: holder and category', $r['ok'] && $r['payload']['holder'] === 'Jana Nováková' && $r['payload']['category'] === 'VIP' && !isset($r['payload']['seating']));
$again = $issuer->issue($event, ['ticketId' => $t['ticketId'], 'holder' => 'Jana Nováková', 'category' => 'VIP']);
$check('issuer: same ticket ID gives the same token', $again['token'] === $t['token']);
$check('issuer: a new ticket gets a new ID', $issuer->issue($event)['ticketId'] !== $t['ticketId']);
$check('issuer: over-long category is refused', $throws(function () use ($issuer, $event) {
    $issuer->issue($event, ['category' => str_repeat('x', 17)]);
}));
$check('issuer: text that is not UTF-8 is refused', $throws(function () use ($issuer, $event) {
    $issuer->issue($event, ['holder' => "Nov\xe1kov\xe1"]);
}));
$check('issuer: misspelt field is refused', $throws(function () use ($issuer, $event) {
    $issuer->issue($event, ['holderName' => 'x']);
}));
$check('issuer: bad private key is refused', $throws(function () {
    new TicketIssuer('7d9c2b1a-3e4f-4a5b-8c6d-9e0f1a2b3c4d', 'abc');
}));
$other = Keys::generate();
$r2 = Token::verify($t['token'], function () use ($other) {
    return $other['publicKey'];
});
$check('verify: wrong key is a bad signature', $r2['ok'] === false && $r2['reason'] === 'bad_signature');

echo "PHP " . PHP_VERSION . ": $passed passed, $failed failed\n";
exit($failed ? 1 : 0);
