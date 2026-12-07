# Production Readiness

Der Release ist erst freigabefähig, wenn Code-Gates, Staging-Validierung und Betriebsfreigabe gemeinsam grün sind.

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

Der Deployment-Prozess setzt nur nach dokumentierter Prüfung:

```text
THEMISDB_PRODUCTION_MAIL_VERIFIED=1
THEMISDB_PRODUCTION_RESTORE_VERIFIED=1
THEMISDB_PRODUCTION_E2E_VERIFIED=1
THEMISDB_PRODUCTION_GITHUB_ROUNDTRIP_VERIFIED=1
THEMISDB_PRODUCTION_RELEASE_APPROVED=1
```

Geheimnisse gehören ausschließlich in die Zielumgebung, nie in Repository, Optionen-Export oder Release-Dokumentation.

## 4. Preflight

```bash
php scripts/production-preflight.php /path/to/wordpress/wp-load.php
```

Der Befehl liefert Exitcode `0` nur bei vollständig grüner Staging-/Produktionskonfiguration. JSON-Ausgabe ist mit `--json` verfügbar.

## 5. Zahlungsmodus

Bis Stripe/PayPal/Worldline vollständig mit Webhooks, Signaturprüfung, Idempotenz und Provider-Sandboxtests implementiert sind, bleibt produktiv ausschließlich **Rechnungs-/Banküberweisung** auswählbar. Unfertige Adapter dürfen niemals als zahlungsbereit markiert werden.
