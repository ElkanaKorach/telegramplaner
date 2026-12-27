# Änderungen

## 1.8.0

Livestreams und Veranstaltungen ankündigen – mit einer Nachricht, die herunterzählt, auch in weiteren Kanälen.

- Neu: **Livestreams** im Menü *Planen*. Planst du in Telegram einen Livestream im Kanal, erkennt der Planer das und postet eine **Countdown-Nachricht**: „Noch 2 Tage, 5 Std.“, bis eine Stunde vorher alle 5 Minuten aktualisiert, in der letzten Stunde minutengenau von Telegram selbst gezählt. Datum und Uhrzeit erscheinen bei allen in ihrer eigenen Zeitzone. Auf Wunsch angepinnt.
- Zum Start wird die Nachricht zu „🔴 Jetzt live“ (auch bei spontan gestarteten Livestreams), nach dem Ende zum Rückblick mit Dauer. Verschieben in Telegram verschiebt den Countdown, Löschen macht daraus „fällt aus“.
- Optional: Erinnerung am Vortag zu einer festen Uhrzeit und kurz vor dem Start; Aufräumen der Erinnerungen nach dem Start. Alle Texte änderbar, mit Vorschau und Platzhaltern.
- Livestreams auf YouTube & Co. von Hand eintragen – mit denselben Nachrichten und Knopf zum Link.
- Übersicht mit laufender Uhr, Ablauf, aktueller Nachricht und Knöpfen „Countdown jetzt posten“, „Jetzt live“, „Beenden“, „Absagen“.
- Neu: **Auch in anderen Kanälen ankündigen** – Countdown, Erinnerungen, Start und Rückblick erscheinen zusätzlich in ausgewählten Kanälen, mit fertigem Knopf zum Livestream bzw. zum Kanal (öffentlicher @Name oder Einladungslink). Für Livestreams aus Telegram, von Hand eingetragene Livestreams und Veranstaltungen.
- Neu: **Countdown für Veranstaltungen** im Veranstaltungs-Editor: angepinnte Countdown-Nachricht, „Jetzt geht’s los“ zum Beginn, Rückblick nach der Dauer, Erinnerung am Vortag und kurz vorher; Karte mit laufender Uhr und Ablauf. Leere Zeilen (ohne Ort, ohne Link) fallen weg.
- Neu: **Wiederkehrende Veranstaltungen** – täglich, wöchentlich, monatlich, jährlich oder nach Mondphase, mit fester Uhrzeit oder relativ zum Sonnenuntergang. Nach jedem Termin rücken Erinnerungen und Countdown zum nächsten weiter; der Rückblick nennt den nächsten Termin. Dauer je Veranstaltung einstellbar.
- Behoben: Das Selbst-Update ließ eine alte Kopie (`.telegramplaner-alt-…`) im Apps-Ordner liegen, wenn die App root gehörte (z. B. per FileZilla hochgeladen). Solche Kopien blockieren den Nextcloud-Updater. Jetzt verweigert das Selbst-Update in diesem Fall mit dem passenden `chown`-Befehl, räumt alte Kopien auf, soweit möglich, und meldet verbliebene unter *Verwaltung → Übersicht → Sicherheits- & Einrichtungswarnungen* mit dem Befehl zum Löschen.
- Behoben: Kanallisten hatten bei gleichen Namen keine feste Reihenfolge.
- Status-Chips sind unter neueren Nextcloud-Versionen (mit blasseren Signalfarben) wieder gut lesbar.

## 1.7.0

Biblischer Kalender, Auswertung und Website-Feed.

