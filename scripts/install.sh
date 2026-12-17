#!/usr/bin/env bash
# Telegram-Planer direkt aus GitHub installieren oder aktualisieren.
# Als root auf dem Nextcloud-Server ausführen:
#   bash <(curl -fsSL https://raw.githubusercontent.com/ElkanaKorach/telegramplaner/main/scripts/install.sh)
# Liegt Nextcloud woanders:  NC=/pfad/zu/nextcloud bash <(curl …)
# Danach gibt es Updates per Knopf unter Verwaltung > Telegram-Planer.
set -euo pipefail

REPO=${TP_REPO:-ElkanaKorach/telegramplaner}
API=${TP_API:-https://api.github.com}
NC=${NC:-/var/www/nextcloud}
APP=telegramplaner
FORCE=${FORCE:-0}

[ "$(id -u)" = "0" ] || { echo "FEHLER: Bitte als root ausführen."; exit 1; }
[ -f "$NC/occ" ] || { echo "FEHLER: Nextcloud nicht gefunden unter $NC (mit NC=/pfad angeben)."; exit 1; }
command -v php >/dev/null || { echo "FEHLER: php nicht gefunden."; exit 1; }
WEBUSER=$(stat -c %U "$NC/config/config.php")
if [ "$WEBUSER" = "root" ]; then
	occ() { php "$NC/occ" "$@"; }
	als_web() { sh -c "$1"; }
else
	occ() { su -s /bin/sh "$WEBUSER" -c "php '$NC/occ' $*"; }
	als_web() { su -s /bin/sh "$WEBUSER" -c "$1"; }
fi

if occ status 2>/dev/null | grep -q 'maintenance: true'; then
	echo "FEHLER: Nextcloud ist im Wartungsmodus. Erst beenden: sudo -u $WEBUSER php $NC/occ maintenance:mode --off"
	exit 1
fi

TMP=$(mktemp -d)
ALT=""
ZIEL=""
fertig=0
aufraeumen() {
	if [ "$fertig" != "1" ] && [ -n "$ALT" ] && [ -d "$ALT" ]; then
		rm -rf "${ZIEL:?}/$APP"
		mv "$ALT" "$ZIEL/$APP"
		occ maintenance:mode --off > /dev/null 2>&1 || true
		echo "Die vorherige Version wurde zurückgelegt, Nextcloud läuft normal weiter."
	elif [ -n "$ALT" ] && [ -d "$ALT" ]; then
		rm -rf "$ALT"
	fi
	rm -rf "$TMP"
}
trap aufraeumen EXIT

echo "== Telegram-Planer aus github.com/$REPO =="
curl -fsSL -H 'Accept: application/vnd.github+json' -H 'User-Agent: telegramplaner-install' \
	"$API/repos/$REPO/releases/latest" -o "$TMP/release.json" \
	|| { echo "FEHLER: GitHub ist nicht erreichbar oder es gibt noch kein Release."; exit 1; }
read -r TAG PKG_URL SUM_URL < <(php -r '
	$d = json_decode(file_get_contents($argv[1]), true);
	$tag = (string)($d["tag_name"] ?? "");
	$name = "telegramplaner-" . ltrim($tag, "vV") . ".tar.gz";
	$pkg = $sum = "-";
	foreach ((array)($d["assets"] ?? []) as $a) {
		if (($a["name"] ?? "") === $name) { $pkg = $a["browser_download_url"]; }
		if (($a["name"] ?? "") === $name . ".sha256") { $sum = $a["browser_download_url"]; }
	}
	echo ($tag ?: "-"), " ", $pkg, " ", $sum, "\n";' "$TMP/release.json")
VERSION=${TAG#v}
[[ "$VERSION" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || { echo "FEHLER: Unerwartete Versionsnummer '$TAG'."; exit 1; }
[ "$PKG_URL" != "-" ] && [ "$SUM_URL" != "-" ] || { echo "FEHLER: Das Release $TAG enthält noch kein Paket mit Prüfsumme. Bitte in ein paar Minuten erneut versuchen."; exit 1; }
PKG="telegramplaner-$VERSION.tar.gz"

INSTALLIERT=$(occ config:app:get $APP installed_version 2>/dev/null || true)
echo "Neueste Version: $VERSION${INSTALLIERT:+, installiert: $INSTALLIERT}"
if [ -n "$INSTALLIERT" ] && [ "$FORCE" != "1" ] && \
	php -r 'exit(version_compare($argv[1], $argv[2], ">") ? 1 : 0);' "$VERSION" "$INSTALLIERT"; then
	echo "Bereits auf dem neuesten Stand. (Neu installieren: FORCE=1 voranstellen.)"
	fertig=1
	exit 0
fi

curl -fsSL "$PKG_URL" -o "$TMP/$PKG"
curl -fsSL "$SUM_URL" -o "$TMP/$PKG.sha256"
( cd "$TMP" && sha256sum -c "$PKG.sha256" > /dev/null ) || { echo "FEHLER: Prüfsumme stimmt nicht. Abbruch."; exit 1; }
echo "Paket geladen und Prüfsumme bestätigt."

mkdir "$TMP/neu"
tar xzf "$TMP/$PKG" -C "$TMP/neu" --no-same-owner
grep -q "<id>$APP</id>" "$TMP/neu/$APP/appinfo/info.xml" || { echo "FEHLER: Das Paket ist kein Telegram-Planer."; exit 1; }

# Zielordner: dort, wo die App schon liegt, sonst custom_apps (falls vorhanden) oder apps
if [ -d "$NC/custom_apps/$APP" ]; then ZIEL=$NC/custom_apps
elif [ -d "$NC/apps/$APP" ]; then ZIEL=$NC/apps
elif [ -d "$NC/custom_apps" ]; then ZIEL=$NC/custom_apps
else ZIEL=$NC/apps; fi

# Neue Version erst neben die alte legen (gleiches Dateisystem), dann tauschen
NEU_DIR="$ZIEL/.$APP-neu-$$"
cp -a "$TMP/neu/$APP" "$NEU_DIR"
chown -R "$WEBUSER:$WEBUSER" "$NEU_DIR"
if [ -d "$ZIEL/$APP" ]; then
	ALT="$ZIEL/.$APP-alt-$$"
	mv "$ZIEL/$APP" "$ALT"
fi
mv "$NEU_DIR" "$ZIEL/$APP"
# Damit das Update per Knopf den App-Ordner austauschen darf
if ! als_web "test -w '$ZIEL'"; then
	chown "$WEBUSER:$WEBUSER" "$ZIEL"
	echo "Hinweis: $ZIEL gehört jetzt $WEBUSER, damit Updates per Knopf möglich sind."
fi
echo "Installiert nach $ZIEL/$APP"

if [ -n "$INSTALLIERT" ]; then
	occ upgrade || true
fi
if [ "$(occ config:app:get $APP enabled 2>/dev/null || true)" != "yes" ]; then
	occ app:enable $APP || true
fi
AKTIV=$(occ config:app:get $APP enabled 2>/dev/null || true)
NEU=$(occ config:app:get $APP installed_version 2>/dev/null || true)
if [ "$AKTIV" != "yes" ] || [ "$NEU" != "$VERSION" ]; then
	echo "FEHLER: Die App ist nicht aktiv oder nicht auf $VERSION (aktiv: $AKTIV, Version: $NEU). Bitte die Ausgabe oben schicken."
	exit 1
fi
fertig=1
echo "Aktiv: Telegram-Planer $NEU"

BILDER=$(als_web "php -r 'echo function_exists(\"imagettftext\") ? \"ja\" : \"nein\";'")
ZIP=$(als_web "php -r 'echo class_exists(\"ZipArchive\") ? \"ja\" : \"nein\";'")
[ "$BILDER" = "ja" ] || echo "HINWEIS: PHP-GD mit FreeType fehlt (Versbild, Wasserzeichen): apt install php-gd && systemctl reload apache2"
[ "$ZIP" = "ja" ] || echo "HINWEIS: PHP-Zip fehlt (Wertetabelle als .xlsx/.ods): apt install php-zip && systemctl reload apache2"

occ telegramplaner:maintenance --hourly --daily > /dev/null 2>&1 || echo "HINWEIS: Erste Wartung fehlgeschlagen (siehe Nextcloud-Protokoll)."

MODUS=$(occ config:app:get core backgroundjobs_mode 2>/dev/null | tr -dc 'a-z' || true)
[ "${MODUS:-ajax}" = "cron" ] || echo "ACHTUNG: Hintergrundjobs stehen auf '${MODUS:-ajax}'. In Nextcloud unter Verwaltung > Grundeinstellungen auf 'Cron' stellen."
if ! crontab -u "$WEBUSER" -l 2>/dev/null | grep -q 'cron.php' && ! grep -rqs 'cron.php' /etc/cron.d /etc/crontab; then
	echo "ACHTUNG: Kein Cronjob für Nextcloud gefunden."
fi
echo "Fertig. Künftige Updates: Verwaltung > Telegram-Planer > „Auf … aktualisieren“."
