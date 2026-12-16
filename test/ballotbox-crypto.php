<?php

use Tualo\Office\OnlineVote\BallotboxCrypto as Crypto;

require dirname(__DIR__) . '/src/BallotboxCrypto.php';

function expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function rejected(Closure $operation, string $message): void
{
    try {
        $operation();
    } catch (RuntimeException $error) {
        expect(str_contains($error->getMessage(), $message), $error->getMessage());
        return;
    }
    throw new RuntimeException('Expected rejection: ' . $message);
}

$binary = $argv[1] ?? '/usr/bin/openssl';
[$keys, $other] = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
$rsa = ['publickey' => '-----BEGIN PUBLIC KEY-----'];
$pqc = ['publickey' => $keys['publicKey']];
Crypto::assertCompatible([$rsa], Crypto::RSA);
Crypto::assertCompatible([$pqc], Crypto::PQC);
rejected(fn () => Crypto::assertCompatible([$rsa], Crypto::PQC), 'nicht gemischt');
rejected(fn () => Crypto::assertCompatible([$pqc], Crypto::RSA), 'nicht gemischt');
rejected(fn () => Crypto::assertCompatible([$pqc, $rsa]), 'nicht gemischt');
rejected(fn () => Crypto::validateAlgorithm('unknown'), 'ballotboxAlgorithm');

$fingerprint = Crypto::publicFingerprint($keys['publicKey'], $binary);
expect(strlen($fingerprint) <= 50, 'Fingerprint does not fit the keyname column.');
expect($fingerprint === Crypto::privateFingerprint($keys['privateKey'], $binary), 'Key fingerprints do not match.');
expect($fingerprint !== Crypto::privateFingerprint($other['privateKey'], $binary), 'Different keys have the same fingerprint.');
$ballot = json_encode(['choices' => [1, 4], 'notes' => str_repeat('Müller ', 128)], JSON_THROW_ON_ERROR);
$encrypted = Crypto::encrypt($keys['publicKey'], $ballot, $binary);
expect(Crypto::decrypt($keys['privateKey'], $encrypted, $binary) === $ballot, 'Decrypted ballot did not match.');
rejected(fn () => Crypto::decrypt($other['privateKey'], $encrypted, $binary), 'Authentifizierung');
[$version, $encoded] = explode(':', $encrypted, 2);
$bytes = base64_decode($encoded, true);
foreach ([0, 1100, 1116] as $offset) {
    $altered = $bytes;
    $altered[$offset] = chr(ord($altered[$offset]) ^ 1);
    $tampered = $version . ':' . base64_encode($altered);
    rejected(fn () => Crypto::decrypt($keys['privateKey'], $tampered, $binary), 'Authentifizierung');
}
rejected(fn () => Crypto::decrypt($keys['privateKey'], 'ONLINEVOTE-V2:' . $encoded, $binary), 'Datenformat');
echo "PASS: ballotbox configuration, format, key matching and PQC roundtrip\n";
