<?php
// Command-line helper:
//   php etk.php keygen
//   php etk.php sign <ticket.json>            (private key in the ETK_PRIVATE_KEY environment variable)
//   php etk.php decode <token> [--public-key <key>]
declare(strict_types=1);

require __DIR__ . '/../src/EtkTicket.php';

use Etk\Keys;
use Etk\TicketIssuer;
use Etk\Token;

$args = array_slice($argv, 1);
$cmd = array_shift($args);
$flag = function (string $name) use ($args): ?string {
    $i = array_search('--' . $name, $args, true);
    return $i !== false && isset($args[$i + 1]) ? $args[$i + 1] : null;
};
$json = function ($v): string {
    return json_encode($v, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
};

try {
    if ($cmd === 'keygen') {
        echo $json(Keys::generate());
        fwrite(STDERR, "\nKeep privateKey secret. Register publicKey with the verification service.\n");
    } elseif ($cmd === 'sign' && isset($args[0])) {
        // ticket.json: { organizerId, event: { organizerEventId, title, startsAt, endsAt }, seating?, category?, holder?, ticketId? }
        $key = getenv('ETK_PRIVATE_KEY');
        if (!$key) {
            throw new Etk\EtkException('set ETK_PRIVATE_KEY to your private key');
        }
        $spec = json_decode((string) file_get_contents($args[0]), true);
        if (!is_array($spec) || !isset($spec['organizerId'], $spec['event'])) {
            throw new Etk\EtkException('ticket file must hold organizerId and event');
        }
        $event = $spec['event'];
        foreach (['startsAt', 'endsAt', 'validFrom', 'validUntil'] as $t) {
            if (isset($event[$t])) {
                $event[$t] = new DateTimeImmutable($event[$t]);
            }
        }
        $options = [];
        foreach (['seating', 'category', 'holder', 'ticketId'] as $o) {
            if (isset($spec[$o])) {
                $options[$o] = $spec[$o];
            }
        }
        echo $json((new TicketIssuer($spec['organizerId'], $key))->issue($event, $options));
    } elseif ($cmd === 'decode' && isset($args[0])) {
        $d = Token::decode($args[0]);
        $signature = 'not checked (pass --public-key)';
        $pub = $flag('public-key');
        if ($pub !== null) {
            $r = Token::verify($args[0], function () use ($pub) {
                return $pub;
            });
            $signature = $r['ok'] ? 'valid' : 'INVALID';
        }
        echo $json(['kid' => $d['kid'], 'signature' => $signature, 'payload' => $d['payload']]);
    } else {
        fwrite(STDERR, "usage: php etk.php keygen | sign <ticket.json> | decode <token> [--public-key <key>]\n");
        exit(2);
    }
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
