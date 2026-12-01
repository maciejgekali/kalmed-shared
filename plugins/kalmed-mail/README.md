# KAL-Med Mail

Wtyczka WordPress: wysyła pocztę strony przez Microsoft 365 (Microsoft Graph) z jednej wskazanej skrzynki. Wspólna dla kalmed.co.uk i Apteki KAL-Med; w sklepie ma zastąpić WP Mail SMTP Pro.

## Po co

Serwer wysyłający pocztę funkcją `mail()` podszywa się pod domenę, której nie obsługuje. Przy polityce DMARC `p=reject` takie wiadomości są odrzucane bez śladu. Wiadomość oddana Microsoft 365 wychodzi z prawdziwej skrzynki firmy.

## Jak działa

1. `wp_mail()` przygotowuje wiadomość jak zawsze (Contact Form 7, WooCommerce, WordPress niczego nie zmieniają).
2. Wtyczka podmienia obiekt wysyłający WordPressa na własny (`Graph_Mailer`) i tuż przed wysyłką ustawia skrzynkę nadawczą.
3. Wiadomość idzie jako JSON do `POST /users/{skrzynka}/sendMail`. Odpowiedź 202 oznacza, że Microsoft ją przyjął.
4. Wynik trafia do dziennika (bez danych osobowych) i wraca do wywołującego jako `true` albo `false`.

Gdy wysyłka jest wyłączona albo ustawienia są niepełne, wtyczka niczego nie dotyka.

## Pliki

| Plik | Co zawiera |
|---|---|
| `kalmed-mail.php` | nagłówek, wersja, wczytanie plików |
| `includes/class-settings.php` | ustawienia, szyfrowanie hasła aplikacji, przypisanie do adresu strony |
| `includes/class-graph.php` | token aplikacji i `sendMail`, ponowne próby, podpowiedzi do błędów |
| `includes/class-transport.php` | podpięcie pod `wp_mail()` |
| `includes/class-graph-mailer.php` | zamiana wiadomości PHPMailera na wiadomość Microsoft Graph |
| `includes/class-log.php` | dziennik 50 ostatnich wiadomości |
| `includes/class-admin.php` | ekran ustawień, wiadomość próbna, komunikaty w panelu |
| `uninstall.php` | usuwa ustawienia przy usunięciu wtyczki |
| `tests/` | atrapa usług Microsoftu i scenariusze; nie trafia na serwer |

## Ustawienia strony

Każda strona ma własną aplikację w Microsoft Entra i własną skrzynkę nadawczą: [docs/kalmed-mail-entra.md](../../docs/kalmed-mail-entra.md). Dane wpisuje właściciel w panelu (KAL-Med → Poczta albo Ustawienia → KAL-Med Mail). Zamiast panelu można użyć stałych w `wp-config.php`: `KALMED_MAIL_TENANT_ID`, `KALMED_MAIL_CLIENT_ID`, `KALMED_MAIL_CLIENT_SECRET`, `KALMED_MAIL_FROM_EMAIL`.

Filtry: `kalmed_mail_admin_parent` (pod którym menu ma być ekran), `kalmed_mail_settings` i `kalmed_mail_endpoints` (tylko do testów).

## Testy lokalne

```bash
node plugins/kalmed-mail/tests/mock-microsoft.js 8099
wp eval-file <ścieżka>/plugins/kalmed-mail/tests/scenarios.php
```

Scenariusze działają tylko na stronie lokalnej, niczego nie wysyłają do Microsoftu i nie zmieniają ustawień strony.

## Ograniczenia wersji 0.1.0

- Załączniki razem do 25 MB. Dokumentacja Microsoft Graph opisuje załączniki w `sendMail` tylko do 3 MB; czy większe przechodzą, trzeba sprawdzić na prawdziwej skrzynce (formularz pacjenta kalmed.co.uk przyjmuje skan do 10 MB).
- Własne nagłówki wiadomości (poza „odpowiedz do”) nie są przenoszone.
- Nazwę nadawcy wysyłamy, ale odbiorca widzi nazwę skrzynki z Microsoft 365 (na kalmed.co.uk „Reception”; relacja właściciela z 2026-12-01). Inną nazwę ustawia się w Microsoft 365, nie we wtyczce.
- Nieudana wiadomość nie jest ponawiana później ani zapisywana (zawiera dane osobowe); zostaje wpis w dzienniku.
