# Isolierter Kundenweg

`run.sh` startet eine neue WordPress-7.1.5-Installation mit eigener MariaDB,
Pulse und den Plugins Order Request und Support Portal. Es werden nur
synthetische Daten und `.invalid`-Adressen verwendet. Ein Test-MU-Plugin
faengt `wp_mail` in der Testdatenbank ab; der WordPress-Container haengt
ausschliesslich an einem internen Docker-Netzwerk. Der vorgeschaltete
Proxy bindet nur an `127.0.0.1`. Die Tests pruefen Netzwerkisolierung,
Mailcapture und eine zufaellige Datenbankidentitaet, bevor sie schreiben.

Voraussetzungen: Docker Compose, Node.js, die installierten Repository-
Abhaengigkeiten und Playwright Chromium. Unter Git Bash:

```bash
THEMISDB_E2E_PROJECT=themisdb-e2e-mein-eindeutiger-test bash tests/e2e/run.sh
```

Der Projektname darf noch keine Compose-Container, -Netzwerke oder -Volumes
haben. Optional legt `THEMISDB_E2E_PORT` den freien Loopback-Port fest.
Mit `THEMISDB_E2E_ALL_PLUGINS=1` kopiert der CLI-Container alle im Repository
erkannten Plugin-Verzeichnisse in die isolierte Installation und aktiviert
sie gemeinsam. Dadurch wird der identische Kundenweg als Integrationslast mit
allen Repository-Plugins geprueft. Der CI-E2E-Job setzt diese Option fuer
jeden Lauf.
Das Skript entfernt beim Beenden nur das neu angelegte Testprojekt inklusive
seiner Testdaten; bestehende WordPress-Installationen bleiben unangetastet.

Der Test verwendet echte Browserinteraktionen und WordPress-AJAX: Produkt,
Warenkorb, Checkout, ausstehende Zahlung und Lizenz, Ablehnung der Anmeldung
vor Freigabe, interne Zahlungsbestaetigung, Einmal-Link zur Lizenzwieder-
herstellung, Lizenzlogin und Supportticket. Die Zahlungsbestaetigung erfolgt
ueber die reale PHP-Managermethode in der Testdatenbank, nicht durch einen
externen Zahlungsanbieter; ihre Wiederholung darf keine weitere Lizenzmail
ausloesen. Die Test-Mailbox speichert Anhaenge vor dem Loeschen der temporaeren
Dateien. Geprueft werden Bestell-, Rechnungs- und Vertragsmail mit PDF sowie
die Lizenzmail mit JSON-Anhang, Empfaenger und ausgewaehlte Dokumentdaten.
Der im Container verwendete einfache PDF-Fallback wird auf mehrseitige
Vertraege einschliesslich der Unterschriftensektion geprueft.

Fehlende Recovery-Zuordnungen erhalten dieselbe oeffentliche Antwort wie
gueltige Anfragen und senden keine Mail. Das Logout im Kundensitzungsmodus
entfernt Cookie und Zugriff auf bestehende Tickets.

Der alternative Kunden-Cookie-Modus wird mit zwei getrennten Browserkontexten
geprueft: manipulierte Kundendaten und noch ausstehende Lizenzen werden
abgewiesen, Kunde B kann Tickets von Kunde A weder lesen noch auflisten, und
die Sperrung einer Lizenz beendet bestehende Sitzungen beim naechsten Request.
Ticket- und Lifecycle-AJAX nutzen dieselbe serverseitige Lizenzpruefung wie
WordPress-Benutzerkonten. Ein Lifecycle-Antrag wird nur fuer die im
Kundenkontext gespeicherte Lizenz erstellt; ein zweiter Kunde sieht ihn weder
beim Lesen noch in seiner eigenen Liste.

Offene Tickets koennen im Portal beantwortet werden. Der reale Browserlauf
prueft das Antwortformular, die serverseitige Eigentuemerkontrolle und dass ein
Fremdkunde dieselbe Ticket-ID weder lesen noch mit einer Antwort beschreiben
kann. Geschlossene Tickets verlieren im Frontend das Antwortformular und werden
auch bei direktem AJAX-Aufruf serverseitig abgewiesen. Der Runner wartet vor WP-CLI auf `wp-config.php` und die WordPress-Dateien,
damit ein schneller Proxy keine unvollstaendige Image-Initialisierung meldet.

