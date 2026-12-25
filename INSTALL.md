# BankImport Modul - Installationsanleitung

## Übersicht

Das BankImport-Modul ermöglicht den Import von Bankauszügen in Dolibarr in zwei Formaten: CSV (camt.052 v8, z. B. Haspa) und XML (camt.053, z. B. Revolut Business). Das Format wird beim Upload automatisch erkannt. Das Modul unterstützt verschiedene Kodierungen für CSV und verhindert Duplikate durch Import-Schlüssel.

## Systemanforderungen

- **PHP**: 8.0 oder höher
- **Dolibarr**: 24.0.2 oder höher (getestet auf 24.0.2 und 24.0.4)
- **Aktiviertes Bank-Modul** in Dolibarr

## Installation

### 1. Modul installieren

**Empfohlen: das ZIP-Paket der Version** (`module_bankimport-<version>.zip`). Es enthält nur, was das Modul zum Laufen braucht.

1. Melden Sie sich als Administrator in Dolibarr an
2. Gehen Sie zu **Start** → **Setup** → **Module/Applications**
3. Schalten Sie in den Tab **Externes Modul hinzufügen**
4. Wählen Sie die Datei `module_bankimport-<version>.zip` und klicken Sie auf **Upload**

oder von Hand:

1. Kopieren Sie das Verzeichnis `bankimport` aus dem ZIP-Paket in den `custom` Ordner Ihrer Dolibarr-Installation:
   ```
   /path/to/dolibarr/htdocs/custom/bankimport/
   ```

2. Stellen Sie sicher, dass die Dateiberechtigungen korrekt sind:
   ```bash
   chmod -R 755 /path/to/dolibarr/htdocs/custom/bankimport/
   chown -R www-data:www-data /path/to/dolibarr/htdocs/custom/bankimport/
   ```

Eine Kopie des Repositorys (`git clone`) gehört nicht auf einen produktiven Server: sie legt auch Tests und Arbeitsdokumente ins Web-Verzeichnis.

### 2. Modul aktivieren

1. Melden Sie sich als Administrator in Dolibarr an
2. Gehen Sie zu **Start** → **Setup** → **Module/Applications**
3. Suchen Sie nach "BankImport" in der Liste
4. Klicken Sie auf **Aktivieren**

### 3. Modus je Bankkonto wählen

Ein Bankkonto ohne gewählten Modus erlaubt keinen Import. Als Administrator:

1. Öffnen Sie die Einrichtung des Moduls (**Start** → **Setup** → **Module/Applications**, Zahnrad bei BankImport)
2. Wählen Sie im Abschnitt **Modus je Bankkonto** für jedes Konto, in das importiert werden soll, **Import** und klicken Sie auf **Ändern**

**Abgleichen** ist für Konten, deren Buchungen ein Mensch oder ein anderes Modul erfasst: BankImport schreibt dort nie Bankbuchungen. Ein Konto, das im Modus Abgleichen war, kann nicht zum Import zurück. Jede Änderung wird mit Benutzer und Zeitpunkt protokolliert.

**Aktualisierung von einer früheren Version:** Läuft Dolibarr noch in einer Version unter 24.0.2, aktualisieren Sie zuerst Dolibarr und dann das Modul: auf einer älteren Version lässt sich das Modul nach dem Deaktivieren nicht wieder aktivieren. Nach dem Kopieren der neuen Dateien das Modul einmal deaktivieren und wieder aktivieren (legt die neuen Tabellen, die Berechtigung *Kontoauszüge abgleichen* und den Menüpunkt an, vorhandene Daten bleiben unverändert), dann den Modus jedes genutzten Kontos wählen. Bis dahin lehnt der Import mit einer Meldung ab. Beim Aktualisieren von Hand das alte Verzeichnis `custom/bankimport` durch das neue ersetzen, nicht darüber kopieren: sonst bleiben Dateien früherer Versionen liegen. Das Modul speichert dort keine Daten.

### 4. Berechtigungen konfigurieren

