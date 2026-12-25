# BankImport Modul - Installationsanleitung

## Übersicht

Das BankImport-Modul ermöglicht den Import von Bankauszügen in Dolibarr in zwei Formaten: CSV (camt.052 v8, z. B. Haspa) und XML (camt.053, z. B. Revolut Business). Das Format wird beim Upload automatisch erkannt. Das Modul unterstützt verschiedene Kodierungen für CSV und verhindert Duplikate durch Import-Schlüssel.

## Systemanforderungen

- **PHP**: 8.0 oder höher
- **Dolibarr**: 24.0.2 oder höher (getestet auf 24.0.2 und 24.0.4)
- **Aktiviertes Bank-Modul** in Dolibarr

## Installation

### 1. Modul installieren

1. Kopieren Sie das `bankimport` Verzeichnis in den `custom` Ordner Ihrer Dolibarr-Installation:
   ```
   /path/to/dolibarr/htdocs/custom/bankimport/
   ```

2. Stellen Sie sicher, dass die Dateiberechtigungen korrekt sind:
   ```bash
   chmod -R 755 /path/to/dolibarr/htdocs/custom/bankimport/
   chown -R www-data:www-data /path/to/dolibarr/htdocs/custom/bankimport/
   ```

oder:

1. Melden Sie sich als Administrator in Dolibarr an
2. Gehen Sie zu **Start** → **Setup** → **Module/Applications**
3. Schalten Sie in den Tab **Externes Modul hinzufügen**
4. Wählen Sie die Datei `module_bankimport-<version>.zip` und klicken Sie auf **Upload**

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

**Aktualisierung von einer früheren Version:** Läuft Dolibarr noch in einer Version unter 24.0.2, aktualisieren Sie zuerst Dolibarr und dann das Modul: auf einer älteren Version lässt sich das Modul nach dem Deaktivieren nicht wieder aktivieren. Nach dem Kopieren der neuen Dateien das Modul einmal deaktivieren und wieder aktivieren (legt die neuen Tabellen, die Berechtigung *Kontoauszüge abgleichen* und den Menüpunkt an, vorhandene Daten bleiben unverändert), dann den Modus jedes genutzten Kontos wählen. Bis dahin lehnt der Import mit einer Meldung ab.

### 4. Berechtigungen konfigurieren

1. Gehen Sie zu **Start** → **Benutzer und Gruppen**, dann **Liste der Benutzer** oder **Liste der Gruppen**
2. Wählen Sie den gewünschten Benutzer oder die gewünschte Benutzergruppe aus
3. Klicken Sie auf den Tab **Berechtigungen** (bei einer Gruppe **Gruppenberechtigungen**)
4. Aktivieren Sie die Berechtigung *Transaktionen erstellen/bearbeiten/löschen und vergleichen* unter dem Bank-Modul
5. Für den Abgleich (Konten im Modus **Abgleichen**): Aktivieren Sie unter **BankImport** die Berechtigung *Kontoauszüge abgleichen*. Sie ist für neue Benutzer nicht voreingestellt; Administratoren erhalten sie bei der Aktivierung des Moduls.
6. Für den EBICS-Empfang: die Berechtigung *Kontoauszüge über EBICS abholen* (Abholung anfordern, empfangene Pakete verarbeiten) zusätzlich zu *Kontoauszüge abgleichen*, ebenfalls nicht voreingestellt. Die Datei eines Kontos im Modus **Import** herunterladen darf nur, wer zusätzlich *Bankauszüge importieren* hat.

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

### Abgleich durchführen (Konten im Modus Abgleichen)

1. Gehen Sie zu **Bank** → **Kontoauszüge abgleichen** und wählen Sie das Bankkonto
2. Laden Sie die camt.053-Datei (und gegebenenfalls camt.054-Avis); die Datei wird unverändert archiviert, in die Bankbuchungen wird nichts geschrieben
3. Der Bildschirm zeigt die Prüfungen der Auszüge, die vorgeschlagenen Paare, mehrdeutige Posten, Konflikte, Posten nur im Auszug oder nur in Dolibarr, Posten unterwegs und die Saldenbrücke
4. Übernehmen oder lehnen Sie Paare ab, ordnen Sie Posten manuell zu oder erklären Sie sie mit einer Notiz; jede Entscheidung kann widerrufen werden, der Verlauf bleibt erhalten
5. Den eigentlichen Abgleich (Häkchen „abgeglichen“ und Auszugsnummer) bestätigen Sie weiterhin in der Bankansicht von Dolibarr

### Lesezugriff für andere Module (Konten im Modus Abgleichen)

Andere Module derselben Dolibarr-Instanz können die Bankposten eines Kontos im Modus **Abgleichen** lesen, z. B. um Gegenpartei oder Konto vorzuschlagen: `BankImport\Api\ReconcileReadApi` (`core/class/Api/ReconcileReadApi.php`, Vertragsversion in `ReconcileReadApi::CONTRACT_VERSION`, derzeit 1). `positions($kontoId)` liefert je Posten Betrag, Datum, Name, Zahlungstext, Konto der Gegenpartei (IBAN oder `Othr/Id`), Bank-Transaktionscode (`BkTxCd`: Domäne, Familie, Unterfamilie, proprietärer Code und Herausgeber) und die Dolibarr-Zeilen seines Paares. Zusätzlich (gleiche Vertragsversion, neue Felder nach den bisherigen): Kategorie jedes Postens (Paar, mehrdeutig, Konflikt, fehlt in Dolibarr, ausgeschlossen mit Grund, Sammelbuchung aufgelöst bzw. Detail einer Sammelbuchung) mit den Hinweisen des Abgleichs (z. B. `explained`), Quelle (Datei, Auszug, Eintrag, Detail), Valutadatum, Storno-Kennzeichen (`RvslInd`), Zusatzinformation (`AddtlNtryInf`), strukturierte Referenz mit Typ (QRR/SCOR), Rechnungsreferenz aus Swico S1, `EndToEndId`, Art des Paares (`paired_decided`: durch Entscheidung bestätigt, `paired_native`: in Dolibarr abgeglichen, `paired_proposed`: nur vorgeschlagen) und die Entscheidungen; dazu alle Dolibarr-Zeilen des Abgleichs mit Kategorie (auch fehlend im Auszug, unterwegs, anderswo abgeglichen), die Konflikte, die mehrdeutigen Gruppen und die gültigen Entscheidungen mit Zustand, Datum, Benutzer und Notiz. `accounts()` liefert die Konten im Modus **Abgleichen** der aktuellen Entität mit den geladenen Dateien (Auszugs-IDs maskiert), also die Bereiche, die `positions()` lesen kann. Der Benutzer braucht die Berechtigung *Kontoauszüge abgleichen*. Die Werte werden bei jedem Aufruf aus den archivierten Dateien gelesen und von BankImport weder gespeichert noch protokolliert; das aufrufende Modul darf das Konto der Gegenpartei und die Texte aus der Datei ebenfalls nicht speichern oder protokollieren.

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
   - Versuchen Sie eine andere Kodierung (UTF-8 oder ISO-8859-1)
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
