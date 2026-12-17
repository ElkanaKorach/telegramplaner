# Änderungen

## 1.5.0

- Agenten-Schnittstelle: Programme wie KI-Assistenten können Posts entwerfen, zur Prüfung einreichen, Dateien hochladen und – wenn ausdrücklich erlaubt – planen und senden. Beschreibung als OpenAPI 3.1.
- Zugänge mit fein einstellbaren Berechtigungen (Lesen, Entwürfe, Einreichen, Dateien, Löschen, Direkt planen, Sofort senden), Kanälen, Ablaufdatum, IP-Liste sowie Anfragen- und Tageslimit; Schlüssel nur einmal sichtbar und nur als Prüfwert gespeichert; Anlegen und Ändern nur mit Passwortbestätigung.
- Ein Agent kann nie mehr als die Person hinter ihm, ändert nur eigene Posts und gibt nie selbst frei: In Kanälen mit Freigabe wartet jeder Agenten-Post auf einen Menschen.
- Verwaltung: Schnittstelle ein/aus, erlaubte Gruppen und Berechtigungen, HTTPS-Pflicht, längste Gültigkeit, Übersicht aller Zugänge und Notbremse.
- Protokoll jeder Agenten-Anfrage (90 Tage), Bremse gegen das Ausprobieren von Schlüsseln, Benachrichtigung beim Einreichen.
- Entwürfe von Agenten erscheinen unter „Alle Posts → Entwürfe“; im Post „Geprüft – aktivieren (und freigeben)“.
- Update per Knopf braucht nur noch Schreibrechte im Ordner `apps` – es klappt jetzt auch, wenn die App von Hand (z. B. per FileZilla als root) hochgeladen wurde, ganz ohne Konsole.

## 1.4.0

- Updates direkt aus GitHub: In der Verwaltung unter „Telegram-Planer → Updates“ zeigt die App die neueste Version samt Hinweisen und aktualisiert sich mit einem Klick. Das Paket wird per SHA-256 geprüft, App-ID und passende Nextcloud- und PHP-Version werden kontrolliert; schlägt etwas fehl, bleibt die bisherige Version aktiv.
- Tägliche Suche nach neuen Versionen mit Benachrichtigung an die Administratoren (abschaltbar).
- Neuer Befehl `occ telegramplaner:update` (mit `--check` nur prüfen).
- Installationsskript `scripts/install.sh`: holt das neueste Release direkt auf den Server.
- Release-Workflow für GitHub: Ein Tag `vX.Y.Z` baut das Paket mit Prüfsumme und veröffentlicht es.
- Lizenztexte für AGPL und die mitgelieferten DejaVu-Schriften ergänzt.

## 1.3.0

- Telegram-Benachrichtigungen fürs Team, Freigeben und Ablehnen per Knopf in Telegram, mehrstufige Freigabe, Kommentare, Warnung bei gleichzeitigem Bearbeiten.
- Änderungsverlauf und Papierkorb (30 Tage), Prüfung vor dem Senden (tote Links, leere Platzhalter, Tippfehler).
- Umfragen und Quiz mit Auswertung in Nextcloud, Knöpfe, Kanal-Fußzeile, Bibelstellen-Links, Wasserzeichen, Versbild.
- Countdown, der sich im gesendeten Post aktualisiert; kurzlebige Posts löschen; alten angepinnten Post lösen.
- Reihen mit „Teil 3 von 8“ und Rückverweis, Themenverzeichnis, bewährte Posts wiederholen, Folgeposts.
- Doppelvers, Merkvers mit Lückentext, Versverlauf je Liste.
- Tagesvorschau als Chatverlauf, Veranstaltungs-Assistent, Vorlagen mit Eingabefeldern, Jahresplanung per CSV.
- Werte aus einer Tabelle, Sonnenzeiten mehrerer Orte, Sichtbarkeit der ersten Mondsichel.
- Volltextsuche im Verlauf und in der Nextcloud-Suche, „Als Telegram-Post planen“ in den Nextcloud-Dateien.
- Tägliche Kanal-Prüfung, Jahresarchiv als PDF, Sicherung in die Nextcloud-Dateien, Gesamtexport und -import.

## 1.2.0

- Verslisten (Vers des Tages, Vers der Woche, der Reihe nach) mit Lutherbibel 1912 und Zufallssammlungen aus Ordnern oder Listen.

## 1.1.x

- Teamarbeit: Kanäle für Gruppen und Personen freigeben, Freigabe vor dem Senden, Kompatibilität mit Nextcloud 29.

## 1.0.0

- Erste Version: Posts planen (einmalig, wiederkehrend, nach Mondphasen und Sonnenzeiten) und per Bot senden.
