# BankImport Modul - Berechtigungen konfigurieren

## Problem: "Zugriff verweigert" beim Klick auf "Kontoauszüge importieren"

Wenn Sie die Meldung "Zugriff verweigert" erhalten, müssen die Berechtigungen für das BankImport-Modul konfiguriert werden.

## Lösung: Berechtigungen einrichten

### Schritt 1: Modul neu aktivieren

1. Gehen Sie zu **Setup** → **Module/Applications**
2. Suchen Sie nach "BankImport"
3. **Deaktivieren** Sie das Modul (falls aktiviert)
4. **Aktivieren** Sie das Modul erneut

### Schritt 2: Berechtigungen konfigurieren

1. Gehen Sie zu **Start** → **Benutzer und Gruppen** → **Liste der Gruppen** (oder **Liste der Benutzer** für einen einzelnen Benutzer)
2. Öffnen Sie die gewünschte Gruppe und den Tab **Gruppenberechtigungen** (beim Benutzer: **Berechtigungen**)
3. Scrollen Sie zum Abschnitt **BankImport**
4. Aktivieren Sie die Berechtigung **"Bankauszüge importieren"** (Import) und, für Konten im Modus Abgleichen, **"Kontoauszüge abgleichen"** (Abgleich-Ergebnis lesen, Dateien laden, Entscheidungen erfassen und widerrufen, Bankposten, Konten und geladene Dateien über die Lese-Schnittstelle `ReconcileReadApi` für andere Module; für neue Benutzer nicht voreingestellt) sowie, für den EBICS-Empfang, **"Kontoauszüge über EBICS abholen"** (Abholung anfordern, empfangene Pakete verarbeiten; nur zusammen mit "Kontoauszüge abgleichen" nutzbar, weil der Abschnitt auf derselben Seite steht; für neue Benutzer nicht voreingestellt)
5. Der Schalter wirkt sofort, ein Speichern ist nicht nötig

### Schritt 3: Benutzer-Berechtigungen prüfen

1. Gehen Sie zu **Start** → **Benutzer und Gruppen** → **Liste der Benutzer**
2. Wählen Sie den gewünschten Benutzer aus
3. Gehen Sie zum Tab **Berechtigungen**
4. Stellen Sie sicher, dass die BankImport-Berechtigungen aktiviert sind

## Wenn der Zugriff weiterhin verweigert wird

Prüfen Sie der Reihe nach:

1. **Modul aktiviert?** Die Rechte eines Moduls erscheinen auf der Berechtigungsseite nur, solange es aktiviert ist.
2. **Richtige Berechtigung?** Der Import braucht *Bankauszüge importieren*, der Abgleich *Kontoauszüge abgleichen*, der EBICS-Empfang *Kontoauszüge abgleichen* **und** *Kontoauszüge über EBICS abholen* (die Datei eines Kontos im Modus Import herunterladen: zusätzlich *Bankauszüge importieren*). Der Menüpunkt **Kontoauszüge importieren** ist für jeden sichtbar, der das Menü **Bank** sieht; erst die Seite lehnt ab.
3. **Beim richtigen Benutzer?** Öffnen Sie den Benutzer, der die Meldung sieht, und seinen Tab **Berechtigungen**. Ein Recht aus einer Gruppe steht dort als geerbt; fehlt es, ist der Benutzer nicht in dieser Gruppe oder die Gruppe hat das Recht nicht.
4. **Benutzer vor dem Modul angelegt?** *Bankauszüge importieren* ist nur für Benutzer voreingestellt, die nach der Aktivierung angelegt werden. Administratoren erhalten alle Rechte des Moduls bei der Aktivierung; anderen bestehenden Benutzern müssen sie erteilt werden.
5. **Mehrere Einheiten (Multicompany)?** Rechte gelten je Einheit: erteilen Sie sie in der Einheit, in der der Benutzer arbeitet.

Die Berechtigungsprüfung im Code darf nicht abgeschaltet werden: sie schützt die Bankbuchungen.

## Überprüfung der Installation

### 1. Modul-Status prüfen

Gehen Sie zu **Setup** → **Module/Applications** und stellen Sie sicher, dass:
- BankImport als **aktiviert** angezeigt wird
- Keine Fehlermeldungen vorhanden sind

### 2. Menü-Eintrag prüfen

Gehen Sie zu **Bank** und prüfen Sie, ob der Menüpunkt **"Kontoauszüge importieren"** angezeigt wird. Der Menüpunkt **"Kontoauszüge abgleichen"** erscheint nur für Benutzer mit der Berechtigung *Kontoauszüge abgleichen*.

### 3. Berechtigungen testen

1. Melden Sie sich mit einem Benutzer an, der die Berechtigungen hat
2. Gehen Sie zu **Bank** → **Kontoauszüge importieren**
3. Die Seite sollte ohne "Zugriff verweigert" laden

## Häufige Probleme

### Problem: Berechtigungen werden nicht gespeichert
**Lösung**:
- Berechtigungen ändern darf nur ein Benutzer, der selbst das Recht dazu hat (z. B. ein Administrator); ohne dieses Recht sind die Schalter nicht anklickbar
- Ein von einer Gruppe geerbtes Recht lässt sich beim Benutzer nicht ausschalten, nur in der Gruppe
- Prüfen Sie die Dolibarr-Logs auf Fehler

### Problem: Modul wird nicht angezeigt
**Lösung**:
- Überprüfen Sie die Dateiberechtigungen
- Stellen Sie sicher, dass alle Dateien korrekt kopiert wurden
- Prüfen Sie die Dolibarr-Logs auf Fehler

### Problem: Menüpunkt fehlt
**Lösung**:
- Prüfen Sie, ob der Benutzer das Menü **Bank** sieht; es braucht z. B. die Berechtigung *Bankkonten einsehen*
- **Kontoauszüge abgleichen** erscheint nur mit der gleichnamigen Berechtigung
- Modul deaktivieren und wieder aktivieren
- Überprüfen Sie die Menü-Konfiguration in der Modulklasse

## Support

Bei weiterhin bestehenden Problemen:
- Überprüfen Sie die Dolibarr-Logs
- Kontaktieren Sie den Systemadministrator
- Erstellen Sie ein Issue im GitHub-Repository
