# Production Readiness

Der Release ist erst freigabefähig, wenn Code-Gates, Staging-Validierung und Betriebsfreigabe gemeinsam grün sind.

## Freigaberegel

Ein Release- oder Deployment-PR bleibt bis zum Abschluss aller externen Gates als **Draft** bestehen. Diese Gates liegen in der Betriebsverantwortung und dürfen nicht durch CI allein als erledigt markiert werden. Die Nachweise müssen außerhalb des Repositorys gespeichert und dem Freigabeverantwortlichen zugeordnet werden können; das Repository enthält weder Credentials noch Produktions-Attestierungen.

Der Produktionsbetreiber ist verantwortlich für:

- Produktions-HTTPS, Domain und WordPress-Konstanten.
- SMTP-Konfiguration außerhalb des Repositorys und kontrollierten Zustelltest.
- GitHub-Repository und Token außerhalb des Repositorys sowie einen Issue/PR/Kommentar/Patch-Roundtrip.
- Isolierten Backup-Restore im Staging-Ziel.
- E2E-Lauf des Release-Kandidaten im Staging-Ziel.
- Dokumentierte menschliche Freigabe.

Erst nach dokumentiertem Nachweis darf das jeweilige Attest in der Zielumgebung gesetzt und der PR aus Draft genommen werden.

## 1. Code und Artefakte

1. Arbeitsbaum bereinigen und Änderungen in einen Release-PR überführen.
2. `php scripts/check-phpcs-baseline.php` und `php vendor/bin/phpunit --configuration phpunit.xml` ausführen.
3. Isolierten All-Plugins-Lauf ausführen: `THEMISDB_E2E_ALL_PLUGINS=1 THEMISDB_E2E_PROJECT=... bash tests/e2e/run.sh`.
4. Release-Tag setzen und ZIP-/Update-Metadaten validieren.

## 2. Staging

1. Datenbank- und Plugin-Backup auslösen.
2. Backup-Chain prüfen und ZIP in eine isolierte Datenbank wiederherstellen.
3. Alle Plugin-Migrationen in Staging ausführen.
4. GitHub-Bridge mit Staging-Token testen:
   - Issue erzeugen
   - PR aus vorhandenem Testbranch erzeugen
   - Kommentar/Review/Patch synchronisieren
   - Deduplizierung prüfen
5. Kunden- und Adminpfade mit realer Domain und HTTPS testen.
6. Mail-Zustellung an eine kontrollierte Mailbox prüfen.

## 3. Freigabe-Atteste

Der Deployment-Prozess setzt die folgenden Variablen **ausschließlich in der Zielumgebung** und nur nach dokumentierter Prüfung:

- `THEMISDB_PRODUCTION_MAIL_VERIFIED`
- `THEMISDB_PRODUCTION_RESTORE_VERIFIED`
- `THEMISDB_PRODUCTION_E2E_VERIFIED`
- `THEMISDB_PRODUCTION_GITHUB_ROUNDTRIP_VERIFIED`
- `THEMISDB_PRODUCTION_RELEASE_APPROVED`

Werte und Geheimnisse gehören ausschließlich in die Zielumgebung, nie in Repository, Optionen-Export, CI-Log oder Release-Dokumentation.

## 4. Preflight

```bash
php scripts/production-preflight.php /path/to/wordpress/wp-load.php
```

Der Befehl liefert Exitcode `0` nur bei vollständig grüner Staging-/Produktionskonfiguration. JSON-Ausgabe ist mit `--json` verfügbar.

## 5. Zahlungsmodus

Bis Stripe/PayPal/Worldline vollständig mit Webhooks, Signaturprüfung, Idempotenz und Provider-Sandboxtests implementiert sind, bleibt produktiv ausschließlich **Rechnungs-/Banküberweisung** auswählbar. Unfertige Adapter dürfen niemals als zahlungsbereit markiert werden.

## 6. Systemgrenzen

Support und Order bleiben getrennte Plugins und Datendomänen. GitHub Bridge ist ausschließlich die gemeinsame Infrastruktur für authentifizierte GitHub-Vorgänge; sie übernimmt weder Ticketbesitz noch Persistenz von Support oder Order.

Ein gestapelter Build-Fulfillment-Release ist erst nach dem Basis-Release freizugeben. Dafür müssen das reale Build-Repository, Workflow und Ref, der Callback-Secret in beiden Zielsystemen, externer Artefaktspeicher und ein vollständiger Lizenz-zu-Download-Roundtrip separat nachgewiesen sein.
