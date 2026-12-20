# WP-mini-MCP

> **Nur für Tests. Nie produktiv einsetzen.**

Mini-Plugin für Test-WordPress-Installationen, bei denen der Webserver (z. B. Apache/FastCGI) den `Authorization`-Header verschluckt und Anwendungspasswörter deshalb mit 401 scheitern. Das Plugin liest stattdessen den eigenen Header **`X-FC-Token`** und meldet einen **festen, konfigurierbaren Benutzer** an. Es funktioniert für die REST-API und für den offiziellen [WordPress MCP-Adapter](https://github.com/WordPress/mcp-adapter), weil es über den Filter `determine_current_user` arbeitet. Getrennt vom FactChecker-Release.

## Sicherheitsmerkmale

- Das Token steht **nicht** in der Datenbank. In `wp-config.php` liegt nur der SHA-256-Hash; Vergleich per `hash_equals`.
- **Ohne gesetzte Konstante `WP_MINI_MCP_TOKEN_HASH` hat das Plugin keine Wirkung.**
- Nur über HTTPS (sonst 403).
- Abschaltbar per Konstante `WP_MINI_MCP_DISABLE`.
- Drosselung: nach 5 Fehlversuchen je IP 15 Minuten Sperre (HTTP 429).
- Benutzer mit `manage_options` (Administratoren) werden standardmäßig **abgelehnt**.
- Nur wenn der Header `X-FC-Token` gesendet wird, greift das Plugin; alles andere läuft unverändert.

## Einrichtung

1. **Benutzer anlegen** mit minimalen Rechten, z. B. Rolle „Mitarbeiter“ (Contributor) oder eine eigene Rolle nur mit den Rechten, die der Test braucht. Kein Administrator.
2. **Token und Hash erzeugen** (lokal):
   ```bash
   php bin/make-token.php
   ```
   oder:
   ```bash
   TOKEN=$(openssl rand -hex 32); echo "$TOKEN"; printf %s "$TOKEN" | sha256sum
   ```
   Das Token nur im Testclient speichern, niemals ins Repo oder in Chats.
3. **In `wp-config.php`** (vor `/* That's all, stop editing! */`):
   ```php
   define( 'WP_MINI_MCP_TOKEN_HASH', '<64-stelliger SHA-256-Hash>' );
   define( 'WP_MINI_MCP_USER', 'testbenutzer' ); // Login oder numerische ID
   ```
   Optional:
   ```php
   define( 'WP_MINI_MCP_DISABLE', true );             // Plugin abschalten
   define( 'WP_MINI_MCP_TRUST_PROXY_HTTPS', true );   // X-Forwarded-Proto: https vertrauen (Reverse-Proxy)
   define( 'WP_MINI_MCP_MAX_FAILS', 5 );
   define( 'WP_MINI_MCP_LOCK_SECONDS', 900 );
   define( 'WP_MINI_MCP_ALLOW_ADMIN', true );         // nur wenn wirklich nötig
   ```
4. **Plugin installieren**: `wp-mini-mcp.zip` aus dem [neuesten Release](https://github.com/ploeffler/wp-mini-mcp/releases/latest) hochladen und aktivieren.

## Benutzung

```bash
curl -H "X-FC-Token: $TOKEN" https://example.org/wp-json/wp/v2/users/me
```

Für den MCP-Adapter denselben Header an den MCP-Endpunkt senden (Client-Konfiguration: benutzerdefinierter Header `X-FC-Token`).

## Updates

In der Plugin-Liste gibt es neben dem Plugin den Link **„Nach Updates suchen“**. Er fragt das neueste GitHub-Release ab (Asset `wp-mini-mcp.zip`); neue Versionen erscheinen dann wie gewohnt als Update.

## Tests

```bash
php tests/run.php
```

Eigenständig, ohne WordPress-Testsuite (WP-Funktionen sind gestubbt). Geprüft werden Token, Hash, Drosselung, HTTPS, Header-Entfernung und Release-Parser.

## Release

`bin/build-zip.sh` baut `dist/wp-mini-mcp.zip`. Sobald auf `main` eine neue Versionsnummer liegt, legt der Workflow `release.yml` das Release `vX.Y.Z` samt ZIP automatisch an. Version dabei in `wp-mini-mcp/wp-mini-mcp.php` (Header und `WP_MINI_MCP_VERSION`) anheben.
