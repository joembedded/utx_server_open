# Sicherheitsarchitektur von UTX

**UTX V1.0.0 · UTX-Server 1.0.2 · UDP und HTTP(S) über TCP**

UTX schützt Messdaten und Steuerbefehle auf dem gesamten Weg zwischen
Mikrocontroller und UTX-Server gegen Mitlesen, unerkannte Veränderungen und
die erneute Annahme bereits verarbeiteter Datenpakete. Modem und Netzbetreiber
transportieren die verschlüsselten Nutzdaten. Sie benötigen dafür keinen
Zugriff auf UTX-Schlüssel oder Klartext.

## Vertrauensgrenzen

Der geschützte Vertrauensanker im Mikrocontroller (*Root of Trust*) bildet die
Grundlage für die Schlüsselverwaltung. Der Mikrocontroller
verschlüsselt ausgehende Nutzdaten vor der Übergabe an das Modem. Eingehende
Befehle gibt er erst nach erfolgreicher Prüfung an die Anwendung weiter.

```mermaid
flowchart TD
    subgraph Device["IoT-Gerät · Vertrauensbereich"]
        A["Anwendung im Mikrocontroller"]
        B["UTX mit geschütztem Geräteschlüssel"]
        A <--> B
    end
    subgraph Transport["Transportweg außerhalb der Vertrauensbereiche"]
        C["Modem und Mobilfunknetz"]
        D["Internet · UDP oder HTTP(S) über TCP"]
        C <--> D
    end
    subgraph Server["UTX-Server · Vertrauensbereich"]
        E["UTX-Prüfung und Entschlüsselung"]
        F["Datenbroker und Auftragsverwaltung"]
        E <--> F
    end
    B <-->|"Verschlüsselte Nutzdaten"| C
    D <-->|"Verschlüsselte Nutzdaten"| E
    F <-->|"Separat gesicherte Schnittstelle"| G["Externe Anwendung"]
```

Der Server ist die vertrauenswürdige Gegenstelle. Hier endet der
kryptografische Schutz durch UTX. Als Datenbroker übergibt der Server
vollständige, geprüfte Datenblöcke an die Anwendung. Für externe Webhooks
verlangt er HTTPS und ein gemeinsames geheimes Token.

## Wie UTX die Kommunikation schützt

| Mechanismus | Wirkung |
| --- | --- |
| Individueller Geräteschlüssel | Jedes Gerät teilt einen eigenen, zufälligen 128-Bit-Schlüssel (PSK) mit dem Server. UTX überträgt den PSK nie. |
| Sitzungsschlüssel | Beide Seiten erzeugen für jede Sitzung frische X25519-Schlüsselpaare. Aus dem gemeinsamen Geheimnis und dem PSK leiten sie mit HKDF-SHA-256 den Sitzungsschlüssel ab. |
| Authentifizierte Verschlüsselung | AES-128-GCM verschlüsselt die Nutzdaten. Der 128-Bit-Tag schützt auch den sichtbaren Paketkopf einschließlich Geräte-ID gegen unerkannte Änderungen. |
| Replay-Schutz | Jede Richtung hat einen eigenen 28-Bit-Zähler. Der Empfänger akzeptiert nur gültig authentifizierte Datenpakete mit höherem Zählerstand. Die Zähler gelten auch bei einem Wechsel zwischen UDP und HTTP(S). |

Das Gerät beginnt jeden Austausch. Beim Sitzungsaufbau sind die öffentlichen
Schlüssel und die Geräte-ID zunächst ungeschützt. Erst das erste gültige
GCM-Datenpaket bestätigt dem Server den Schlüsselbesitz des Geräts. Das Gerät
erhält diese Bestätigung für die Gegenstelle mit der ersten gültigen
verschlüsselten Antwort. Paketlängen und Übertragungszeitpunkte bleiben
beobachtbar.

**Forward Secrecy.** Werden die privaten X25519-Schlüssel und das gemeinsame
Geheimnis nach der Ableitung gelöscht, reicht ein später offengelegter PSK
allein nicht aus, um aufgezeichnete frühere Sitzungen zu entschlüsseln.

## Auswirkungen einer Gerätekompromittierung

Ein Gerät kennt ausschließlich seinen eigenen PSK. Wer diesen Schlüssel
erlangt, kann für diese Geräte-ID beide Rollen nachahmen. Daraus lassen sich
weder die Schlüssel anderer Geräte ableiten noch gültige Datenpakete in
deren Namen erzeugen. Ein kompromittiertes Gerät kann unter seiner eigenen
Identität falsche Messwerte liefern. Die Authentifizierung belegt den
Schlüsselbesitz. Die fachliche Plausibilität der Messwerte zu prüfen bleibt
Aufgabe der Anwendung.

## Aufgaben des Serverbetriebs

- **Schlüssel und Daten schützen.** Der Server speichert Geräteschlüssel,
  Sitzungsschlüssel und Zählerstände. Messdaten liegen nach der Entschlüsselung
  im Klartext vor. Der Betreiber schützt diese Dateien, Protokolle,
  Sicherungen und die Verwaltungsoberfläche vor unbefugtem Zugriff.
- **Zählerstände sichern.** Der Server speichert Empfangszähler vor der
  Weitergabe an die Anwendung und reserviert Sendezähler vor der Verschlüsselung.
  Nach einer Wiederherstellung aus einem Backup sind gespeicherte Sitzungen
  zu löschen, damit alte Zählerstände nicht mit denselben Schlüsseln weiterlaufen.
- **Verfügbarkeit absichern.** UTX begrenzt Paketgrößen und Fehlversuche.
  Ein neuer Sitzungsaufbau kann eine laufende Sitzung bereits vor dem
  Nachweis des Schlüsselbesitzes ablösen. Gegen Überlastung setzt der Betreiber
  Firewall-Regeln, Anfragelimits und bei Bedarf vorgelagerten DDoS-Schutz ein.
  Funkstörungen und die Unterdrückung von Paketen kann UTX nicht verhindern.

## Grundlage der Bewertung

Die Bewertung stützt sich auf die [Protokollspezifikation](UTX_crypto.md),
das [Serverprofil](Serverprofil.md) und die statische Prüfung des
[Servercodes](../utx_server/sw/Server.php) einschließlich der
[Protokollfunktionen](../utx_server/sw/Protocol.php) im Stand `7bed6f9`.
Der Geräteentwickler bestätigt den Schutz des geräteseitigen
Vertrauensankers. Die Prüfung umfasst weder einen Hardwaretest noch
eine Prüfung der konkreten Serverinstallation.
