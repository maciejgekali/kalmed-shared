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

## Ponawianie (od 0.2.0, opcja strony, domyślnie wyłączona)

Bez tej opcji wiadomość, której Microsoft 365 nie przyjął, przepada: `wp_mail()` zwraca `false`. Dla formularza to dobre zachowanie (odwiedzający widzi błąd), dla sklepu złe (potwierdzenie zamówienia znika).

Z opcją „Ponawianie”:

- Nieprzyjęta wiadomość zostaje w bazie strony, zaszyfrowana tym samym kluczem co hasło aplikacji (jeden wiersz tabeli opcji na wiadomość: `kalmed_mail_q_<czas>_<losowe>`). Obok niej, jawnie, tylko to, co i tak trafia do dziennika: liczba odbiorców, ich domeny, rozmiar.
- `wp_mail()` zwraca `true`. Sklep ani formularz nie dowiadują się o kłopocie, więc niczego nie wysyłają drugi raz.
- Ponowienia robi WP-Cron: po 2 minutach, potem po 5, 15, 30 i 60 minutach, dalej co godzinę. Jedno przejście naraz, najwyżej 20 wiadomości w przejściu.
- Po 24 godzinach bez powodzenia wiadomość jest usuwana i liczona jako utracona.
- Gdy Microsoft nie odpowiada wcale (albo odpowiada 429 lub 5xx), przez 2 minuty kolejne wiadomości idą od razu do kolejki, żeby żądanie strony (na przykład złożenie zamówienia) nie czekało na ten sam limit czasu. Żądanie strony robi też jedną próbę zamiast dwóch.
- Gdy zwykła wiadomość znów przechodzi, czekające idą w ciągu minuty.

Do kolejki nie trafia: wiadomość odrzucona za treść albo rozmiar (HTTP 400, 413), wiadomość, której nie dało się przygotować (załącznik nie do odczytania), wiadomość większa niż 3 MB, wiadomość próbna z ekranu ustawień, a także nic ponad 500 czekających. Trafia: brak odpowiedzi, 429, 5xx, odmowa prawa do skrzynki (403) i odmowa zalogowania aplikacji (wygasłe hasło): właściciel ma dobę na naprawę.

Wiadomość może dojść dwa razy, jeśli Microsoft ją przyjął, ale jego odpowiedź nie dotarła do serwera strony. To cena każdego ponawiania.

## Kontrola połączenia i odczyt stanu (od 0.2.0)

- **Kontrola co godzinę** (WP-Cron): wtyczka prosi Microsoft o nowy token aplikacji. Nie wysyła żadnej wiadomości. Sprawdza więc dostępność Microsoftu i ważność hasła aplikacji, ale nie prawo wysyłania ze skrzynki. Po nieudanej kontroli następna jest po 10 minutach. Kontrola jest też zabezpieczeniem kolejki: gdy wiadomości czekają, a żadne przejście nie jest zaplanowane, uruchamia je.
- **Adres stanu** dla zewnętrznego monitora: `GET /wp-json/kalmed-mail/v1/status` z tokenem w nagłówku `X-Kalmed-Mail-Token` (albo `Authorization: Bearer`). Odpowiedź to same liczby i godziny: czy wysyłka działa, ile wiadomości czeka i od kiedy, ile utracono w ostatnich 24 godzinach i kiedy ostatnio, wynik kontroli, kiedy ostatnio przyjęto wiadomość, ile dni zostało hasłu aplikacji. Żadnych adresów, tematów ani treści błędów.
- **Token**: strona przechowuje tylko skrót SHA-256. Trzy sposoby: przycisk „Utwórz token” na ekranie ustawień (token pokazywany raz), stała `KALMED_MAIL_STATUS_TOKEN` w `wp-config.php`, albo filtr `kalmed_mail_status_token_hashes` zwracający skróty tokenów utworzonych gdzie indziej (token nie opuszcza wtedy maszyny monitora). Bez tokenu adres odpowiada 404, ze złym 403.
- Monitor KAL-Med (`monitor/` w tym repozytorium) czyta ten adres dla stron, które mają w pliku blok `mail`.

## Pliki

| Plik | Co zawiera |
|---|---|
| `kalmed-mail.php` | nagłówek, wersja, wczytanie plików |
| `includes/class-settings.php` | ustawienia, szyfrowanie hasła aplikacji, przypisanie do adresu strony |
| `includes/class-graph.php` | token aplikacji i `sendMail`, ponowne próby, podpowiedzi do błędów |
| `includes/class-transport.php` | podpięcie pod `wp_mail()` |
| `includes/class-graph-mailer.php` | zamiana wiadomości PHPMailera na wiadomość Microsoft Graph |
| `includes/class-log.php` | dziennik 50 ostatnich wiadomości |
| `includes/class-queue.php` | kolejka ponowień, licznik utraconych wiadomości |
| `includes/class-health.php` | kontrola co godzinę, adres stanu dla monitora i jego token |
| `includes/class-admin.php` | ekran ustawień, wiadomość próbna, stan kolejki i kontroli, komunikaty w panelu |
| `uninstall.php` | usuwa ustawienia, kolejkę i zaplanowane zadania przy usunięciu wtyczki |
| `tests/` | atrapa usług Microsoftu i scenariusze; nie trafia na serwer |