1. Gehen Sie zu **Start** → **Benutzer und Gruppen**, dann **Liste der Benutzer** oder **Liste der Gruppen**
2. Wählen Sie den gewünschten Benutzer oder die gewünschte Benutzergruppe aus
3. Klicken Sie auf den Tab **Berechtigungen** (bei einer Gruppe **Gruppenberechtigungen**)
4. Aktivieren Sie die Berechtigung *Transaktionen erstellen/bearbeiten/löschen und vergleichen* unter dem Bank-Modul
5. Für den Import: Aktivieren Sie unter **BankImport** die Berechtigung *Bankauszüge importieren*. Auch sie ist für neue Benutzer nicht voreingestellt.
6. Für den Abgleich (Konten im Modus **Abgleichen**): Aktivieren Sie unter **BankImport** die Berechtigung *Kontoauszüge abgleichen*. Sie ist für neue Benutzer nicht voreingestellt; Administratoren erhalten sie bei der Aktivierung des Moduls.
7. Für den EBICS-Empfang: die Berechtigung *Kontoauszüge über EBICS abholen* (Abholung anfordern, empfangene Pakete verarbeiten) zusätzlich zu *Kontoauszüge abgleichen*, ebenfalls nicht voreingestellt. Die Datei eines Kontos im Modus **Import** herunterladen darf nur, wer zusätzlich *Bankauszüge importieren* hat.

## Verwendung

Das Modul akzeptiert zwei Dateiformate und erkennt das Format beim Upload automatisch:

- **CSV (camt.052 v8, z. B. Haspa)** — Trennzeichen Semikolon (;), erste Zeile ist der Header (wird übersprungen), Kodierung UTF-8 oder ISO-8859-1, Datum `TT.MM.JJ`, Betrag wie `-1.234,56` oder `-1234.56`; andere Schreibweisen lehnt der Import mit einem Fehler ab
- **XML (camt.053, ISO 20022, z. B. Revolut Business)** — die Kodierung wird der XML-Deklaration entnommen

### Import durchführen

1. Gehen Sie zu **Bank** → **Kontoauszüge importieren**
2. Wählen Sie das Bankkonto aus
3. Wählen Sie die CSV- oder XML-Datei aus
4. Wählen Sie die Kodierung (nur für CSV relevant)
5. Klicken Sie auf **Importieren**

Die Datei wird nur zwischen Vorschau und Bestätigung aufbewahrt und danach gelöscht. Bestätigen Sie innerhalb einer Stunde; später löscht der nächste Aufruf der Importseite die Datei. Bestätigen kann nur die Browser-Sitzung, die sie hochgeladen hat; nach einer neuen Anmeldung laden Sie die Datei noch einmal hoch.

### Abgleich durchführen (Konten im Modus Abgleichen)

1. Gehen Sie zu **Bank** → **Kontoauszüge abgleichen** und wählen Sie das Bankkonto
2. Laden Sie die camt.053-Datei (und gegebenenfalls camt.054-Avis); die Datei wird unverändert archiviert, in die Bankbuchungen wird nichts geschrieben
3. Der Bildschirm zeigt die Prüfungen der Auszüge, die vorgeschlagenen Paare, mehrdeutige Posten, Konflikte, Posten nur im Auszug oder nur in Dolibarr, Posten unterwegs und die Saldenbrücke
4. Übernehmen oder lehnen Sie Paare ab, ordnen Sie Posten manuell zu oder erklären Sie sie mit einer Notiz; jede Entscheidung kann widerrufen werden, der Verlauf bleibt erhalten
5. Den eigentlichen Abgleich (Häkchen „abgeglichen“ und Auszugsnummer) bestätigen Sie weiterhin in der Bankansicht von Dolibarr

### Lesezugriff für andere Module (Konten im Modus Abgleichen)

