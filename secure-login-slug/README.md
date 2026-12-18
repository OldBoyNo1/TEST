# Secure Login Slug

Eigenentwicklung als Ersatz für das Plugin **WPS Hide Login**.

## Was es macht

- Die Anmeldung läuft über eine eigene URL, z. B. `https://example.com/mein-login/`.
- `wp-login.php`, `wp-login`, `wp-register.php` sowie (ohne Multisite) `wp-signup.php` und `wp-activate.php` liefern die **normale 404-Seite des Themes**.
- `wp-admin/` liefert für nicht angemeldete Besucher ebenfalls die 404-Seite. WordPress leitet also nicht mehr auf die Login-Seite weiter und verrät die geheime URL nicht.
- Die eingebauten WordPress-Kurzlinks `/login`, `/admin` und `/dashboard` sind abgeschaltet.
- Alle von WordPress erzeugten Links (Login, Logout, Passwort vergessen, Registrierung, Reset-Links in E-Mails, Weiterleitungen) zeigen automatisch auf die neue URL.
- Optional werden Unbefugte nicht auf die 404-Seite, sondern auf eine eigene Seite umgeleitet.
- Funktioniert mit und ohne „schöne“ Permalinks (ohne: `https://example.com/?mein-login`).
- `admin-ajax.php`, `admin-post.php`, Cron und WP-CLI funktionieren weiter. Formulare für passwortgeschützte Beiträge (`wp-login.php?action=postpass`) funktionieren ebenfalls.

## Umstieg von WPS Hide Login

1. Den Ordner `secure-login-slug/` nach `wp-content/plugins/` kopieren.
2. **Secure Login Slug** aktivieren. Der Login-Slug und die Umleitung aus WPS Hide Login werden dabei automatisch übernommen (Optionen `whl_page` / `whl_redirect_admin`). Die Login-URL bleibt also gleich.
3. **WPS Hide Login** deaktivieren und löschen. Solange beide aktiv sind, erscheint ein Warnhinweis.

Ohne vorherige WPS-Einstellung wird bei der Aktivierung ein zufälliger Slug wie `login-ab12cd` erzeugt und im Admin-Hinweis angezeigt.

## Einstellungen

Unter **Einstellungen → Allgemein**, Abschnitt „Secure Login Slug“:

| Feld | Bedeutung |
|---|---|
| Login-URL | Der Slug der neuen Login-Seite. Reservierte Namen (`wp-admin`, `admin`, `dashboard`, …) und Slugs, die schon eine Seite oder ein Beitrag nutzt, werden abgelehnt. |
| Umleitung für Unbefugte | Leer = 404-Seite. Sonst wird auf `https://example.com/<slug>/` umgeleitet. |

## Notfall: Login-URL vergessen

In `wp-config.php` eintragen:

```php
define( 'SLS_DISABLE', true );   // Schutz aus, wp-login.php funktioniert wieder
```

oder die URL fest vorgeben:

```php
define( 'SLS_LOGIN_SLUG', 'mein-login' );
```

Alternativ das Plugin-Verzeichnis per FTP umbenennen.

## Hinweise

- **Multisite** wird nur eingeschränkt unterstützt (pro Site, keine netzwerkweite Einstellung).
- Plugins oder Themes, die `wp-login.php` fest im Code verlinken, statt `wp_login_url()` zu verwenden, zeigen auf die 404-Seite.
- Ein Caching-Plugin oder CDN sollte die Login-URL nicht cachen. Die meisten schließen `wp-login.php` aus, kennen den neuen Slug aber nicht. Den Slug dann manuell vom Cache ausschließen.
- Beim Deinstallieren (Löschen im Backend) werden die Optionen entfernt.

## Getestet

Mit WordPress 7.3-alpha (SQLite), PHP 8.3, Block-Theme (Twenty Twenty-Five) und klassischem Theme (Twenty Twenty-One):
404 für alle Standard-Login- und Admin-Pfade, Login/Logout über den neuen Slug, Zugriff auf wp-admin nach dem Login, Reset- und Registrierungs-Links, passwortgeschützte Beiträge, die Umleitungsoption, Betrieb ohne schöne Permalinks, die Validierung der Einstellungen und die Migration von WPS Hide Login.
