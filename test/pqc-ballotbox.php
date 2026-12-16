<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli-server'
    || ($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1'
    || !preg_match('/\A127\.0\.0\.1:\d+\z/', $_SERVER['HTTP_HOST'] ?? '')
) {
    http_response_code(403);
    exit('Loopback test only.');
}
if (parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) !== '/pqc-ballotbox.php') {
    http_response_code(404);
    exit('Not found.');
}
header('Cache-Control: no-store');

const SUITE = 'onlinevote/prototype/v1/ML-KEM-768/HKDF-SHA256/AES-256-GCM';

function decodeField(mixed $value, ?int $length = null): string
{
    $decoded = is_string($value) ? base64_decode($value, true) : false;
    if ($decoded === false || $decoded === '' || ($length !== null && strlen($decoded) !== $length)) {
        throw new InvalidArgumentException('Invalid encoded field.');
    }
    return $decoded;
}

function runKem(string $key, ?string $encapsulation, ?string &$output = null): string
{
    $openssl = getenv('PQC_OPENSSL');
    if ($openssl === false || !str_starts_with($openssl, '/') || !is_executable($openssl)) {
        throw new RuntimeException('Set PQC_OPENSSL to the absolute path of OpenSSL 3.5 or later.');
    }

    $paths = [];
    try {
        foreach (['key', 'capsule'] as $name) {
            $path = tempnam(sys_get_temp_dir(), 'onlinevote-pqc-');
            if ($path === false) {
                throw new RuntimeException('Could not create a temporary test file.');
            }
            $paths[$name] = $path;
        }
        if (file_put_contents($paths['key'], $key) !== strlen($key)) {
            throw new RuntimeException('Could not write the disposable test key.');
        }

        $command = [$openssl, 'pkeyutl', '-keyform', 'DER', '-inkey', $paths['key'], '-passin', 'pass:'];
        if ($encapsulation === null) {
            array_push($command, '-encap', '-pubin', '-out', $paths['capsule'], '-secret', '/dev/stdout');
        } else {
            if (file_put_contents($paths['capsule'], $encapsulation) !== strlen($encapsulation)) {
                throw new RuntimeException('Could not write the encapsulation.');
            }
            array_push($command, '-decap', '-in', $paths['capsule']);
        }
        $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('Could not start OpenSSL.');
        }
        $secret = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        if (proc_close($process) !== 0 || !is_string($secret) || strlen($secret) !== 32) {
            throw new RuntimeException('OpenSSL KEM failed: ' . trim((string) $error));
        }
        if ($encapsulation === null) {
            $capsule = file_get_contents($paths['capsule']);
            if ($capsule === false || strlen($capsule) !== 1088) {
                throw new RuntimeException('Expected an ML-KEM-768 encapsulation.');
            }
            $output = $capsule;
        }
        return $secret;
    } finally {
        foreach ($paths as $path) {
            unlink($path);
        }
    }
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    header('Content-Type: application/json');

    try {
        if (($_SERVER['CONTENT_TYPE'] ?? '') !== 'application/json') {
            throw new InvalidArgumentException('Expected application/json.');
        }
        $body = file_get_contents('php://input', false, null, 0, 16385);
        if ($body === false || strlen($body) > 16384) {
            throw new InvalidArgumentException('Invalid request size.');
        }
        $request = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        $action = $request['action'] ?? null;

        if ($action === 'encrypt' && is_string($request['ballot'] ?? null)) {
            $secret = runKem(decodeField($request['publicKey'] ?? null, 1206), null, $encapsulation);
            $nonce = random_bytes(12);
            $key = hash_hkdf('sha256', $secret, 32, SUITE);
            $ciphertext = openssl_encrypt($request['ballot'], 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag, SUITE, 16);
            if ($ciphertext === false) {
                throw new RuntimeException('AES-GCM encryption failed.');
            }
            $response = ['suite' => SUITE] + array_map('base64_encode', compact('encapsulation', 'nonce', 'ciphertext', 'tag'));
        } elseif ($action === 'decrypt' && ($request['suite'] ?? null) === SUITE) {
            $secret = runKem(decodeField($request['privateKey'] ?? null), decodeField($request['encapsulation'] ?? null, 1088));
            $key = hash_hkdf('sha256', $secret, 32, SUITE);
            $ballot = openssl_decrypt(
                decodeField($request['ciphertext'] ?? null),
                'aes-256-gcm',
                $key,
                OPENSSL_RAW_DATA,
                decodeField($request['nonce'] ?? null, 12),
                decodeField($request['tag'] ?? null, 16),
                SUITE
            );
            if ($ballot === false) {
                http_response_code(422);
                $response = ['error' => 'Ballot authentication failed.'];
            } else {
                $response = ['ballot' => $ballot];
            }
        } else {
            throw new InvalidArgumentException('Invalid action or cryptographic suite.');
        }
    } catch (InvalidArgumentException | JsonException $e) {
        http_response_code(400);
        $response = ['error' => $e->getMessage()];
    } catch (RuntimeException $e) {
        http_response_code(500);
        $response = ['error' => $e->getMessage()];
    }
    echo json_encode($response, JSON_THROW_ON_ERROR);
    exit;
}
?>
<!doctype html>
<html lang="en">
<meta charset="utf-8">
<title>Onlinevote PQC interoperability test</title>
<pre id="result">RUNNING</pre>
<script type="module">
const result = document.getElementById('result');
const algorithm = 'ML-KEM-768';
const encode = bytes => btoa(String.fromCharCode(...new Uint8Array(bytes)));
const decode = value => Uint8Array.from(atob(value), char => char.charCodeAt(0));
function altered(value) {
    const bytes = decode(value);
    bytes[0] ^= 1;
    return encode(bytes);
}

async function request(fields, expectedStatus = 200) {
    const response = await fetch(location.pathname, {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify(fields)
    });
    const json = await response.json();
    if (response.status !== expectedStatus) {
        throw new Error(`Expected HTTP ${expectedStatus}, got ${response.status}: ${json.error ?? 'no error'}`);
    }
    return json;
}

try {
    if (!window.isSecureContext || !window.crypto?.subtle) {
        throw new Error('Web Crypto requires a secure context.');
    }
    const crypto = window.crypto.subtle;
    const usages = ['encapsulateBits', 'decapsulateBits'];
    const pair = await crypto.generateKey(algorithm, true, usages);
    const publicKey = encode(await crypto.exportKey('spki', pair.publicKey));
    const privateKey = encode(await crypto.exportKey('pkcs8', pair.privateKey));
    const ballot = JSON.stringify({choices: [1, 4], text: 'M\u00fcller '.repeat(256)});
    const envelope = await request({action: 'encrypt', publicKey, ballot});
    const upload = {action: 'decrypt', privateKey, ...envelope};

    if ((await request(upload)).ballot !== ballot) {
        throw new Error('Decrypted ballot did not match.');
    }
    await request({...upload, ciphertext: altered(envelope.ciphertext)}, 422);
    await request({...upload, encapsulation: altered(envelope.encapsulation)}, 422);
    const otherPair = await crypto.generateKey(algorithm, true, usages);
    await request({...upload, privateKey: encode(await crypto.exportKey('pkcs8', otherPair.privateKey))}, 422);
    await request({...upload, suite: 'unknown'}, 400);
    result.textContent = 'PASS: ballot roundtrip, tampering, wrong key and unknown suite';
} catch (error) {
    result.textContent = `FAIL: ${error.message}`;
}
</script>