Andere Module derselben Dolibarr-Instanz können die Bankposten eines Kontos im Modus **Abgleichen** lesen, z. B. um Gegenpartei oder Konto vorzuschlagen: `BankImport\Api\ReconcileReadApi` (`core/class/Api/ReconcileReadApi.php`, Vertragsversion in `ReconcileReadApi::CONTRACT_VERSION`, derzeit 1). `positions($kontoId)` liefert je Posten Betrag, Datum, Name, Zahlungstext, Konto der Gegenpartei (IBAN oder `Othr/Id`), Bank-Transaktionscode (`BkTxCd`: Domäne, Familie, Unterfamilie, proprietärer Code und Herausgeber) und die Dolibarr-Zeilen seines Paares. Zusätzlich (gleiche Vertragsversion, neue Felder nach den bisherigen): Kategorie jedes Postens (Paar, mehrdeutig, Konflikt, fehlt in Dolibarr, ausgeschlossen mit Grund, Sammelbuchung aufgelöst bzw. Detail einer Sammelbuchung) mit den Hinweisen des Abgleichs (z. B. `explained`), Quelle (Datei, Auszug, Eintrag, Detail), Valutadatum, Storno-Kennzeichen (`RvslInd`), Zusatzinformation (`AddtlNtryInf`), strukturierte Referenz mit Typ (QRR/SCOR), Rechnungsreferenz aus Swico S1, `EndToEndId`, Art des Paares (`paired_decided`: durch Entscheidung bestätigt, `paired_native`: in Dolibarr abgeglichen, `paired_proposed`: nur vorgeschlagen) und die Entscheidungen; dazu alle Dolibarr-Zeilen des Abgleichs mit Kategorie (auch fehlend im Auszug, unterwegs, anderswo abgeglichen), die Konflikte, die mehrdeutigen Gruppen und die gültigen Entscheidungen mit Zustand, Datum, Benutzer und Notiz. `accounts()` liefert die Konten im Modus **Abgleichen** der aktuellen Entität mit den geladenen Dateien (Auszugs-IDs maskiert), also die Bereiche, die `positions()` lesen kann. Der Benutzer braucht die Berechtigung *Kontoauszüge abgleichen*. Benutzer, die mit einem Geschäftspartner verknüpft sind (`$user->socid > 0`), weisen nur die Seiten von BankImport ab, nicht diese Schnittstelle: das aufrufende Modul muss sie selbst abweisen. Die Werte werden bei jedem Aufruf aus den archivierten Dateien gelesen und von BankImport weder gespeichert noch protokolliert; das aufrufende Modul darf das Konto der Gegenpartei und die Texte aus der Datei ebenfalls nicht speichern oder protokollieren.

### EBICS-Empfang (optional)

Der EBICS-Empfänger (Verzeichnis `ebics/`) ist ein eigener Prozess mit eigenem Benutzer und eigenen Schlüsseln; seine Installation auf dem Server ist noch nicht beschrieben (folgt mit der ersten Anbindung einer Bank). Das Modul liest nur, was der Empfänger übergibt, und spricht nie selbst mit der Bank. Ohne die folgenden Konstanten (**Setup** → **Andere Einstellungen**, je Entität) bleibt der Abschnitt unsichtbar:

| Konstante | Bedeutung |
| --- | --- |
| `BANKIMPORT_EBICS_INCOMING` | Eingangsverzeichnis `incoming/` des Empfängers; der Webserver braucht nur Leserechte |
| `BANKIMPORT_EBICS_REQUESTS` | Verzeichnis `requests/` für Abholanforderungen; der Webserver braucht Schreibrechte |
| `BANKIMPORT_EBICS_JOURNAL` | optional: Journal des Empfängers (nur lesen), für Zustand und letzten Lauf |
| `BANKIMPORT_EBICS_ACCOUNTS` | IDs der Dolibarr-Bankkonten des EBICS-Benutzers, durch Komma getrennt |
| `BANKIMPORT_EBICS_MAX_ENTRIES`, `…_MAX_NAME_BYTES`, `…_MAX_ENTRY_BYTES`, `…_MAX_TOTAL_BYTES`, `…_MAX_RATIO` | optional: Grenzen für Container (Standard 100 Dateien, 255 Bytes Name, 10 MB je Datei, 50 MB gesamt, Kompressionsfaktor 200) |
| `BANKIMPORT_EBICS_CLAIM_MINUTES`, `BANKIMPORT_EBICS_REQUEST_WARN_HOURS` | optional: wann eine Verarbeitung als unterbrochen gilt (30 Minuten) und ab wann eine wartende Anforderung gemeldet wird (25 Stunden) |

