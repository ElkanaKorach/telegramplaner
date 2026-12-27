# Telegram-Planer für Nextcloud

Nextcloud-App, mit der Beiträge geplant und von einem Telegram-Bot automatisch in einen Kanal (oder eine Gruppe) gesendet werden.

- **Einmalig** zu einem festen Datum und einer Uhrzeit
- **Täglich**, jeden n-ten Tag
- **Wöchentlich** an ausgewählten Wochentagen, auch jede 2./3. Woche
- **Monatlich** am Tag X, am n-ten Wochentag (z. B. 1. Montag, letzter Freitag) oder am Monatsletzten
- **Jährlich** an einem Datum oder Wochentag im gewählten Monat
- **Mondphase**: Neumond, zunehmender Halbmond, Vollmond, abnehmender Halbmond, mit Tagesversatz (z. B. „1 Tag nach Neumond“)
- **Uhrzeit** fest, relativ zu Sonnenaufgang/-untergang am eigenen Standort (z. B. „Freitag, 10 Min. vor Sonnenuntergang“) oder bei Mondphasen zum exakten astronomischen Zeitpunkt
- Startdatum, Enddatum, Höchstzahl an Sendungen, Beschränkung auf bestimmte Monate, eigene Zeitzone je Post

**Vers des Tages und Zufall:** Verslisten liefern einen „Vers des Tages“, „Vers der Woche“ oder Verse der Reihe nach; Zufallssammlungen liefern Bilder oder Texte aus einem Nextcloud-Ordner oder einer Liste. Fester Text und wechselnde Teile lassen sich in einem Post kombinieren (siehe Abschnitt 7).

**Teamarbeit:** Kanäle lassen sich für Nextcloud-Gruppen oder einzelne Personen freigeben, ohne den Bot-Token weiterzugeben. Auf Wunsch gehen Posts erst nach einer Freigabe raus.

Weitere Funktionen: Text mit Telegram-Formatierung und Live-Vorschau, Bilder/Videos/Audio/Dokumente direkt aus den Nextcloud-Dateien, Platzhalter, stumm senden, anpinnen, Weiterleiten verhindern, mehrere Bots und Kanäle, Zeitleiste „Demnächst“ mit Mondphasen und Sonnenuntergang, Versandverlauf, automatische Wiederholversuche, Nachholfenster, Benachrichtigung bei Fehlern.

Voraussetzungen: Nextcloud 29–35, PHP 8.1 oder neuer, Hintergrundjobs im Modus **Cron**.

---

## 1. Installation

### Variante A: direkt von GitHub (empfohlen)

Als root auf dem Nextcloud-Server:

```bash
bash <(curl -fsSL https://raw.githubusercontent.com/ElkanaKorach/telegramplaner/main/scripts/install.sh)
```

Das Skript holt das neueste Release von GitHub, prüft die SHA-256-Prüfsumme, legt die App nach `custom_apps/` (sonst `apps/`), aktiviert sie, passt die Datenbank an und meldet fehlende PHP-Erweiterungen oder einen fehlenden Cronjob. Liegt Nextcloud nicht unter `/var/www/nextcloud`, den Pfad voranstellen: `NC=/pfad/zu/nextcloud bash <(curl …)`.

Danach gibt es **Updates per Knopf** (siehe Abschnitt 14).

### Variante B: Paket von Hand

