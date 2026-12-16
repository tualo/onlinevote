# PQC-Prototyp für Onlinevote

Der lokale Test erzeugt ein Wegwerf-Schlüsselpaar per Web Crypto im Browser.
PHP kapselt mit dem öffentlichen SPKI-Schlüssel ein Geheimnis (ML-KEM-768),
leitet daraus per HKDF-SHA-256 einen Schlüssel ab und verschlüsselt einen
synthetischen Stimmzettel mit AES-256-GCM. Erst die Auszählungsanfrage sendet
den zuvor exportierten privaten PKCS#8-Schlüssel. Der Test prüft auch
Manipulationen, einen falschen Schlüssel und eine unbekannte Formatversion.

## Verfahren für neue Urnen einstellen

```ini
[onlinevote]
ballotboxAlgorithm = rsa-oaep
; Für eine neue Wahl ohne vorhandene RSA-Urnen: ml-kem-768
ballotboxOpenSsl = /usr/bin/openssl
```

Ohne Einstellung gilt `rsa-oaep`. `ml-kem-768` aktiviert ML-KEM-768 mit
HKDF-SHA-256 und AES-256-GCM für neue Urnen. Ein unbekannter Wert oder ein
anderes Verfahren als bei vorhandenen Urnen derselben Wahl verhindert das
Anlegen; es gibt keinen automatischen RSA-Rückfall. Bestehende Urnen und
Stimmzettel werden nicht umgeschrieben. Stimmabgabe, Schlüsselupload und
Auszählung folgen dem gespeicherten Format, auch nach Zurückstellen des
Schalters. Das Auszählen von PQC-Urnen erfordert deshalb weiterhin OpenSSL
mit ML-KEM-Unterstützung. Keine Anpassung des Datenbankschemas erforderlich.

Vor dem Aktivieren auf Debian Trixie: OpenSSL-CLI ab 3.5 und `proc_open`
unter dem PHP-Dienst bereitstellen. Im Paketverzeichnis mit Node.js
ab 20.19 das lokal ausgelieferte Browser-Bundle bauen:

```sh
npm ci
npm run build:pqc
```

Die erzeugte Datei `assets/ballotbox-pqc.js` beim Deployment mitnehmen.
Die Schlüsselerzeugung nutzt das Bundle im Browser über HTTPS; der
private Schlüssel wird erst bei der Auszählung hochgeladen. Die
CLI erhält die Schlüssel über Pipes, nicht als Prozessargumente oder
zusätzliche temporäre Schlüsseldateien.

Der Composer-PostCheck meldet das konfigurierte Verfahren und prüft bei
geladenem Mandanten die vorhandenen Urnen auf Mischbetrieb und Abweichungen
von der Einstellung. Bei aktiviertem PQC prüft er zusätzlich das lokale
Browser-Bundle. Solange PQC aktiviert ist **oder** der geladene Mandant noch
PQC-Urnen hat, testet er mit einem Wegwerf-Schlüssel den vollständigen
PHP/OpenSSL-Rundlauf. Er ändert keine Urnen. Der PostCheck läuft unter dem
Composer-PHP und ersetzt nicht die Prüfung des PHP-Webdienstes oder der Browser.

Reproduzierbarer Test für Browser-Bundle und PHP-Kryptografie:

```sh
node --input-type=module -e 'import {generatePqcKeys} from "./assets/ballotbox-pqc.js"; console.log(JSON.stringify([generatePqcKeys(), generatePqcKeys()]));' \
  | php test/ballotbox-crypto.php /usr/bin/openssl
```

Vor einer echten Wahl die vollständige Stimmabgabe und Auszählung auf dem
Zielsystem sowie die Urnenerstellung in den vorgesehenen Browsern prüfen.
Chrome 158 hat beide Browser-Schlüsselformate gegen einen lokalen
Testendpunkt erzeugt und dabei nur den öffentlichen Schlüssel übertragen.

## Lokaler Prototyp

Voraussetzungen: PHP mit OpenSSL und `proc_open`, ein OpenSSL-CLI ab 3.5 mit
ML-KEM-768 sowie ein Browser mit nativer ML-KEM-Unterstützung in Web Crypto.
Aus dem Paketverzeichnis starten:

```sh
PQC_OPENSSL=/absoluter/pfad/zu/openssl php -S 127.0.0.1:8765 test/pqc-ballotbox.php
```

Dann `http://127.0.0.1:8765/pqc-ballotbox.php` aufrufen. Die Seite meldet `PASS`
oder einen konkreten Fehler. Auf macOS kann `PQC_OPENSSL` beispielsweise auf
`/opt/homebrew/opt/openssl@3/bin/openssl` zeigen; das System-`openssl` muss nicht
das Homebrew-OpenSSL sein.

Lokal verifiziert mit Chrome 158, PHP 8.5 und OpenSSL 3.6. Der integrierte
VS-Code-Browser erkannte den Algorithmus in diesem Test nicht.

## Zielumgebung und Browser-Kompatibilität

- **Server:** Der gleiche PHP-Endpunkt bestand den Rundlauf und die
  Ablehnungstests im Container `php:8.4-cli-trixie` (Debian 13.8, PHP 8.4.28,
  OpenSSL 3.5.9) mit `/usr/bin/openssl`. Die Web-Crypto-Schlüssel für diesen
  Containertest kamen aus Node.js. Die Freigabe für den Wahlbetrieb muss
  `proc_open` und den OpenSSL-Pfad auch unter dem tatsächlichen PHP-Dienst prüfen.
- **Browser:** Ziel sind Chrome, Firefox und Safari. Der native Browser-Rundlauf
  ist in Chrome 158 bestätigt. Firefox 160 konnte in der Testumgebung nicht
  automatisiert gestartet werden; in Safari 27.2 war WebDriver nicht
  freigegeben. Das sind keine Aussagen zur nativen ML-KEM-Unterstützung.
- **Kandidat für fehlendes natives ML-KEM:** Mit `@noble/post-quantum` 0.7.1
  unter Node.js erzeugte ML-KEM-768-Schlüssel funktionierten mit demselben
  PHP-Endpunkt unter Trixie, kodiert als SPKI und Seed-PKCS#8 nach
  [RFC 9935](https://www.rfc-editor.org/rfc/rfc9935.html).
  Diese Version wird nun für das lokale Browser-Bundle verwendet. Der
  damalige Node.js-Test ersetzt keine Browser-Freigabe.

Nur lokal mit Testdaten ausführen. Der Test speichert Wegwerf-Schlüssel
kurzzeitig in temporären Dateien und benötigt weder Datenbank noch Login. Er
ändert keine bestehende Urne und simuliert den Schlüsselupload und die
Entschlüsselung, nicht den produktiven Wahlablauf. Die CLI-Anbindung und das
Datenformat sind nicht für den Produktivbetrieb freigegeben.
