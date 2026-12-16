<?php

namespace Tualo\Office\OnlineVote\Checks;

use Exception;
use Tualo\Office\Basic\PostCheck;
use Tualo\Office\Basic\TualoApplication as App;
use Tualo\Office\OnlineVote\BallotboxCrypto;

class BallotboxEncryption extends PostCheck
{
    public static function test(array $config)
    {
        $algorithm = null;
        try {
            $algorithm = BallotboxCrypto::configuredAlgorithm();
            self::formatPrintLn(['green'], "Onlinevote: Verfahren für neue Urnen: $algorithm");
        } catch (Exception $e) {
            self::formatPrintLn(['red'], 'Onlinevote: ' . $e->getMessage());
            self::formatPrintLn(['blue'], 'Setzen Sie [onlinevote] ballotboxAlgorithm auf rsa-oaep oder ml-kem-768.');
        }

        $pqcRequired = $algorithm === BallotboxCrypto::PQC;
        $db = App::get('clientDB');
        if ($db !== null) {
            try {
                if ($db->singleValue(
                    "select count(*) c from information_schema.tables where table_schema=database() and table_name='pgpkeys'",
                    [],
                    'c'
                ) > 0) {
                    $keys = $db->direct('select keyname, publickey from pgpkeys');
                    $storedAlgorithms = [];
                    foreach ($keys as $key) {
                        try {
                            $stored = BallotboxCrypto::keyAlgorithm($key['publickey']);
                            $storedAlgorithms[$stored] = true;
                            if ($stored === BallotboxCrypto::PQC) {
                                $pqcRequired = true;
                            }
                        } catch (Exception $e) {
                            self::formatPrintLn(['red'], 'Onlinevote: Urne ' . $key['keyname'] . ': ' . $e->getMessage());
                        }
                    }
                    if (count($storedAlgorithms) > 1) {
                        self::formatPrintLn(['red'], 'Onlinevote: RSA- und PQC-Urnen sind gemischt. Die Stimmabgabe ist gesperrt.');
                    } elseif ($algorithm !== null && $storedAlgorithms !== [] && !isset($storedAlgorithms[$algorithm])) {
                        self::formatPrintLn(['yellow'], 'Onlinevote: Vorhandene Urnen verwenden ein anderes Verfahren. Neue Urnen sind gesperrt; bestehende Urnen behalten ihr Verfahren.');
                    }
                } else {
                    self::formatPrintLn(['yellow'], 'Onlinevote: Tabelle pgpkeys fehlt; vorhandene Urnen konnten nicht geprüft werden.');
                }
            } catch (Exception $e) {
                self::formatPrintLn(['red'], 'Onlinevote: Prüfung der vorhandenen Urnen: ' . $e->getMessage());
            }
        } else {
            self::formatPrintLn(['yellow'], 'Onlinevote: Kein Mandant geladen; vorhandene Urnen konnten nicht geprüft werden.');
        }

        if ($algorithm === BallotboxCrypto::PQC) {
            $bundle = dirname(__DIR__, 2) . '/assets/ballotbox-pqc.js';
            if (!is_file($bundle) || !is_readable($bundle) || filesize($bundle) <= 0) {
                self::formatPrintLn(['red'], 'Onlinevote: Das PQC-Browser-Bundle fehlt, ist leer oder nicht lesbar.');
                self::formatPrintLn(['blue'], 'Im Onlinevote-Paket npm ci und npm run build:pqc ausführen und das Bundle mit ausliefern.');
            } else {
                self::formatPrintLn(['green'], 'Onlinevote: Das PQC-Browser-Bundle ist vorhanden und lesbar.');
            }
        }

        if ($pqcRequired) {
            try {
                $binary = BallotboxCrypto::opensslBinary();
                BallotboxCrypto::checkPqcRuntime($binary);
                self::formatPrintLn(['green'], "Onlinevote: PQC-Rundlauf mit ML-KEM-768 und AES-256-GCM bestanden ($binary).");
            } catch (Exception $e) {
                self::formatPrintLn(['red'], 'Onlinevote: PQC-Rundlauf fehlgeschlagen: ' . $e->getMessage());
                self::formatPrintLn(['blue'], 'OpenSSL-CLI ab 3.5 mit ML-KEM, ballotboxOpenSsl-Pfad und PHP-Funktion proc_open prüfen.');
            }
        }
    }
}
