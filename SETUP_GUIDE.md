# BankImport Modul - Setup-Symbol aktivieren

## Problem: Kein Zahnrad-Symbol auf der Modulseite

Dolibarr zeigt das Zahnrad-Symbol (⚙️) für die Konfiguration nur bei einem aktivierten Modul. Fehlt es, ist das Modul nicht aktiviert oder seine Dateien sind unvollständig oder veraltet.

## Lösung: Modul aktivieren

1. Gehen Sie zu **Setup** → **Module/Applications**
2. Suchen Sie nach **"BankImport"** in der Liste
3. Klicken Sie auf **"Aktivieren"** neben dem BankImport-Modul

Nach der Aktivierung sollte das **Zahnrad-Symbol (⚙️)** neben dem Modulnamen erscheinen.

## Was das Zahnrad-Symbol bietet

Das Zahnrad-Symbol führt zur Konfigurationsseite des Moduls, wo Sie finden:

### Modul-Informationen
- **Autor**: Tilo Thiele
- **Lizenz**: MIT

Die installierte Version steht in der Modulliste, nicht auf dieser Seite.

### Konfiguration
- **Maximale Dateigröße**: 10 MB
- **Unterstützte Kodierungen**: UTF-8, ISO-8859-1
- **CSV-Trennzeichen**: Semikolon (;)
- **Eingebettete Gebühren als separate Zeile ausweisen**: Ja/Nein (Standard: Nein)
- **Modus je Bankkonto**: ohne gewählten Modus ist kein Import möglich, siehe [INSTALL.md](INSTALL.md)

### Features
- Import von CSV-Dateien (camt.052 v8 Format)
- Unterstützung für verschiedene Kodierungen
- Automatische Duplikat-Erkennung
- Validierung der CSV-Daten
- Mehrsprachige Unterstützung
- Sichere Implementierung

### Systemanforderungen
- PHP 8.0 oder höher
- Dolibarr 24.0.2 oder höher
- Aktiviertes Bank-Modul

## Alternative: Direkter Zugriff

Falls das Zahnrad-Symbol immer noch nicht erscheint, können Sie auch direkt zur Konfigurationsseite navigieren:

```
https://ihre-dolibarr-domain.com/custom/bankimport/admin/setup.php
```

## Häufige Probleme

### Problem: Zahnrad-Symbol erscheint nicht nach Aktivierung
**Lösung**:
- Prüfen Sie, ob das Modul in der Liste als aktiviert erscheint
- Prüfen Sie, ob alle Dateien des Moduls kopiert wurden
- Seite neu laden

### Problem: "Zugriff verweigert" auf Konfigurationsseite
**Lösung**:
- Stellen Sie sicher, dass Sie als Administrator angemeldet sind
- Ist Ihr Benutzer mit einem Geschäftspartner verknüpft? Solche Benutzer weist das Modul auf allen Seiten ab, auch Administratoren: entfernen Sie die Verknüpfung in der Benutzerkarte oder verwenden Sie ein Administratorkonto ohne Geschäftspartner
- Überprüfen Sie die Dateiberechtigungen

### Problem: Modul kann nicht aktiviert werden
**Lösung**:
- Überprüfen Sie die PHP-Version (mindestens 8.0)
- Überprüfen Sie die Dolibarr-Version (mindestens 24.0.2); auf einer älteren Version lehnt Dolibarr die Aktivierung mit einer Meldung ab
- Prüfen Sie die Dolibarr-Logs auf Fehler

## Technische Details

Dolibarr liest die Konfigurationsseite bei jedem Aufruf der Modulliste aus der Modulklasse:

```php
$this->config_page_url = array('setup.php@bankimport');
```

Diese Zeile teilt Dolibarr mit, dass das Modul eine Konfigurationsseite hat, die über `admin/setup.php` erreichbar ist.

## Support

Bei weiterhin bestehenden Problemen:
- Überprüfen Sie die Dolibarr-Logs
- Stellen Sie sicher, dass alle Dateien korrekt kopiert wurden
- Kontaktieren Sie den Systemadministrator
