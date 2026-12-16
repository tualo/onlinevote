function pem(bytes, label) {
    const body = btoa(String.fromCharCode(...new Uint8Array(bytes))).match(/.{1,64}/g).join('\n');
    return `-----BEGIN ${label}-----\n${body}\n-----END ${label}-----`;
}

async function generateKeys(algorithm) {
    if (!window.isSecureContext || !window.crypto?.subtle) {
        throw new Error('Die Schlüsselerzeugung erfordert einen sicheren Browser-Kontext (HTTPS).');
    }
    if (algorithm === 'ml-kem-768') {
        const { generatePqcKeys } = await import('./ballotbox-pqc.js');
        return generatePqcKeys();
    }
    if (algorithm !== 'rsa-oaep') {
        throw new Error('Unbekanntes Verschlüsselungsverfahren.');
    }
    const subtle = window.crypto.subtle;
    const pair = await subtle.generateKey({
        name: 'RSA-OAEP',
        modulusLength: 4096,
        publicExponent: new Uint8Array([1, 0, 1]),
        hash: 'SHA-256'
    }, true, ['encrypt', 'decrypt']);
    return {
        publicKey: pem(await subtle.exportKey('spki', pair.publicKey), 'PUBLIC KEY'),
        privateKey: pem(await subtle.exportKey('pkcs8', pair.privateKey), 'PRIVATE KEY')
    };
}

async function request(options) {
    const response = await fetch(new URL('./append/publickey', import.meta.url), options);
    if (response.status === 403) {
        throw new Error('Sie haben keine Berechtigung zum Anlegen einer Urne.');
    }
    const data = await response.json();
    if (!response.ok || !data.success) {
        throw new Error(data.msg || `Die Urnenanfrage ist fehlgeschlagen (HTTP ${response.status}).`);
    }
    return data;
}

export async function createBallotbox(name) {
    const { algorithm } = await request({ cache: 'no-store' });
    const { publicKey, privateKey } = await generateKeys(algorithm);
    await request({
        method: 'POST',
        body: new URLSearchParams({ name, publickey: publicKey })
    });
    return privateKey;
}