- Neu: **Neumond-Sichtung bestätigen.** Am Abend der Prognose fragt der Bot per Knopf, ob die erste Sichel gesehen wurde. „Ja“ löst Posts mit dem neuen Zeitplan *Nach der Sichtung* aus (sofort oder mit Abstand in Tagen und Uhrzeit), „Nein“ verschiebt die Frage auf den nächsten Abend. Bestätigen, nachtragen, zurücknehmen und Monat korrigieren auch in der App. Platzhalter `{bibl_monat}`, `{monatstag}`, `{sichtung_datum}`.
- Neu: **Zählung bis Schawuot** mit `{omer}`, `{omer_tag}`, `{omer_wochen}`, `{omer_rest}` und einem Knopf, der den täglichen Post für 50 Tage anlegt.
- Neu: **Wochenabschnitt** mit `{parascha}`, `{parascha_hebr}`, `{parascha_stellen}`, `{parascha_vers}`, `{parascha_datum}`, `{parascha_naechste}`. Leseplan je Kanal: üblicher Zyklus (außerhalb Israels oder in Israel) oder eigener Leseplan ab einem gewählten Sabbat mit eigenen Doppelabschnitten und Pausen.
- Neu: **Auswertung** – Abonnenten je Tag, Reaktionen je Post und Emoji, die stärksten Posts, Klicks und die beste Sendezeit (Wochentag × Tageszeit); Hinweis auf die beste Zeit im Post-Editor.
- Neu: **Klicks auf Knöpfe zählen** über eine kurze Weiterleitung (nur Anzahlen, keine Personendaten).
- Neu: **Feed für die Website** als JSON, RSS und als einbettbares Element `<nj-telegram-feed>`; Posts lassen sich einzeln ausnehmen.
- Neu: **Wochenbericht** per Telegram und/oder Nextcloud-Benachrichtigung.
- Folgeposts und Posts nach der Sichtung zeigen „Wartet“ statt „Abgeschlossen“.

## 1.6.0

Überarbeitete Oberfläche – ruhiger, übersichtlicher, in hellem und dunklem Design.

- Menü in drei Gruppen: Planen, Inhalte, Einrichten.
- Hinweisleiste in jeder Ansicht, wenn der Versand nicht läuft oder seit dem letzten Blick in den Verlauf Posts fehlgeschlagen oder verpasst sind; Zähler am Menüpunkt *Verlauf* und an *Demnächst* (überfällige Posts).
- *Demnächst* als Zeitleiste mit Heute / Morgen / Diese Woche / Nächste Woche / Monate, Abschnitt „Überfällig“ mit „Jetzt senden“, kompakte Sichel-Prognose zum Aufklappen.
- Neu: *Woche* – Kalender mit Stundenraster, Sonnenuntergang und Jetzt-Linie; einmalige Posts per Ziehen verschieben.
- *Alle Posts* als Karten mit Kanalfarbe, Textauszug, Vorschaubild, Termin in Worten und rotem „Überfällig“.
- *Verlauf* nach Tagen gruppiert; verpasste und fehlgeschlagene Einträge direkt senden oder neu planen.
- Verwaltung in Reitern (Versand, Updates, Agenten, Allgemein, Sicherung) mit Warnpunkt am Reiter *Versand*.
- Einheitliche Status-Chips, Karten und Filterleisten in allen Ansichten; feste Farbe je Kanal.

## 1.5.2

- Neu: *Versand* erkennt, wenn Cron zwar läuft, aber keine Hintergrundjobs ausführt. Häufigste Ursache seit Nextcloud 30: Im Cron-Eintrag steht etwas hinter `cron.php` (z. B. `cron.php /dev/null` ohne `>`). Nextcloud 30 liest das als Namen eines Jobs und führt nur diesen aus – meldet aber trotzdem „Cron lief vor wenigen Minuten“.

## 1.5.1

- Behoben: Ein einzelner Post, dessen Termin sich nicht berechnen ließ oder bei dem ein unerwarteter Fehler auftrat, konnte den gesamten Versand blockieren – jede Minute brach der Lauf an ihm ab, und alle späteren Posts blieben liegen, ohne Eintrag im Verlauf. Jetzt wird jeder Post für sich abgesichert und der fehlerhafte mit Meldung weitergeschoben bzw. angehalten.
- Behoben: Brach ein Versandlauf hart ab (z. B. Arbeitsspeicher voll), startete Nextcloud den Versand-Job erst nach 12 Stunden wieder, und die Versandsperre blieb eine Stunde belegt. Jetzt wird beides sofort freigegeben; ein neuer Wächter-Job prüft das zusätzlich alle 5 Minuten.
- Behoben: Fehler nach dem eigentlichen Senden (Verlauf, Folgeaufgaben) wurden als „Senden fehlgeschlagen“ gemeldet, obwohl die Nachricht in Telegram war.
- Wasserzeichen: Reicht der Arbeitsspeicher für ein großes Bild nicht, wird es ohne Wasserzeichen gesendet statt abzustürzen.
- Neu: *Verwaltung → Telegram-Planer → Versand* mit Zustand (Cron, letzter Lauf, überfällige Posts, letzter Abbruch) und „Reparieren“; dazu `occ telegramplaner:diagnose [--repair]`.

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
