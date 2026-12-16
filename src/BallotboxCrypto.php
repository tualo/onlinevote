<?php

namespace Tualo\Office\OnlineVote;

use RuntimeException;
use Tualo\Office\Basic\TualoApplication as App;

final class BallotboxCrypto
{
    public const RSA = 'rsa-oaep';
    public const PQC = 'ml-kem-768';
    private const PREFIX = 'ONLINEVOTE-ML-KEM-768-V1:';
    private const CONTEXT = 'onlinevote/ballotbox/v1/ML-KEM-768/HKDF-SHA256/AES-256-GCM';
    private const SPKI = '308204b2300b0609608648016503040402038204a100';
    private const PKCS8 = '3054020100300b060960864801650304040204428040';

    public static function configuredAlgorithm(): string
    {
        return self::validateAlgorithm(App::configuration('onlinevote', 'ballotboxAlgorithm', self::RSA));
    }

    public static function validateAlgorithm(mixed $algorithm): string
    {
        if ($algorithm !== self::RSA && $algorithm !== self::PQC) {
            throw new RuntimeException('Ungültiger Wert für onlinevote.ballotboxAlgorithm.');
        }
        return $algorithm;
    }

    public static function keyAlgorithm(string $key): string
    {
        if (str_starts_with($key, self::PREFIX)) {
            return self::PQC;
        }
        if (str_starts_with($key, 'ONLINEVOTE-')) {
            throw new RuntimeException('Unbekanntes Onlinevote-Schlüsselformat.');
        }
        return self::RSA;
    }

    public static function assertCompatible(array $keys, ?string $algorithm = null): void
    {
        foreach ($keys as $row) {
            $algorithm ??= self::keyAlgorithm($row['publickey']);
            if ($algorithm !== self::keyAlgorithm($row['publickey'])) {
                throw new RuntimeException('RSA- und PQC-Urnen dürfen innerhalb einer Wahl nicht gemischt werden.');
            }
        }
    }

    public static function publicFingerprint(string $key, string $binary): string
    {
        $der = self::keyDer($key, self::SPKI, 1184);
        self::encapsulate($binary, $der);
        return self::fingerprint($der);
    }

    public static function privateFingerprint(string $key, string $binary): string
    {
        $der = self::keyDer($key, self::PKCS8, 64);
        return self::fingerprint(self::publicFromPrivate($der, $binary));
    }

    public static function checkPqcRuntime(string $binary): void
    {
        if (!function_exists('openssl_get_cipher_methods') || !in_array('aes-256-gcm', openssl_get_cipher_methods(), true)) {
            throw new RuntimeException('Die PHP-OpenSSL-Erweiterung muss AES-256-GCM unterstützen.');
        }

        $der = hex2bin(self::PKCS8) . random_bytes(64);
        $privateKey = self::PREFIX . base64_encode($der);
        $publicKey = self::PREFIX . base64_encode(self::publicFromPrivate($der, $binary));
        $sample = '{"pqc":"self-test"}';
        $encrypted = self::encrypt($publicKey, $sample, $binary);
        if (self::decrypt($privateKey, $encrypted, $binary) !== $sample) {
            throw new RuntimeException('Der PQC-Teststimmzettel konnte nicht unverändert entschlüsselt werden.');
        }
    }

    private static function publicFromPrivate(string $der, string $binary): string
    {
        $public = self::run($binary, ['pkey', '-inform', 'DER', '-pubout', '-outform', 'DER'], $der);
        if (strlen($public) !== 1206 || !str_starts_with($public, hex2bin(self::SPKI))) {
            throw new RuntimeException('Ungültiger öffentlicher ML-KEM-768-Schlüssel.');
        }
        return $public;
    }

    public static function opensslBinary(): string
    {
        $binary = App::configuration('onlinevote', 'ballotboxOpenSsl', '/usr/bin/openssl');
        if (!is_string($binary)) {
            throw new RuntimeException('Ungültiger Wert für onlinevote.ballotboxOpenSsl.');
        }
        return $binary;
    }

    public static function encrypt(string $publicKey, string $ballot, string $binary): string
    {
        if (strlen(self::PREFIX) + 4 * (int) ceil((1116 + strlen($ballot)) / 3) > 65535) {
            throw new RuntimeException('Der verschlüsselte PQC-Stimmzettel ist zu groß.');
        }
        $der = self::keyDer($publicKey, self::SPKI, 1184);
        [$capsule, $secret] = self::encapsulate($binary, $der);
        $nonce = random_bytes(12);
        $ciphertext = openssl_encrypt($ballot, 'aes-256-gcm', self::deriveKey($secret), OPENSSL_RAW_DATA, $nonce, $tag, self::CONTEXT, 16);
        if ($ciphertext === false) {
            throw new RuntimeException('Der Stimmzettel konnte nicht mit AES-GCM verschlüsselt werden.');
        }
        return self::PREFIX . base64_encode($capsule . $nonce . $tag . $ciphertext);
    }