Auf **Bank** → **Kontoauszüge abgleichen** zeigt der Abschnitt **EBICS-Empfang** die Schaltfläche **Abholen** (legt nur eine Anforderung für den nächsten Lauf des Empfängers ab), die empfangenen Pakete mit Zustand und Grund, **Empfangene Pakete verarbeiten** und **Erneut verarbeiten** (liest die lokale Kopie, ohne Bank). Ein Paket wird nur vollständig übernommen, wenn jede Datei lesbar ist, jeder Auszug zu einem zugeordneten Konto in passender Währung gehört und keine blockierende Prüfung fehlschlägt. Auszüge eines Kontos im Modus **Import** werden nie automatisch gebucht: die Datei wird zum Herunterladen angeboten und mit dem normalen Import (mit Vorschau) eingelesen. Benötigt die PHP-Erweiterung `zip`.

Zugriffsrechte des Empfängers: Er startet nicht (Exit-Code 78, Grund `path_writable_by_others:…` oder `path_is_link:…`), wenn das Passwort-Credential für alle lesbar ist (`path_readable_by_others:…`), wenn Gruppe oder andere Benutzer in das Verzeichnis der Schlüsseldatei, in das Archiv, in `incoming/`, in die Konfigurationsdatei, in das Passwort-Credential oder in deren Verzeichnisse schreiben dürfen, oder wenn einer dieser Pfade ein symbolischer Link ist. Passende Aufteilung (Beispiel: Empfänger als Benutzer `ebics`, Webserver in der Gruppe `www-data`):

| Pfad | Eigentümer:Gruppe | Rechte |
| --- | --- | --- |
| Schlüsselverzeichnis, Schlüsseldatei | `ebics:ebics` | `0700`, `0600` |
| Archiv | `ebics:ebics` | `0700` |
| `incoming/` | `ebics:www-data` | `2750` (setgid: neue Kopien gehören der Gruppe des Webservers), `incoming_mode` `0640` |
| `requests/` | `ebics:www-data` | `2770` (hier schreibt der Webserver) |
| Verzeichnis des Journals | `ebics:www-data` | `2750`; ein neues (leeres) Journal erhält `incoming_mode`, ein bestehendes behält seine Rechte |
| Verzeichnis der Sperrdatei (`paths.lock`) | `ebics:ebics` | `0700`; muss vorhanden und für `ebics` beschreibbar sein, z. B. dasselbe Verzeichnis wie das Journal |
| Passwort-Credential | von systemd bereitgestellt (`LoadCredential`) | `0400` oder `0440`, nicht für alle lesbar |
| Konfigurationsdatei und ihr Verzeichnis | `ebics:ebics` oder `root:ebics` | `0640`, `0750` |

Grösse: Der Empfänger verarbeitet nur Pakete in einem Segment. EBICS-Segmente sind üblicherweise höchstens 1 MB gross (Base64, etwa 0,75 MB als ZIP-Datei); ein Paket in mehreren Segmenten wird abgelehnt (`multi_segment_unsupported`). Unabhängig davon ist bei 10 MB in der Übertragung Schluss (`package_too_large`). Die Grenze von 50 MB oben gilt für das Modul (entpackter Inhalt) und erweitert die des Empfängers nicht. Ein grösseres Paket wird mit Grund abgelehnt und nicht quittiert; die Bank behält die Daten.

### Zu viele Buchungen für einen Abgleich

Ohne Auswahl gleicht das Modul die letzten 12 Monate bis zum Ende des neusten geladenen Auszugs ab, samt den Auszügen direkt davor. Ältere Auszüge nennt die Seite mit ihrer Anzahl; **Alle Dateien abgleichen** oder ein Jahr bezieht sie ein.

Meldet der Abgleich, dass die ausgewählten Dateien zu viele Buchungen für den Speicher enthalten, wählen Sie weniger Dateien aus, zum Beispiel ein Jahr, oder erhöhen Sie `memory_limit` in der PHP-Konfiguration. Mit 256 MB lassen sich ungefähr 25 000 Buchungen auf einmal abgleichen. Bei einer Sammelbuchung zählt jede enthaltene Zahlung.

### Beschädigte Archivdatei

Das Modul bewahrt jede geladene Datei für Konten im Modus **Abgleichen** unverändert unter ihrem SHA-256-Namen auf (`documents/bankimport/evidence/<sha256>`, bei weiteren Entitäten im Verzeichnis der Entität). Ist eine solche Datei leer oder verändert (z. B. nach einem Stromausfall), lehnt das Modul das Laden, Neuaufbauen und Abgleichen mit dieser Datei ab. Es überschreibt und löscht sie nie. So stellen Sie sie wieder her:

