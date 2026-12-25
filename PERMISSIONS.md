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
4. Aktivieren Sie die Berechtigung **"Bankauszüge importieren"** (Import; für neue Benutzer nicht voreingestellt) und, für Konten im Modus Abgleichen, **"Kontoauszüge abgleichen"** (Abgleich-Ergebnis lesen, Dateien laden, Entscheidungen erfassen und widerrufen, Bankposten, Konten und geladene Dateien über die Lese-Schnittstelle `ReconcileReadApi` für andere Module; für neue Benutzer nicht voreingestellt) sowie, für den EBICS-Empfang, **"Kontoauszüge über EBICS abholen"** (Abholung anfordern, empfangene Pakete verarbeiten; nur zusammen mit "Kontoauszüge abgleichen" nutzbar, weil der Abschnitt auf derselben Seite steht; für neue Benutzer nicht voreingestellt)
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
4. **Berechtigung erteilt?** Keine Berechtigung des Moduls ist voreingestellt. Administratoren erhalten alle bei der Aktivierung; allen anderen Benutzern müssen sie erteilt werden.
5. **Externer Benutzer?** Ein Benutzer, der mit einem Geschäftspartner verknüpft ist (Kunden- oder Lieferantenzugang), wird auf allen Seiten des Moduls abgewiesen, auch wenn er die Berechtigung hat oder Administrator ist.
6. **Mehrere Einheiten (Multicompany)?** Rechte gelten je Einheit: erteilen Sie sie in der Einheit, in der der Benutzer arbeitet.

Die Berechtigungsprüfung im Code darf nicht abgeschaltet werden: sie schützt die Bankbuchungen.

## Wer darf importieren? Berechtigungen nach einer Aktualisierung prüfen

Frühere Versionen gaben *Bankauszüge importieren* jedem Benutzer, der nach der Aktivierung des Moduls angelegt wurde. Die Aktualisierung entzieht niemandem etwas: prüfen Sie einmal selbst, wer die Berechtigung noch braucht.

1. Das Modul nach dem Kopieren der neuen Dateien deaktivieren und wieder aktivieren, mit Multicompany in jeder Einheit, die es verwendet. Erst dann erhalten neue Benutzer die Berechtigung nicht mehr; erteilte Berechtigungen bleiben dabei erhalten.
2. In der Datenbank nur lesend abfragen, wer sie hat (das Präfix `llx_` anpassen; `104001` ist *Bankauszüge importieren*, `104002` *Kontoauszüge abgleichen*, `104003` *Kontoauszüge über EBICS abholen*):

   ```sql
   SELECT r.entity, u.login, u.statut AS aktiv, u.fk_soc AS geschaeftspartner, 'Benutzer' AS erteilt
   FROM llx_user_rights r JOIN llx_user u ON u.rowid = r.fk_user
   WHERE r.fk_id = 104001
   UNION ALL
   SELECT r.entity, u.login, u.statut, u.fk_soc, g.nom
   FROM llx_usergroup_rights r
   JOIN llx_usergroup g ON g.rowid = r.fk_usergroup
   JOIN llx_usergroup_user m ON m.fk_usergroup = g.rowid
   JOIN llx_user u ON u.rowid = m.fk_user
   WHERE r.fk_id = 104001
   ORDER BY login;
   ```

   Ohne Datenbankzugang: jeden Benutzer öffnen, Tab **Berechtigungen**, Abschnitt **BankImport**.
3. Nicht mehr benötigte Berechtigungen beim Benutzer oder bei der genannten Gruppe ausschalten. Ein Eintrag mit `geschaeftspartner` ist ein externer Zugang: das Modul weist ihn ab, die Berechtigung kann weg.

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
