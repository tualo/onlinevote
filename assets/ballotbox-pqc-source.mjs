import { ml_kem768 } from '@noble/post-quantum/ml-kem.js';

const format = 'ONLINEVOTE-ML-KEM-768-V1:';

function encode(header, payload) {
    const bytes = header.match(/../g).map(byte => parseInt(byte, 16));
    return format + btoa(String.fromCharCode(...bytes, ...payload));
}

export function generatePqcKeys() {
    const seed = globalThis.crypto.getRandomValues(new Uint8Array(64));
    const { publicKey, secretKey } = ml_kem768.keygen(seed);
    try {
        // RFC 9935: ML-KEM-768 SPKI and seed-only PKCS#8.
        return {
            publicKey: encode('308204b2300b0609608648016503040402038204a100', publicKey),
            privateKey: encode('3054020100300b060960864801650304040204428040', seed)
        };
    } finally {
        seed.fill(0);
        secretKey.fill(0);
    }
}
