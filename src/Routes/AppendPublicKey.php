<?php

namespace Tualo\Office\OnlineVote\Routes;

use Tualo\Office\Basic\TualoApplication as App;
use Tualo\Office\Basic\Route as BasicRoute;
use Tualo\Office\OnlineVote\BallotboxCrypto;
use phpseclib4\Crypt\RSA;
use phpseclib4\Crypt\Common\PublicKey;


class AppendPublicKey extends \Tualo\Office\Basic\RouteWrapper
{
    public static function scope(): string
    {
        return 'onlinevote.create.ballotbox';
    }

    public static function register()
    {
        BasicRoute::add('/onlinevote/append/publickey', function () {
            App::contenttype('application/json');
            header('Cache-Control: no-store');
            try {
                $algorithm = BallotboxCrypto::configuredAlgorithm();
                $db = App::get('session')->getDB();
                if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
                    BallotboxCrypto::assertCompatible($db->direct('select publickey from pgpkeys'), $algorithm);
                    if ($algorithm === BallotboxCrypto::PQC && !is_file(dirname(__DIR__, 2) . '/assets/ballotbox-pqc.js')) {
                        throw new \Exception('Das PQC-Browser-Bundle fehlt. Führen Sie npm run build:pqc aus.');
                    }
                    App::result('algorithm', $algorithm);
                    App::result('success', true);
                    return;
                }

                $publicKey = $_POST['publickey'] ?? null;
                $name = $_POST['name'] ?? null;
                if (!is_string($publicKey) || !is_string($name)) {
                    throw new \Exception('Ein Attribut wird vermisst');
                }
                if (BallotboxCrypto::keyAlgorithm($publicKey) !== $algorithm) {
                    throw new \Exception('Das gewählte Verfahren entspricht nicht der aktuellen Urnenkonfiguration.');
                }
                if ($algorithm === BallotboxCrypto::PQC) {
                    $fingerprint = BallotboxCrypto::publicFingerprint($publicKey, BallotboxCrypto::opensslBinary());
                } else {
                    $rsaKey = RSA::load($publicKey);
                    if (!$rsaKey instanceof PublicKey) throw new \Exception("Der Schlüssel kann nicht verwendet werden");
                    $fingerprint = $rsaKey->getFingerprint('md5');
                    $publicKey = (string) $rsaKey;
                }

                $db->direct('start transaction;');
                try {
                    if ($db->singleRow('select stoptime from wm_loginpage_settings where starttime > now() and id = 1 for update', []) === false) {
                        throw new \Exception('Es kann keine Urne mehr angelegt werden');
                    }
                    BallotboxCrypto::assertCompatible($db->direct('select publickey from pgpkeys for update'), $algorithm);
                    $db->direct('
                    insert into 
                        pgpkeys 
                    (   
                        keyname,
                        keyid,
                        fingerprint,
                        username,
                        publickey,
                        privatekey
                    ) 
                        values 
                    (
                        {fingerprint},
                        {keyid},
                        {fingerprint},
                        @sessionuser,
                        {publickey},
                        {privatekey}
                    )', [
                        'keyid' => $name,
                        'fingerprint' => $fingerprint,
                        'publickey' => $publicKey,
                        'privatekey' => ''
                    ]);
                    $db->direct('commit;');
                } catch (\Exception $e) {
                    $db->direct('rollback;');
                    throw $e;
                }
                App::result('success', true);
            } catch (\Exception $e) {

                App::result('msg', $e->getMessage());
            }
        }, ['get', 'post'], true, [], self::scope());
    }
}