1. Lesen Sie den Namen der Datei im Dolibarr-Protokoll (`EvidenceRegistry archive: …`) und prüfen Sie sie: `sha256sum <Datei>` muss den Dateinamen ergeben.
2. Gibt es eine Sicherung, deren `sha256sum` dem Namen entspricht: verschieben Sie die beschädigte Datei an einen Ort ausserhalb des Archivs (nicht löschen) und legen Sie die Sicherung unter demselben Namen ab, lesbar und schreibbar für den Webserver.
3. Ohne Sicherung: verschieben Sie die beschädigte Datei ebenso und laden Sie **dieselbe** Originaldatei der Bank noch einmal (Datei hochladen, bei einem EBICS-Paket **Erneut verarbeiten** oder, wenn das Paket schon vollständig verarbeitet ist, die XML-Datei aus der ZIP-Datei in `incoming/` hochladen). Das Modul archiviert sie neu; Auszüge und Entscheidungen bleiben erhalten, es entstehen keine Duplikate. Eine neu erzeugte Datei der Bank mit anderem Inhalt ersetzt die beschädigte nicht.

Beim Archiv des Empfängers (Grund `archive_content_mismatch`) gilt dasselbe mit dem Dateinamen `<sha256>.zip`: Eine unversehrte Kopie liegt meist noch in `incoming/`. Eine beschädigte Kopie in `incoming/` müssen Sie nicht reparieren, der Empfänger ersetzt sie beim nächsten Lauf aus seinem Archiv.

### Import-Ergebnisse

Das Modul zeigt folgende Informationen an:
- **Erfolgreich importiert**: Anzahl der neuen Transaktionen
- **Übersprungen**: Anzahl der bereits importierten Transaktionen
- **Fehler**: Detaillierte Fehlermeldungen für problematische Zeilen

## Konfiguration

### Erweiterte Einstellungen

Das Modul unterstützt folgende Konfigurationen:
- **Maximale Dateigröße**: 10 MB (standardmäßig)
- **Unterstützte Kodierungen**: UTF-8, ISO-8859-1
- **Duplikat-Erkennung**: Automatisch durch Import-Schlüssel

### CSV-Feld-Mapping

Das Modul liest aus der camt.052-v8-CSV folgende Felder (nicht alle Spalten der Datei werden importiert):
- Feld 1: Buchungstag
- Feld 2: Valutadatum
- Feld 4: Verwendungszweck
- Feld 5: Gläubiger-ID
- Feld 6: Mandatsreferenz
- Feld 8: Sammlerreferenz
- Feld 11: Begünstigter/Zahlungspflichtiger
- Feld 12: Kontonummer/IBAN (Gegenpartei)
- Feld 13: BIC (Gegenpartei)
- Feld 14: Betrag

## Fehlerbehebung

### Häufige Probleme

1. **"Datei konnte nicht geöffnet werden"**
   - Überprüfen Sie die Dateiberechtigungen
   - Stellen Sie sicher, dass die Datei nicht beschädigt ist

2. **"Insufficient columns in CSV"**
   - Überprüfen Sie das CSV-Format
   - Stellen Sie sicher, dass Semikolon als Trennzeichen verwendet wird

3. **"Invalid file type"**
   - Verwenden Sie nur CSV- oder XML-Dateien
   - Überprüfen Sie die Dateiendung

4. **Kodierungsprobleme**
   - UTF-8 wird unabhängig von der Wahl erkannt; für andere Dateien ISO-8859-1 wählen
   - Überprüfen Sie die Datei in einem Texteditor

### Logs überprüfen

Bei Problemen überprüfen Sie die Dolibarr-Logs:
- **Apache/Nginx Logs**: `/var/log/apache2/error.log` oder `/var/log/nginx/error.log`
- **PHP Logs**: `/var/log/php/error.log`
- **Dolibarr Logs**: Im Dolibarr-Admin-Bereich unter **Tools** → **Logs**

## Support

Bei Fragen oder Problemen:
- **Autor**: Tilo Thiele
- **E-Mail**: tilo.thiele@hamburg.de
- **Lizenz**: MIT

## Changelog

Siehe [ChangeLog.md](ChangeLog.md) für detaillierte Änderungen.