Na serwer idzie dziesięć plików: `kalmed-mail.php`, `uninstall.php` i osiem z `includes/`.

## Ustawienia strony

Każda strona ma własną aplikację w Microsoft Entra i własną skrzynkę nadawczą: [docs/kalmed-mail-entra.md](../../docs/kalmed-mail-entra.md). Dane wpisuje właściciel w panelu (KAL-Med → Poczta albo Ustawienia → KAL-Med Mail). Zamiast panelu można użyć stałych w `wp-config.php`: `KALMED_MAIL_TENANT_ID`, `KALMED_MAIL_CLIENT_ID`, `KALMED_MAIL_CLIENT_SECRET`, `KALMED_MAIL_FROM_EMAIL`.

Filtry: `kalmed_mail_admin_parent` (pod którym menu ma być ekran), `kalmed_mail_status_token_hashes` (skróty tokenów odczytu stanu), `kalmed_mail_settings`, `kalmed_mail_endpoints` i `kalmed_mail_queue_max_bytes` (tylko do testów).

## Testy lokalne

```bash
node plugins/kalmed-mail/tests/mock-microsoft.js 8099
wp eval-file <ścieżka>/plugins/kalmed-mail/tests/scenarios.php
wp eval-file <ścieżka>/plugins/kalmed-mail/tests/scenarios-queue.php
```

Scenariusze działają tylko na stronie lokalnej, niczego nie wysyłają do Microsoftu i nie zmieniają ustawień strony.

| Plik | Co sprawdza | Wynik 2026-12-05 |
|---|---|---|
| `scenarios.php` | wysyłka, token, błędy, załączniki, dziennik | 49 z 49 |
| `scenarios-queue.php` | kolejka ponowień, kontrola co godzinę, adres stanu | 76 z 76 |
| `coexistence-wp-mail-smtp.php` | praca obok WP Mail SMTP Pro (sposób „Outlook”): kto wysyła, gdy obie wtyczki są włączone | 17 z 17 (kopia lokalna sklepu) |
| `woocommerce-emails.php` | każda włączona wiadomość WooCommerce i własne wiadomości sklepu | 28 z 28 (kopia lokalna sklepu) |

Dwa ostatnie wymagają atrapy uruchomionej ze skrzynką strony: `node mock-microsoft.js 8099 info@apteka.kalmed.co.uk`.

## Ograniczenia

- Załączniki razem do 25 MB. Dokumentacja Microsoft Graph opisuje załączniki w `sendMail` tylko do 3 MB; czy większe przechodzą, trzeba sprawdzić na prawdziwej skrzynce (formularz pacjenta kalmed.co.uk przyjmuje skan do 10 MB).
- Własne nagłówki wiadomości (poza „odpowiedz do”) nie są przenoszone.
- Nazwę nadawcy wysyłamy, ale odbiorca widzi nazwę skrzynki z Microsoft 365 (na kalmed.co.uk „Reception”; relacja właściciela z 2026-12-01). Inną nazwę ustawia się w Microsoft 365, nie we wtyczce.
- Bez opcji „Ponawianie” nieudana wiadomość nie jest ponawiana później ani zapisywana (zawiera dane osobowe); zostaje wpis w dzienniku.
- Ponawianie i kontrola co godzinę zależą od WP-Cron, czyli od ruchu na stronie albo prawdziwego zadania cron na serwerze. Na stronie bez odwiedzin nic się nie ponowi; monitor zauważy to po starej godzinie ostatniej kontroli.
- Nowe części wersji 0.2.0 (ponawianie, kontrola, adres stanu) były sprawdzane tylko lokalnie na atrapie usług Microsoftu. Z prawdziwym Microsoft 365 działa od 2026-12-01 wersja 0.1.0 (kalmed.co.uk).
- Limity Exchange Online (dokumentacja Microsoft, odczyt 2026-12-05): 10 000 odbiorców na dobę ze skrzynki; 30 wiadomości na minutę jest opisane dla wysyłki SMTP, dla Microsoft Graph dokumentacja tego nie rozstrzyga. Microsoft Graph: 10 000 zapytań na 10 minut i 4 zapytania jednocześnie na aplikację i skrzynkę. Kolejka wysyła najwyżej 20 wiadomości w przejściu.