    public static function decrypt(string $privateKey, string $envelope, string $binary): string
    {
        $der = self::keyDer($privateKey, self::PKCS8, 64);
        $bytes = self::decode($envelope);
        if (strlen($bytes) < 1116) {
            throw new RuntimeException('Ungültiger verschlüsselter PQC-Stimmzettel.');
        }
        $secret = self::run(
            $binary,
            ['pkeyutl', '-decap', '-keyform', 'DER', '-inkey', '/dev/fd/3'],
            substr($bytes, 0, 1088),
            $der
        );
        $ballot = openssl_decrypt(
            substr($bytes, 1116),
            'aes-256-gcm',
            self::deriveKey($secret),
            OPENSSL_RAW_DATA,
            substr($bytes, 1088, 12),
            substr($bytes, 1100, 16),
            self::CONTEXT
        );
        if ($ballot === false) {
            throw new RuntimeException('Die Authentifizierung des PQC-Stimmzettels ist fehlgeschlagen.');
        }
        return $ballot;
    }

    private static function fingerprint(string $publicDer): string
    {
        // 192 bits in lowercase hex fit the existing case-insensitive VARCHAR(50) key.
        return substr(hash('sha256', $publicDer), 0, 48);
    }

    private static function keyDer(string $key, string $header, int $payloadLength): string
    {
        $der = self::decode($key);
        $prefix = hex2bin($header);
        if (strlen($der) !== strlen($prefix) + $payloadLength || !str_starts_with($der, $prefix)) {
            throw new RuntimeException('Ungültiges ML-KEM-768-Schlüsselformat.');
        }
        return $der;
    }

    private static function decode(string $value): string
    {
        if (!str_starts_with($value, self::PREFIX)) {
            throw new RuntimeException('Unbekanntes oder unpassendes PQC-Datenformat.');
        }
        $encoded = substr($value, strlen(self::PREFIX));
        $decoded = base64_decode($encoded, true);
        if ($decoded === false || $decoded === '' || base64_encode($decoded) !== $encoded) {
            throw new RuntimeException('Ungültige PQC-Daten.');
        }
        return $decoded;
    }

    private static function deriveKey(string $secret): string
    {
        if (strlen($secret) !== 32) {
            throw new RuntimeException('Ungültiges ML-KEM-768-Geheimnis.');
        }
        return hash_hkdf('sha256', $secret, 32, self::CONTEXT);
    }

    private static function encapsulate(string $binary, string $der): array
    {
        $secret = '';
        $capsule = self::run(
            $binary,
            ['pkeyutl', '-encap', '-pubin', '-keyform', 'DER', '-inkey', '/dev/stdin', '-secret', '/dev/fd/3'],
            $der,
            output: $secret
        );
        if (strlen($capsule) !== 1088 || strlen($secret) !== 32) {
            throw new RuntimeException('Ungültiges Ergebnis der ML-KEM-768-Kapselung.');
        }
        return [$capsule, $secret];
    }

    private static function run(string $binary, array $args, string $input, ?string $key = null, ?string &$output = null): string
    {
        if (!function_exists('proc_open') || !str_starts_with($binary, '/') || !is_executable($binary)) {
            throw new RuntimeException('PQC benötigt proc_open und einen ausführbaren absoluten OpenSSL-Pfad.');
        }
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w'], 3 => ['pipe', $key === null ? 'w' : 'r']];
        $process = proc_open([$binary, ...$args, '-passin', 'pass:'], $descriptors, $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('OpenSSL konnte nicht gestartet werden.');
        }
        $written = fwrite($pipes[0], $input);
        fclose($pipes[0]);
        if ($key !== null) {
            $keyWritten = fwrite($pipes[3], $key);
            fclose($pipes[3]);
        }
        $result = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        if ($key === null) {
            $output = stream_get_contents($pipes[3]);
            fclose($pipes[3]);
        }
        $status = proc_close($process);
        if (
            $status !== 0 || $result === false || $written !== strlen($input)
            || ($key !== null && $keyWritten !== strlen($key)) || $output === false
        ) {
            throw new RuntimeException('OpenSSL konnte die ML-KEM-768-Operation nicht ausführen (Status ' . $status . ').');
        }
        return $result;
    }
}