Die All-Plugin-Matrix prueft zusaetzlich die WordPress-Besitzgrenzen: Pulse
rendert den Login nur ueber den Support-Shortcode, der Contact-AJAX wird vom
Support-Plugin bedient, Honeypots erzeugen keine Tickets, gueltige Anfragen
werden rate-limitiert, und die Plugins liefern ihre eigenen Basisklassen/CSS
auch mit aktiviertem Theme.
Die Matrix aktiviert dabei auch Architecture, Downloads, Formula, Query
Playground, Compendium, Feature Matrix, Docker, Wiki, Gallery, Release
Timeline, Taxonomy, TCO, Test Dashboard und Podcast Player mit plugin-eigener
Basispraesentation. AI-Co-Author-Synchronisierung gehoert zum Quality-Meter-
Plugin; das Theme darf Plugin-Assets weder ausblenden noch deren Markup
unterdruecken.
In der All-Plugin-Matrix prueft der Query Playground seine Read-only-Policy
gegen Kommentare, CTEs, Multi-Statements und Prozeduraufrufe. Public Release-,
Dashboard- und Download-Endpunkte begrenzen Eingaben und akzeptieren nur
konfigurierte Repositories bzw. reale Release-Assets.
Lizenzportal, Engagement und Quality Feedback werden als Missbrauchsgrenzen
geprueft: Lizenzdateien verlangen eine vorhandene Kunden-ID, Engagement ist an
einen signierten Visitor-Nachweis und Post/Event-Deduplizierung gebunden,
Feedback verlangt einen postgebundenen Nonce und zaehlt Korrekturen nur einmal.
Gallery-Importe akzeptieren kurzlebige, benutzergebundene Provider-Tokens; eine
erneute Verwendung oder eine URL ausserhalb der Provider-Allowlist scheitert.
Das Supportportal zeigt serverseitig berechnete Statussummen und bietet
clientseitige Suche sowie Statusfilter ausschliesslich ueber die bereits fuer
den aktuellen Kunden freigegebenen Tickets. Ein eigener Filter-Leerzustand
bleibt tastatur- und screenreaderfreundlich.
Der Lizenzkonfigurator stellt je Edition Vergleichsmerkmale dar, bietet
vollstaendige Tastaturauswahl, meldet Auswahl und Gesamtpreis als Live-Status
und bleibt auf Mobilgeraeten im normalen Dokumentfluss, damit Preisboxen keine
Module oder Supporttabelle ueberlagern.

Dies ist keine Pruefung der rechtlichen oder steuerlichen Vollstaendigkeit,
des PDF-Layouts oder aller Vorlagenvarianten. Versandzustellung, echte
Bankzahlungen, Provider-Webhooks, Parallelitaet und weitere aktive
Produktionsplugins sind nicht Bestandteil dieses Tests.

Der Workflow `Build & Test` verlangt fuer Releases sowohl PHPUnit als auch
diesen E2E-Test. PHPUnit startet die vorhandenen PHP-Tests isoliert in
Unterprozessen. PHPCS prueft die bestehenden Order- und Support-Includes mit
WordPress Coding Standards gegen `tests/phpcs-baseline.json`: Pro Datei,
Fehlertyp und Regel darf die Anzahl nicht steigen. Die Baseline enthaelt
umfangreiche bestehende Abweichungen und ist keine Freigabe dieser Befunde;
eine gleichzeitig entfernte und hinzugefuegte Meldung derselben Kategorie
bleibt bei diesem zaehlerbasierten Verfahren unentdeckt. Plattformabhaengige
Zeilenenden sind von der PHPCS-Pruefung ausgenommen. Ein bewusster Abbau
der Altlast erfordert eine entsprechend reduzierte Baseline. Code-Coverage
wird derzeit nicht ermittelt.