1. Unter [Releases](https://github.com/ElkanaKorach/telegramplaner/releases) `telegramplaner-<Version>.tar.gz` herunterladen.
2. In den App-Ordner entpacken (meist `custom_apps/`, sonst `apps/`) und aktivieren:
   ```bash
   cd /var/www/nextcloud/custom_apps
   sudo -u www-data tar xzf /pfad/zu/telegramplaner-<Version>.tar.gz
   sudo -u www-data php /var/www/nextcloud/occ app:enable telegramplaner
   ```

Bei Nextcloud AIO liegt `custom_apps` im Container `nextcloud-aio-nextcloud` unter `/var/www/html/custom_apps`; `occ` heißt dort `php /var/www/html/occ`.

### Variante C: aus dem Quellcode bauen

```bash
npm ci
npm run build          # erzeugt js/telegramplaner-main.mjs, -admin.mjs und -files.mjs
scripts/package.sh     # optional: Paket nach dist/ mit Prüfsumme
```

## 2. Hintergrundjobs (wichtig)

Posts werden von einem Nextcloud-Hintergrundjob versendet. Damit das zuverlässig passiert:

1. *Verwaltung → Grundeinstellungen → Hintergrund-Aufgaben* auf **Cron** stellen.
2. System-Cronjob für den Webserver-Benutzer anlegen (`crontab -u www-data -e`):
   ```cron
   */5 * * * * php -f /var/www/nextcloud/cron.php > /dev/null 2>&1
   ```
   Wichtig: Hinter `cron.php` darf nichts außer der Umleitung stehen. Seit Nextcloud 30 gilt jedes weitere Wort als Name eines Jobs – `cron.php /dev/null` (ohne `>`) lässt dann *keinen* Hintergrundjob mehr laufen.

Posts gehen dann spätestens fünf Minuten nach dem geplanten Zeitpunkt raus. Für minutengenauen Versand zusätzlich:
```cron
* * * * * php /var/www/nextcloud/occ telegramplaner:dispatch > /dev/null
```
Doppelter Versand ist ausgeschlossen: Jeder Termin wird vor dem Senden in der Datenbank „beansprucht“, parallel laufende Prozesse überspringen ihn.

Ab Version 1.3 laufen zwei weitere Hintergrundjobs: jede Minute die **Wartung** (Antworten aus Telegram abholen, Countdowns aktualisieren, kurzlebige Posts löschen, Umfragen schließen) und stündlich die **Pflege** (Sicherung, Prüfung vor dem Senden, täglich Kanal-Prüfung und Leeren des Papierkorbs). Wer den minutengenauen Cronjob oben nutzt, ergänzt am besten:
```cron
* * * * * php /var/www/nextcloud/occ telegramplaner:maintenance > /dev/null
```

## 3. Bot und Kanal einrichten

1. In Telegram **@BotFather** öffnen, `/newbot` senden, Namen vergeben. Am Ende kommt der **Bot-Token** (`123456789:AA…`).
2. Den Kanal öffnen → *Verwalten → Administratoren → Administrator hinzufügen* → den Bot suchen und hinzufügen.
   Rechte: **Nachrichten senden**; zum Anpinnen zusätzlich **Nachrichten bearbeiten**.
3. In der App unter **Kanäle → Kanal hinzufügen** Token und Kanal eintragen:
   - öffentlicher Kanal: `@kanalname` oder `https://t.me/kanalname`
   - privater Kanal: numerische ID, beginnt mit `-100…`. Sie steht in Telegram Web (web.telegram.org/a) nach dem Öffnen des Kanals in der Adresszeile.
4. **Verbindung prüfen** zeigt Bot, Kanal und die Rechte des Bots. **Testnachricht** sendet eine kurze Probe.

Der Token wird mit dem Nextcloud-Schlüssel verschlüsselt gespeichert und nie wieder an den Browser ausgeliefert.

Für Gruppen mit Themen kann unter „Gruppe mit Themen“ die Themen-ID angegeben werden.

## 4. Im Team arbeiten

Kanäle gehören der Person, die sie angelegt hat (Eigentümer). Unter **Kanäle → Team** gibt der Eigentümer den Kanal für Gruppen oder Personen frei. Wer im Team ist, sieht den Kanal mit allen Posts, die gemeinsame Zeitleiste „Demnächst“ und den Verlauf. Der Bot-Token bleibt beim Eigentümer.

| | Mitarbeit | Freigeben | Eigentümer |
|---|:-:|:-:|:-:|
| Posts des Kanals sehen, anlegen, bearbeiten, pausieren | ✓ | ✓ | ✓ |
| Eigene Posts löschen | ✓ | ✓ | ✓ |
| Posts anderer löschen | | ✓ | ✓ |
| Posts freigeben oder ablehnen | | ✓ | ✓ |
| Sofort senden | nur ohne Freigabepflicht | ✓ | ✓ |
| Testnachricht senden | | ✓ | ✓ |
| Token, Kanal-Einstellungen, Team, Löschen, Übertragen | | | ✓ |

**Freigabe vor dem Senden** (Schalter in den Kanal-Einstellungen):
- Neue Posts und Änderungen am Inhalt, an der Datei, an den Optionen oder am Zeitplan durch Personen mit „Mitarbeit“ warten auf Freigabe. Eine Titeländerung oder Pausieren braucht keine.
- Personen mit „Freigeben“ bekommen eine Nextcloud-Benachrichtigung und finden alles unter **Zur Freigabe**. Beim Ablehnen ist eine Begründung Pflicht; die Autorin oder der Autor wird benachrichtigt.
- Was zum Termin nicht freigegeben ist, wird nicht gesendet. Das steht im Verlauf, und alle Beteiligten werden benachrichtigt. Der nächste Termin bleibt geplant.
- Änderungen durch Personen mit „Freigeben“ oder durch den Eigentümer gelten sofort als freigegeben.

**Fehler beim Versand** melden sich bei der Autorin oder dem Autor, beim Eigentümer und bei allen mit „Freigeben“.

**Dateien:** Eine angehängte Datei wird beim Senden aus den Nextcloud-Dateien der Person gelesen, die sie angehängt hat. Die anderen im Team müssen keinen Zugriff darauf haben.

**Eigentum übertragen:** im Team-Dialog unter „Eigentum übertragen“ oder per `occ telegramplaner:transfer-channel <kanal-id> <benutzer> [--keep]`. Wird ein Benutzer gelöscht, gehen seine Kanäle mit Team automatisch an die nächste Person mit „Freigeben“ (sonst an ein anderes Teammitglied). Kanäle ohne Team werden mit ihren Posts gelöscht. Posts, die er in fremden Kanälen angelegt hat, bleiben beim Team.

## 5. Standort für Sonnenzeiten

Für Zeitpläne relativ zu Sonnenauf- oder -untergang braucht die App einen Ort. Es gilt der erste vorhandene:
1. der Standort des Kanals (Kanal bearbeiten → „Standort für Sonnenzeiten“) – gilt für das ganze Team,
2. der persönliche Standort der Person, die den Post angelegt hat (**Einstellungen → Standort**),
3. der Standard-Standort unter *Verwaltung → Telegram-Planer*.

Beispiel Ehringshausen: Breite `50.6047`, Länge `8.3828`.

## 6. Platzhalter

Im Text eines Posts werden beim Senden ersetzt (bezogen auf den Termin und die Zeitzone des Posts):

| Platzhalter | Ergebnis |
|---|---|
| `{datum}` | 04.12.2026 |
| `{datum_lang}` | Freitag, 4. Dezember 2026 |
| `{wochentag}`, `{monat}`, `{jahr}` | Freitag, Dezember, 2026 |
| `{uhrzeit}` | Uhrzeit des Termins |
| `{sonnenaufgang}`, `{sonnenuntergang}` | am Termintag, z. B. 16:23 |
| `{sonnenuntergang_morgen}` | Sonnenuntergang am Folgetag |
| `{naechster_neumond}`, `{naechster_vollmond}` | Datum der nächsten Phase |
| `{naechster_neumond_zeit}`, `{naechster_vollmond_zeit}` | mit Uhrzeit |
| `{mondphase}` | z. B. „zunehmende Sichel“ |
| `{nr}` | laufende Nummer der Sendung |
| `{tage_bis:2027-04-01}` | Countdown in Tagen bis zu einem Datum |
| `{vers}` | Vers aus der Versliste des Posts mit Stelle und Übersetzung |
| `{vers_text}`, `{vers_stelle}`, `{vers_uebersetzung}` | nur Text, nur Stelle („Johannes 3,16“), nur Übersetzung |
| `{vers:Joh 3,16}`, `{vers_text:Ps 23,1-3}` | fester Vers, unabhängig von der Versliste |
| `{zufall}` | Text aus der Zufallssammlung des Posts |
| `{parascha}`, `{parascha_hebr}` | Wochenabschnitt des Sabbats am oder nach dem Sendetag, z. B. „Wajigasch“ / „ויגש“ (Leseplan je Kanal, siehe Abschnitt 13b) |
| `{parascha_stellen}`, `{parascha_vers}` | Umfang („1. Mose 44,18 – 47,27“) bzw. erster Vers aus der mitgelieferten Bibel |
| `{parascha_datum}`, `{parascha_naechste}` | Datum dieses Sabbats bzw. Abschnitt der Woche danach; `{parascha:israel}` erzwingt die Einteilung in Israel |
| `{omer}` | „Heute ist der 12. Tag der Zählung – das sind 1 Woche und 5 Tage.“ (Beginn am Kanal oder `{omer:2027-03-28}`) |
| `{omer_tag}`, `{omer_wochen}`, `{omer_rest}` | nur die Zahl, „1 Woche und 5 Tage“, Tage bis Schawuot |
| `{bibl_monat}`, `{monatstag}`, `{sichtung_datum}` | nach der letzten bestätigten Neumond-Sichtung: „10. Monat“, Tag im Monat, Abend der Sichtung |

## 7. Sammlungen: Vers des Tages und Zufall

Unter **Sammlungen** gibt es zwei Arten. Alle Benutzer der App können sie in ihren Posts verwenden; ändern können sie nur die Person, die sie angelegt hat, und Administratoren.

**Verslisten**
- Startlisten „Vers des Tages“ (366 Verse) und „Vers der Woche“ (52 Verse) mit einem Klick anlegen, oder eine eigene Liste füllen: Stelle eingeben (z. B. `1. Kor 13,4-7`), der Text wird nachgeschlagen.
- Im Post unter **Bausteine** die Liste wählen und, welcher Vers dran ist:
  - *Vers des Tages*: Nr. 1 am 1. Januar, Nr. 2 am 2. Januar … (Tag im Jahr)
  - *Vers der Woche*: Nr. 1 in Kalenderwoche 1 …
  - *Der Reihe nach*, *Zufällig ohne Wiederholung* (erst wenn alle dran waren, beginnt eine neue Runde), *Zufällig*
- „Mischen“ verteilt die Verse neu auf Tage und Wochen.

**Bibeltext**
- Mitgeliefert ist die **Lutherbibel 1912** (gemeinfrei). Ihre Verszählung entspricht der Schlachter-Bibel (z. B. Psalm-Überschriften als Vers 1, Mal 3,20).
- Die **Schlachter 2000** ist urheberrechtlich geschützt (© Genfer Bibelgesellschaft) und deshalb nicht enthalten. Eigene Texte daraus lassen sich je Vers eintragen oder importieren; in der Liste dann „Übersetzung eigener Texte: Schlachter 2000“ angeben. Für regelmäßiges Veröffentlichen in einem Kanal ist die Erlaubnis der Genfer Bibelgesellschaft nötig.
- Import: Textdatei (TXT/CSV, UTF-8) aus den eigenen Dateien, eine Zeile pro Vers, `Stelle;Text`. Ohne Text wird Luther 1912 verwendet; vorhandene Stellen bekommen den neuen Text. Aus einer Tabelle: Spalte A Stelle, Spalte B Text, „CSV (Semikolon)“ speichern.
  ```
  Joh 3,16;Text aus deiner Bibelausgabe
  Ps 23,1
  ```
- Export als CSV über das Menü der Liste.
- Bei festen Versen (`{vers:…}`) hat ein eigener Text Vorrang: zuerst aus der Versliste des Posts, dann aus jeder anderen Liste, sonst Luther 1912.

**Zufallssammlungen**
- *Ordner*: Bilder, Videos und Textdateien in einem Nextcloud-Ordner. Bild und Textdatei mit gleichem Namen gehören zusammen (`garten.jpg` + `garten.txt`). Neue Dateien sind sofort dabei. Der Ordner wird aus den Dateien der Person gelesen, die die Sammlung angelegt hat.
- *Liste*: kurze Texte, die direkt in der App geschrieben oder importiert werden (eine Zeile pro Text, `\n` für einen Zeilenumbruch).
- Auswahl: *Zufällig ohne Wiederholung* (Standard), *Zufällig* oder *Der Reihe nach*. Auch „Jetzt senden“ zählt mit.
- Ein Bild oder Video aus der Sammlung ersetzt die feste Datei des Posts; ein reiner Text-Eintrag lässt sie stehen.

**Aufbau des Posts:** Stehen `{zufall}` bzw. `{vers}` nicht im Text, werden Zufallstext und Vers unter dem festen Text angehängt. Beispiel für einen wöchentlichen Gruß vor Schabbat:

```
<b>Schabbat Schalom!</b>
{zufall}

<blockquote>{vers}</blockquote>
```

Im Verlauf steht bei jeder Sendung, welcher Vers und welcher Eintrag gesendet wurden.

## 8. Formatierung und Dateien

- Mit eingeschalteter **Formatierung** wird Telegram-HTML verwendet: `<b>`, `<i>`, `<u>`, `<s>`, `<a href="…">`, `<code>`, `<pre>`, `<blockquote>`, `<tg-spoiler>`. Andere Zeichen wie `<` oder `&` werden automatisch maskiert. Die Werkzeugleiste setzt die Tags (Strg+B/I/U, Strg+K für Links).
- Text: höchstens 4096 Zeichen. Mit Datei: bis 1024 Zeichen als Bildunterschrift, längerer Text wird als eigene Nachricht direkt nach der Datei gesendet.
- Dateien kommen aus den eigenen Nextcloud-Dateien. Die App merkt sich die Datei-ID, Verschieben oder Umbenennen schadet also nicht.
  Grenzen der Bot-API: Fotos 10 MB (größere werden als Datei gesendet), alles andere 50 MB. Mit einem eigenen `telegram-bot-api`-Server (Adresse in der Verwaltung eintragen) bis 2 GB.

## 9. Verhalten im Fehlerfall

- **Netzwerkfehler, Telegram überlastet (429/5xx):** neuer Versuch nach 1, 5, 15 … Minuten (Anzahl in der Verwaltung einstellbar).
- **Dauerhafte Fehler** (z. B. Bot aus dem Kanal entfernt, Datei gelöscht): Eintrag im Verlauf, Nextcloud-Benachrichtigung (siehe „Im Team arbeiten“), der Post bleibt für den nächsten Termin aktiv.
- **Server war aus:** Termine werden innerhalb des Nachholfensters (Standard 180 Min.) noch gesendet, ältere als „verpasst“ protokolliert.
- „Jetzt senden“ sendet sofort, ohne den Zeitplan zu verändern, und zählt nicht zur Höchstzahl.
- **Ein einzelner fehlerhafter Post hält nie die anderen auf:** Er wird mit Fehlermeldung im Verlauf weitergeschoben (lässt sich sein Termin nicht berechnen, wird er angehalten), alle übrigen gehen pünktlich hinaus.
- **Harter Abbruch** (z. B. PHP-Arbeitsspeicher voll, Server-Neustart mitten im Versand): Der Versand-Job und die Versandsperre werden sofort bzw. spätestens nach 15 Minuten wieder freigegeben – sonst würde Nextcloud den Job erst nach 12 Stunden erneut starten. Der betroffene Post bekommt einen Verlaufseintrag und eine Benachrichtigung.
- **Zu große Bilder für Wasserzeichen:** Reicht der Arbeitsspeicher nicht, wird das Bild ohne Wasserzeichen gesendet (mit Hinweis), statt den Versand abzubrechen.

### Es wird nicht gesendet – was tun?

*Verwaltung → Telegram-Planer → Versand* zeigt, ob Cron läuft, wann der Versand-Job zuletzt lief, ob er hängt und wie viele Posts überfällig sind. „Reparieren“ gibt einen hängenden Job frei bzw. legt einen fehlenden neu an. Im Terminal:

```bash
sudo -u www-data php occ telegramplaner:diagnose           # Zustand und fällige Posts
sudo -u www-data php occ telegramplaner:diagnose --repair  # hängenden Versand freigeben
```

Häufige Ursachen außerhalb der App: Der Cron-Eintrag übergibt `cron.php` ein Argument – etwa `php -f cron.php /dev/null 2>&1` statt `php -f cron.php > /dev/null 2>&1`. Seit Nextcloud 30 gilt jedes Argument als Job-Name, dann läuft *kein* Hintergrundjob mehr, obwohl Nextcloud „Cron lief vor 5 Minuten“ anzeigt (der Abschnitt *Versand* erkennt das). Außerdem: Hintergrundjobs stehen auf „AJAX“ statt „Cron“, der System-Cronjob fehlt nach einem Server-Umzug, oder nach dem Hochladen einer neuen Version per FTP wurde das Update in Nextcloud noch nicht ausgeführt (dann laufen *alle* Hintergrundjobs nicht, bis man die Nextcloud-Seite einmal als Administrator öffnet und „Update starten“ klickt).

## 10. Berechnungen

- **Mondphasen** nach Jean Meeus, *Astronomical Algorithms*, Kap. 49 (geprüft gegen PyEphem über 2000–2040, Abweichung unter 30 Sekunden). Maßgeblich für „Tag der Mondphase“ ist der Kalendertag, an dem die Phase in der Zeitzone des Posts eintritt.
- **Erste Mondsichel** nach dem Yallop-Kriterium (q-Wert) mit Mondposition nach Meeus Kap. 47; Klassen A–B gelten als mit bloßem Auge sichtbar. Wolken und Dunst bleiben unberücksichtigt.
- **Sonnenauf- und -untergang** nach den NOAA-Formeln mit Standardhorizont −0,833° (geprüft gegen Astral, Abweichung unter 30 Sekunden in mittleren Breiten). Geht die Sonne an einem Tag nicht auf oder unter (Polargebiete), gilt die eingetragene feste Uhrzeit.
- Sommer-/Winterzeit wird über die Zeitzone berücksichtigt. Liegt eine feste Uhrzeit in der Umstellungslücke (z. B. 02:30 am letzten Sonntag im März), wird eine Stunde später gesendet.

## 11. occ-Befehle

```bash
php occ telegramplaner:dispatch        # fällige Posts sofort senden
php occ telegramplaner:diagnose        # warum wird nicht gesendet? (--repair gibt Hängendes frei)
php occ telegramplaner:list            # alle Posts mit nächstem Termin
php occ telegramplaner:list -u jonathan
php occ telegramplaner:transfer-channel 3 anna --keep   # Kanal 3 an anna, bisheriger Eigentümer bleibt mit „Freigeben“
php occ telegramplaner:maintenance     # Telegram-Antworten abholen, Countdowns, Löschen, Umfragen
php occ telegramplaner:maintenance --hourly --daily   # zusätzlich Sicherung, Kanal-Prüfung, Papierkorb
php occ telegramplaner:update --check  # neue Version auf GitHub?
php occ telegramplaner:update          # auf die neueste Version aktualisieren
```

## 12. Verwaltung

*Verwaltung → Telegram-Planer*, in Reitern:
- **Versand:** Zustand prüfen, „Reparieren“, „Fällige Posts jetzt senden“ (ein roter Punkt am Reiter zeigt Probleme)
- **Updates:** aus GitHub (Abschnitt 14)
- **Agenten:** Schnittstelle (Abschnitt 15)
- **Allgemein:** Nachholfenster, Wiederholversuche, Aufbewahrung des Verlaufs, Standard-Standort, eigener Bot-API-Server, Rechtschreibprüfung
- **Sicherung:** automatische Sicherung, Gesamtexport und -import

Ein Reiter lässt sich direkt verlinken, z. B. `…/settings/admin/telegramplaner#updates`.

Die App lässt sich wie jede Nextcloud-App unter *Apps* auf bestimmte Gruppen beschränken. Die Personensuche im Team-Dialog beachtet die Freigabe-Einstellungen von Nextcloud (z. B. „Nur mit Mitgliedern der eigenen Gruppen teilen“).

## 13. Oberfläche (ab Version 1.6)

- **Menü in drei Gruppen:** *Planen* (Demnächst, Woche, Livestreams, Alle Posts, Zur Freigabe, Tagesvorschau, Verlauf, Auswertung), *Inhalte* (Biblischer Kalender, Vorlagen, Sammlungen, Veranstaltungen, Umfragen), *Einrichten* (Kanäle, Agenten).
- **Hinweisleiste:** Läuft der Versand nicht oder ist seit dem letzten Blick in den Verlauf etwas fehlgeschlagen oder verpasst worden, steht oben in jeder Ansicht ein Hinweis mit Sprung zum Verlauf (für Administratoren zur Verwaltung). Am Menüpunkt *Verlauf* zeigt eine Zahl, wie viele es sind.
- **Demnächst** als Zeitleiste: *Überfällig* (mit „Jetzt senden“), *Heute*, *Morgen*, *Diese Woche*, *Nächste Woche*, danach Monate. Jeder Termin mit Uhrzeit, Kanalfarbe, Textanfang und relativer Zeit („in 3 Std.“). Die Sichel-Prognose ist eine aufklappbare Zeile.
- **Woche:** Kalender mit Stundenraster, Sonnenuntergang als Linie und der aktuellen Uhrzeit. Einmalige Posts lassen sich per Ziehen auf einen anderen Tag oder eine andere Uhrzeit verschieben (15-Minuten-Schritte); gesendete und verpasste Posts der laufenden Woche sind mit eingezeichnet.
- **Alle Posts** als Karten: Kanalfarbe, Textauszug, Vorschaubild, Zeitplan, nächster Termin in Worten. Überfällige Posts sind rot markiert und lassen sich direkt senden.
- **Verlauf** nach Tagen gruppiert, mit Symbol je Ergebnis. Verpasste und fehlgeschlagene Sendungen lassen sich direkt „Jetzt senden“ oder „Erneut planen“.
- **Kanalfarben:** Jeder Kanal hat eine feste Farbe, die überall wiederkehrt (Listen, Woche, Vorschau).

## 13b. Neu in Version 1.7

**Biblischer Kalender** (Menü *Inhalte*) – je Kanal:

- **Neumond-Sichtung bestätigen.** Am Abend der Sichel-Prognose (einstellbar: bei Sonnenuntergang bis 2 Std. danach) fragt der Bot die zuständigen Personen in Telegram: „Ja, gesehen“ oder „Nein“. Bei „Ja“ gehen alle Posts mit dem Zeitplan *Nach der Sichtung* raus – sofort oder z. B. „am Tag danach, 08:00“. Bei „Nein“ fragt er am nächsten Abend wieder (höchstens 1–3 Abende), danach lässt sich die Sichtung in der App nachtragen. Gefragt werden der Eigentümer und alle mit dem Recht „Freigeben“ oder ausgewählte Personen; wer Telegram nicht verbunden hat, bekommt eine Nextcloud-Benachrichtigung. Die Monate werden mitgezählt (`{bibl_monat}`) und lassen sich korrigieren, z. B. für einen 13. Monat.
- **Zählung bis Schawuot.** Tag der ersten Zählung eintragen; `{omer}` zählt dann in allen Posts des Kanals. „Täglichen Post anlegen“ erzeugt einen Post für 50 Tage, 20 Minuten nach Sonnenuntergang (anpassbar).
- **Wochenabschnitt.** Leseplan wählen: *üblicher Zyklus* (außerhalb Israels oder in Israel – nachgebildet mit der festen jüdischen Kalenderrechnung, geprüft gegen die veröffentlichten Lesepläne) oder *eigener Leseplan* ohne festen Kalender: ab einem gewählten Sabbat Woche für Woche, mit selbst gewählten Doppelabschnitten und Pausen.

**Auswertung** (Menü *Planen*):

- Abonnenten je Tag (einmal täglich abgefragt) mit Kurve, Reaktionen je Post und je Emoji, die stärksten Posts, Klicks auf Knöpfe.
- **Beste Sendezeit:** durchschnittliche Reaktionen nach Wochentag und Tageszeit; im Post-Editor steht ein kurzer Hinweis darauf.
- Telegram liefert Bots keine Aufrufzahlen („👁“). Reaktionen bekommt der Bot nur als Administrator; in Kanälen sind sie anonym – gespeichert werden nur Anzahlen.

**Klicks zählen** (*Kanal → Optionen → Website und Klicks*): Links in Knöpfen führen über eine kurze Weiterleitung dieser Nextcloud (`…/apps/telegramplaner/l/…`). Gezählt wird nur die Zahl je Knopf und Tag. Die Nextcloud muss dafür aus dem Internet erreichbar sein; die Adresse wird beim Einschalten aus dem Browser übernommen.

**Feed für die Website** (ebenda): Die zuletzt gesendeten Posts als JSON, RSS oder als fertiges Element:

```html
<script src="https://cloud.example.org/index.php/apps/telegramplaner/feed/einbetten.js" defer></script>
<nj-telegram-feed src="https://cloud.example.org/index.php/apps/telegramplaner/feed/SCHLUESSEL/json" anzahl="5"></nj-telegram-feed>
```

Attribute: `anzahl`, `thema` (nur Posts mit diesem Thema), `schema="hell|dunkel|auto"`, `ohne-kopf`, `titel`. Farben per CSS: `--nj-braun`, `--nj-gold`, `--nj-creme`. Der Feed ist nur über die geheime Adresse erreichbar; einzelne Posts lassen sich im Editor mit „Nicht auf der Website zeigen“ ausnehmen.

**Wochenbericht** (*Einstellungen → Wochenbericht*): einmal in der Woche Abonnenten, Posts, Reaktionen, der beliebteste Post und Probleme – per Telegram und/oder als Nextcloud-Benachrichtigung.

## 13c. Neu in Version 1.8: Livestreams, Countdown für Veranstaltungen, wiederkehrende Veranstaltungen

Menü *Planen → Livestreams*. Du planst den Livestream wie gewohnt in Telegram, der Planer übernimmt die Ankündigungen.

**So geht’s**

1. Unter *Livestreams → Automatik je Kanal* bei einem Kanal „Einrichten“ und „In Telegram geplante Livestreams automatisch übernehmen“ einschalten. Der Bot muss Admin im Kanal sein.
2. In Telegram im Kanal auf den Kanalnamen tippen → „Livestream“ → „Livestream planen“ und die Startzeit wählen.
3. Beim nächsten Durchlauf (alle 5 Minuten) erscheint der Livestream in der Übersicht, und im Kanal steht die **Countdown-Nachricht**.

**Die Countdown-Nachricht** ist eine einzige Nachricht, die herunterzählt – keine Flut von Posts:

- „🔴 **Bibelabend live** · 📅 Mo., 28.12.2026, 19:30 Uhr · 📺 Live hier im Kanal · ⏳ **Noch 2 Tage, 5 Std.**“ mit Knopf „🔔 Zum Livestream“.
- Bis eine Stunde vorher passt der Planer den Text alle 5 Minuten an (Tage → Stunden → 5-Minuten-Schritte). In der letzten Stunde zählt Telegram selbst minutengenau („in 12 Minuten“), ohne dass die Nachricht bearbeitet werden muss.
- Datum und Uhrzeit zeigt Telegram allen Lesenden in ihrer eigenen Zeitzone und Sprache. Ältere Telegram-Apps sehen den deutschen Text.
- Auf Wunsch angepinnt (ohne Benachrichtigung). Zum Start wird daraus „🔴 Jetzt live“ mit „▶️ Jetzt zuschauen“, nach dem Ende ein Rückblick mit der Dauer; die Nachricht wird dann losgelöst.

**Was außerdem gesendet werden kann** (je Kanal ein- und ausschaltbar, Texte änderbar, mit Vorschau):

| Nachricht | Zeitpunkt |
|---|---|
| Countdown-Nachricht | sofort oder 1, 2, 3, 7, 14 bzw. 30 Tage vorher |
| Erinnerung am Vortag | zu einer festen Uhrzeit, z. B. 18:00 |
| Erinnerung kurz vorher | 1–180 Minuten vor dem Start |
| „Jetzt live“ | wenn der Livestream in Telegram startet – auch spontan gestartete |
| Rückblick | wenn er endet; Erinnerungen und „Jetzt live“ werden auf Wunsch gelöscht |

Platzhalter in den Texten: `{titel}`, `{countdown}`, `{beginn}`, `{datum}`, `{uhrzeit}`, `{minuten}`, `{dauer}`, `{link}`, `{wo}` („hier im Kanal“ bzw. in anderen Kanälen „im Kanal …“ mit Link), `{kanal}` und bei Veranstaltungen `{ort}` und `{naechstes}` (nächster Termin). Zeilen mit `{ort}`, `{link}` oder `{naechstes}` fallen weg, wenn es dazu nichts gibt.

**Verschieben und absagen:** Verschiebst du den Livestream in Telegram, zählt der Countdown zur neuen Zeit. Löschst du ihn dort, wird die Nachricht zu „❌ fällt aus“. Startet ein geplanter Livestream nicht, steht nach 4 Stunden nur noch Termin und Titel da.

**YouTube & Co.:** Mit „Livestream eintragen“ legst du einen Livestream von Hand an (Kanal, Titel, Datum, Uhrzeit, Dauer, Link). Es gelten dieselben Nachrichten; „Jetzt live“ kommt zur eingetragenen Zeit oder per Knopf, nach der Dauer der Rückblick (oder per „Beenden“).

**Übersicht:** Jeder Livestream zeigt eine laufende Uhr, den Ablauf (was gesendet ist, was noch kommt), die Nachricht so, wie sie gerade im Kanal steht, und Knöpfe für „Countdown jetzt posten“, „Jetzt live“, „Beenden“, „Bearbeiten“ und „Absagen“. Den Titel eines in Telegram geplanten Livestreams änderst du hier – Telegram überträgt keinen.

**Grenzen:** Bots können in Telegram selbst keinen Livestream anlegen oder starten; das geht nur in der Telegram-App. Für Bots mit Webhook funktioniert die Erkennung nicht (wie bei Freigabe per Knopf).

**Auch in anderen Kanälen ankündigen.** In den Livestream-Einstellungen eines Kanals, beim Eintragen von Hand und bei Veranstaltungen lassen sich weitere Kanäle anhaken (alle, in denen du mindestens „Bearbeiten“ darfst). Dort erscheinen dieselben Nachrichten – Countdown, Erinnerungen, Start und Rückblick, auf Wunsch angepinnt – mit einem fertigen Knopf: bei Livestreams „🔔 Zum Livestream“, bei Veranstaltungen „📢 Zu „Kanalname““. Der Link zum Kanal ist bei öffentlichen Kanälen `https://t.me/name`; bei privaten Kanälen trägst du einen Einladungslink ein. Wählst du einen Kanal wieder ab, werden die Nachrichten dort gelöscht. Der Bot des jeweiligen Kanals muss dort posten (und zum Anpinnen anheften) dürfen.

**Countdown für Veranstaltungen.** Im Veranstaltungs-Editor (*Inhalte → Veranstaltungen*) gibt es den Abschnitt *Countdown-Nachricht*: eine angepinnte Nachricht, die bis zum Beginn herunterzählt („📅 **Gemeindeabend** · 🗓 Mi., 30.12., 19:30 Uhr · 📍 Gemeindehaus · ⏳ **Noch 5 Tage, 3 Std.**“), zum Beginn „▶️ Jetzt geht’s los“ und nach der eingestellten Dauer einen Rückblick. Erinnerung am Vortag und kurz vorher sind wie bei Livestreams zuschaltbar; die bisherigen Erinnerungs-Posts („Eine Woche vorher“, „Am Vortag“ …) gibt es weiterhin. Ist der Countdown an, ist „Eine Woche vorher“ bei neuen Veranstaltungen zunächst aus, weil der Countdown diese Ankündigung übernimmt. Im Editor zeigt eine Karte mit laufender Uhr, was gesendet ist und was noch kommt; „Jetzt beginnen“, „Beenden“ und „Diesen Termin absagen“ gehen von Hand. Schaltest du den Countdown aus, werden geplante Countdown-Nachrichten wieder gelöscht.

**Wiederkehrende Veranstaltungen.** Unter *Termin* „Wiederholt sich“ wählen: täglich, wöchentlich (an bestimmten Wochentagen, auch jede 2. Woche), monatlich (am 1. oder am 2. Dienstag …), jährlich oder nach Mondphase – mit fester Uhrzeit oder relativ zu Sonnenauf- bzw. -untergang (z. B. „freitags 18 Minuten vor Sonnenuntergang“), auf Wunsch mit Enddatum oder Anzahl. Der Editor zeigt die nächsten Termine. Nach dem Ende eines Termins rückt die Veranstaltung zum nächsten weiter: Die Erinnerungs-Posts wandern mit, und der Countdown beginnt für den nächsten Termin neu (der Rückblick nennt mit `{naechstes}` den nächsten Termin). Erinnerungen, die für den ersten Termin schon zu spät sind, gelten ab dem folgenden. Ein einzelner Termin lässt sich absagen; danach geht es mit dem nächsten weiter.

## 13a. Neu in Version 1.3

**Telegram verbinden.** Unter *Einstellungen → Telegram-Benachrichtigungen* verbindet jede Person ihr Telegram-Konto mit dem Bot eines Kanals (Link öffnen, in Telegram „Starten“ tippen). Danach kommen Hinweise zu Freigaben, Kommentaren und Kanalproblemen auch als Telegram-Nachricht. Unter Freigabe-Anfragen stehen die Knöpfe **Freigeben** und **Ablehnen**; nach „Ablehnen“ fragt der Bot nach dem Grund. Die App holt die Antworten jede Minute selbst ab (`getUpdates`) – eine öffentliche Adresse oder ein Webhook ist nicht nötig. Ist für einen Bot ein Webhook eingerichtet, meldet die Kanal-Prüfung das.

**Freigabe in Stufen.** Im Team-Dialog eines Kanals mit Freigabepflicht lassen sich bis zu fünf Stufen anlegen, z. B. „Inhaltliche Prüfung“ und „Vorstand“. In jede Stufe kommen Personen oder Gruppen mit der Rolle „Freigeben“. Der Eigentümer kann jede Stufe freigeben.

**Kanal-Optionen** (Kanäle → Optionen):
- *Fußzeile*: fester Abschluss mit Text und Knöpfen; im Post einzeln abschaltbar.
- *Bibelstellen*: „Joh 3,16“ wird zum Link auf bibleserver.com (Übersetzung wählbar) oder auf eine eigene Adresse mit `{buch}`, `{kapitel}`, `{vers}`.
- *Bilder und Anpinnen*: Wasserzeichen (am besten PNG mit Transparenz) auf jedes Foto und Versbild; beim Anpinnen den vorherigen von der App angepinnten Post lösen.
- *Wertetabelle*: CSV-, Excel- oder OpenDocument-Datei mit Name in Spalte A und Wert in Spalte B; im Post `{wert:Spendenstand}`.
- *Themenverzeichnis*: angepinnter Inhaltsverzeichnis-Post mit Links, der sich nach jedem Post mit Themen selbst aktualisiert.
- *Kanal-Prüfung*: täglich Token, Admin-Rechte und Webhook; bei Problemen eine Benachrichtigung.
- *Jahresarchiv*: alle gesendeten Posts eines Jahres als PDF (Emojis werden weggelassen).

**Im Post-Editor:** Umfrage oder Quiz statt Nachricht; Knöpfe; Versbild aus einer Ordner-Sammlung mit Hintergründen; Reihe („Teil 3 von 8“, `{teil}`, `{vorheriger_teil}`); Themen; „Im Kanal löschen nach …“ (Telegram erlaubt Bots das Löschen nur innerhalb von 48 Stunden); „Bewährten Post wiederholen“; Countdown `{countdown:schabbat}`, `{countdown:2027-04-01 18:00}` oder `{countdown:ereignis}`, der sich im gesendeten Post laufend aktualisiert; Zeitplan „Nach einem Post“ für Folgeposts; „Vor dem Senden prüfen“ (Kanal, leere Platzhalter, Länge, Datei, tote Links, häufige Tippfehler); Kommentare; frühere Fassungen; Warnung, wenn jemand anderes den Post gerade geöffnet hat.

**Weitere Platzhalter:** `{sonnenuntergang:Jerusalem}`, `{sonnenaufgang:Berlin}` (eigene Orte unter *Einstellungen → Orte*), `{sichel}`, `{tage_seit:2027-01-01}`, `{vers2}` (Doppelvers), `{vers_luecken}`, `{vers_anfang}` (Merkvers), `{ereignis…}`.

**Sammlungen:** Startliste „Doppelvers“ (53 Paare aus Tanach und Neuem Testament), Modus „Merkvers“ (Montag/Dienstag vollständig, Mittwoch/Donnerstag mit Lücken, ab Freitag nur der Anfang), Versverlauf je Liste mit Sortierung „am längsten nicht gesendet“.

**Neue Bereiche:** *Tagesvorschau* (Kanal an einem Tag als Chatverlauf), *Veranstaltungen* (Assistent für Erinnerungen), *Vorlagen* (Felder `[[Thema]]`, `[[Referent]]`, `[[Datum]]`), *Umfragen* (Ergebnisse, CSV, Ablage unter `Telegram-Planer/Umfragen`), *Papierkorb* (30 Tage). In *Alle Posts* gibt es „Aus Tabelle importieren“ für die Jahresplanung (Vorlage im Dialog). Der *Verlauf* ist im Volltext durchsuchbar, auch über die Nextcloud-Suche.

**Nextcloud-Dateien:** Rechtsklick auf eine Datei → *Als Telegram-Post planen* öffnet einen neuen Post mit dieser Datei.

**Verwaltung:** optionaler LanguageTool-Server für die Rechtschreibprüfung (der Text wird dorthin gesendet); automatische Sicherung als JSON in die Dateien eines Administrators; Gesamtexport und -import für einen Serverumzug. Für den Umzug den Export **mit Passwort** erstellen und beim Import „Posts zunächst pausieren“ anlassen, bis der alte Server abgeschaltet ist.

## 14. Updates aus GitHub

*Verwaltung → Telegram-Planer → Updates* zeigt die installierte und die neueste Version auf GitHub samt Versionshinweisen.

- **Nach Updates suchen** fragt GitHub sofort ab; sonst sucht die App einmal täglich und benachrichtigt alle Administratoren einmal je neuer Version (abschaltbar).
- **Auf x.y.z aktualisieren** lädt das Release-Paket, prüft die SHA-256-Prüfsumme, prüft App-ID, Version sowie die passenden Nextcloud- und PHP-Versionen, tauscht den App-Ordner aus und führt die Datenbank-Anpassungen aus – genauso wie Nextcloud es bei Apps aus dem App Store macht. Schlägt etwas fehl, wird die bisherige Version zurückgelegt.
- Im Terminal: `sudo -u www-data php occ telegramplaner:update` (mit `--check` nur nachsehen).

Der Webserver muss im Ordner `apps` bzw. `custom_apps` schreiben dürfen – das verlangt Nextcloud ohnehin. Der App-Ordner selbst darf auch `root` gehören (etwa nach dem Hochladen per FileZilla): Die alte Fassung bleibt dann beim ersten Update als versteckter Ordner `.telegramplaner-alt-…` liegen und kann von Hand gelöscht werden. Fehlt das Recht, nennt die Verwaltung den passenden `chown`-Befehl.

Das Repository lässt sich mit `occ config:app:set telegramplaner update_repo --value=besitzer/repo` ändern.

### Neue Version veröffentlichen

1. Version in `appinfo/info.xml` und `package.json` erhöhen, Abschnitt in `CHANGELOG.md` ergänzen.
2. Committen und pushen.
3. Release anlegen, entweder auf github.com unter *Releases → Draft a new release* mit dem neuen Tag `v1.4.1` und *Publish release*, oder per git:
   ```bash
   git tag v1.4.1 && git push origin v1.4.1
   ```
4. Der Workflow `.github/workflows/release.yml` baut die Oberfläche, packt `telegramplaner-1.4.1.tar.gz` mit Prüfsumme und hängt beides an das Release (Versionshinweise aus `CHANGELOG.md`). Nach etwa zwei Minuten bietet jede installierte App das Update an.

Passt der Tag nicht zur Version in `appinfo/info.xml`, bricht der Workflow ab und es entsteht kein Paket.

## 15. Agenten-Schnittstelle

Programme wie KI-Assistenten („Agenten“) können über eine Schnittstelle im Telegram-Planer arbeiten: Posts entwerfen, zur Prüfung einreichen oder – wenn ausdrücklich erlaubt – selbst planen und senden.

### Einschalten (Verwaltung)

*Verwaltung → Telegram-Planer → Agenten-Schnittstelle*:

- **Einschalten** (Standard: aus).
- **Wer darf Agenten anlegen?** Gruppen auswählen; leer = nur Administratoren. Wer die Gruppe verlässt, dessen Agenten hören sofort auf zu arbeiten.
- **Berechtigungen, die Agenten bekommen dürfen.** Was hier fehlt, verlieren auch bestehende Zugänge sofort (z. B. „Sofort senden“ für alle sperren).
- **Nur über HTTPS** (empfohlen) und **längste Gültigkeit** eines Zugangs (Standard 365 Tage).
- **Alle Agenten sofort sperren** – Notbremse, ohne Passwortabfrage.

### Zugang anlegen

Im Telegram-Planer unter *Agenten → Neuer Agent*: Name, Berechtigungen, Kanäle, Ablaufdatum; unter „Weitere Schutzmaßnahmen“ erlaubte IP-Adressen, Anfragen pro Minute, neue Posts pro Tag und der Ordner für Dateien. Zum Speichern fragt Nextcloud noch einmal nach dem Passwort. Der Schlüssel (`tgpa_…`) wird **nur einmal** angezeigt; gespeichert wird nur sein Prüfwert.

| Berechtigung | Bedeutung |
|---|---|
| Lesen | Posts, Termine, Sammlungen und Verlauf der freigegebenen Kanäle ansehen |
| Entwürfe anlegen | Posts als Entwurf anlegen und eigene Entwürfe ändern – ein Entwurf wird nie gesendet, bis ein Mensch ihn aktiviert |
| Zur Prüfung einreichen | Kanal mit Freigabe: der Post wartet auf Freigabe. Sonst bleibt er Entwurf und die Verantwortlichen werden benachrichtigt |
| Dateien hochladen | Bilder und Dateien in den eigenen Ordner des Agenten laden und anhängen (nur aus diesem Ordner) |
| Eigene Posts löschen | Posts dieses Agenten in den Papierkorb legen |
| Direkt planen *(ohne Prüfung)* | Posts gleich aktiv planen; in Kanälen ohne Freigabe werden sie ungeprüft gesendet |
| Sofort senden *(ohne Prüfung)* | Eigene Posts sofort senden – nie, solange ein Post auf Freigabe wartet |

### Was immer gilt

- Ein Agent handelt im Namen der Person, der der Zugang gehört, und kann **nie mehr als sie** – verliert sie einen Kanal, verliert ihn auch der Agent.
- Er arbeitet nur in den Kanälen seines Zugangs und ändert oder löscht **nur Posts, die er selbst angelegt hat**.
- Er **gibt nie frei**: In Kanälen mit Freigabe wartet jeder Post eines Agenten auf einen Menschen – auch wenn die Person dahinter selbst freigeben dürfte. Ändert er einen freigegebenen Post, muss er erneut freigegeben werden.
- Entwürfe sind unter *Alle Posts → Entwürfe* zu finden; im Post steht „Geprüft – aktivieren“ (bei Freigaberecht: „aktivieren und freigeben“).
- Schutz: Schlüssel mit 256 Bit Zufall, nur als SHA-256 gespeichert; Ablaufdatum; IP-Liste; Anfragen- und Tageslimit; Nextcloud-Bremse gegen das Ausprobieren von Schlüsseln; HTTPS-Pflicht; Protokoll jeder Anfrage (90 Tage) mit IP-Adresse; Zugänge gelöschter Personen werden entfernt.

### Für Entwickler

Adresse: `https://<nextcloud>/index.php/apps/telegramplaner/api/agent/v1` – Beschreibung als OpenAPI 3.1 unter `…/openapi.json`. Anmeldung mit `Authorization: Bearer tgpa_…` (oder `X-Agent-Key`).

```bash
# Wer bin ich, was darf ich?
curl -H "Authorization: Bearer $KEY" https://cloud.example.org/index.php/apps/telegramplaner/api/agent/v1/me

# Entwurf anlegen
curl -X POST -H "Authorization: Bearer $KEY" -H "Content-Type: application/json" \
  -d '{"channelId": 1, "content": "<b>Schabbat Schalom</b>", "schedule": {"type": "weekly", "weekdays": [5], "time": "18:00"}}' \
  https://cloud.example.org/index.php/apps/telegramplaner/api/agent/v1/posts

# Zur Prüfung einreichen
curl -X POST -H "Authorization: Bearer $KEY" https://cloud.example.org/index.php/apps/telegramplaner/api/agent/v1/posts/42/submit
```

Endpunkte: `GET /me`, `GET /channels`, `GET /collections`, `GET|POST /posts`, `GET|PUT|PATCH|DELETE /posts/{id}`, `POST /posts/{id}/submit`, `POST /posts/{id}/send`, `POST /preview`, `GET /upcoming`, `GET /log`, `POST /media`. Fehler kommen als `{"error": "code", "message": "…"}` mit passendem HTTP-Status (401, 403, 409, 422, 429).

## Update von einer älteren Version

Ab Version 1.4 per Knopf (Abschnitt 14). Ältere Installationen einmal mit dem Befehl aus Abschnitt 1 aktualisieren; Kanäle, Posts und Einstellungen bleiben erhalten. Version 1.2 legt die Tabellen `oc_tgp_collections` und `oc_tgp_items` an, Version 1.3 unter anderem `oc_tgp_comments`, `oc_tgp_versions`, `oc_tgp_trash`, `oc_tgp_polls`, `oc_tgp_events` und `oc_tgp_templates`, Version 1.5 `oc_tgp_agent_keys` und `oc_tgp_agent_log`.

## Aufbau

```
appinfo/        info.xml, routes.php
.github/        Release-Workflow (Paket mit Prüfsumme bei jedem Tag v*.*.*)
scripts/        install.sh (Installation von GitHub), package.sh (Paket bauen)
lib/
  Schedule/     Zeitplan-Engine, Mondphasen, Sonnenzeiten (ohne Nextcloud-Abhängigkeiten)
  Telegram/     Bot-API-Client, HTML-Bereinigung
  Service/      Posts, Kanäle, Team-Rechte, Versand, Sammlungen und Bausteine, Benachrichtigungen, Platzhalter, Dateien, Einstellungen
  Bible/        Bibelstellen lesen, mitgelieferter Text (Luther 1912)
  Db/           Entities und Mapper (oc_tgp_*)
  Controller/   JSON-Endpunkte
  Vendor/       tFPDF (LGPL) für das Jahresarchiv
data/           Luther 1912 (bible/), Startlisten (verses/), DejaVu-Schriften (fonts/)
  BackgroundJob/ Versand (jede Minute geprüft), Bereinigung des Verlaufs
src/            Oberfläche (Vue 3, @nextcloud/vue 9)
js/             gebaute Oberfläche (nur im Release-Paket, nicht im Repository)
```

Lizenz: AGPL-3.0-or-later (siehe `LICENSE`). Mitgeliefert: Lutherbibel 1912 (gemeinfrei), DejaVu-Schriften (siehe `data/fonts/unifont/LICENSE-DejaVu.txt`), tFPDF 1.34 (LGPL).
