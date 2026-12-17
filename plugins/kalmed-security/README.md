# KAL-Med Security

Wtyczka WordPress: ochrona panelu. Wspólna dla Apteki KAL-Med (WooCommerce + WPML) i kalmed.co.uk (Polylang). Powstała z modułu `security.php` własnej wtyczki strony kalmed.co.uk.

## Po co

Trzy rzeczy, które utrudniają wejście do panelu komuś, kto zna albo zgaduje hasło:

1. **Drugi etap logowania.** Sam drugi etap (kod z aplikacji w telefonie, kody zapasowe) daje wtyczka „Two Factor” z wordpress.org. Ona pozwala każdemu kontu włączyć drugi etap, ale nie umie go wymagać. Ta wtyczka dodaje wymóg: konto objęte wymogiem, które nie ustawiło własnego drugiego etapu, dostaje po haśle kod e-mailem na adres konta.
2. **Loginy.** WordPress podaje loginy kont każdemu, kto zapyta (REST API, archiwum autora, oEmbed, komunikat formularza logowania). Wtyczka to zamyka.
3. **Nagłówki bezpieczeństwa** dla każdej odpowiedzi WordPressa.

Wtyczka „Two Factor” nie leży w tym repozytorium. Każda strona instaluje ją sama z wordpress.org (sprawdzona wersja: 0.17.0; wymagana co najmniej 0.17.0, bo dopiero ona ma filtr `two_factor_is_required_for_user`). Bez niej części „Loginy” i „Nagłówki” działają, a ekran pokazuje, że drugi etap nie działa.

## Jak działa

### Drugi etap logowania

| Sytuacja | Co się dzieje |
|---|---|
| Konto ustawiło własny drugi etap w profilu | po haśle jest pytane o kod; to robi sama „Two Factor”, na każdej kopii strony, także lokalnej |
| Wymóg włączony, konto objęte wymogiem bez własnego drugiego etapu | po haśle dostaje kod e-mailem na adres konta (`wp_mail()`) |
| Wymóg wyłączony albo konto nieobjęte wymogiem, bez własnego drugiego etapu | loguje się samym hasłem |
| Kopia lokalna (typ środowiska `local`) | wymóg nie działa, nawet włączony w ustawieniach |
| Pauza awaryjna | nikt nie jest pytany o drugi etap |

- **Kto jest objęty wymogiem:** konta z uprawnieniem `manage_options` (administratorzy) i role dodane w ustawieniach. Do wyboru są tylko role z dostępem do panelu (`edit_posts` albo `manage_woocommerce`), nigdy rola klienta.
- **Dlaczego kod e-mailem, a nie przekierowanie do profilu:** przy wycieku hasła napastnik ustawiłby drugi etap sam.
- **Włączenie wymogu jest odrzucane**, gdy „Two Factor” nie działa albo gdy konto, które zapisuje ustawienia, nie ma własnego drugiego etapu. Kod e-mailem zależy od poczty strony, więc ktoś musi umieć wejść bez niej.
- **Metoda testowa „Dummy Method”** wtyczki „Two Factor” (przechodzi każde kliknięcie; pojawia się przy `WP_DEBUG`) jest zawsze zdjęta.
- **Hasła aplikacji** (Użytkownicy → Profil → „Hasła aplikacji”) logują programy bez drugiego etapu: tak działa WordPress i „Two Factor”. Aplikacja WooCommerce w telefonie działa dalej. Ekran pokazuje, ile takich haseł ma każde konto.
- **Logowanie hasłem przez XML-RPC i REST** dla konta z drugim etapem odrzuca sama „Two Factor”.
- Po 30 błędnych kodach z rzędu „Two Factor” sama unieważnia hasło konta i wysyła o tym wiadomość na adres konta i na adres administratora strony (jej filtr `two_factor_failed_attempt_limit`).

### Pauza awaryjna (zgubiony telefon i kody zapasowe)

Kto może położyć plik na serwerze (FTP), może wstrzymać drugi etap na najwyżej 24 godziny. Plik `two-factor-pause.php` w katalogu tej wtyczki, z jedną linią:

```php
<?php return '2026-12-15 14:00';
```

To koniec pauzy w czasie UTC. Pauza kończy się o tej godzinie albo 24 godziny od zapisania pliku, zależnie od tego, co nastąpi wcześniej. Plik z datą z przeszłości kończy ją od razu. W czasie pauzy każdy ekran panelu ostrzega o niej każdego administratora. Plik otwarty w przeglądarce nic nie pokazuje. Git tego pliku nie śledzi (`.gitignore`).

Granica 24 godzin jest liczona od daty zapisu pliku na serwerze. Program FTP, który przenosi na serwer datę pliku z dysku, skraca przez to pauzę; plik trzeba wtedy zapisać na nowo tuż przed wysłaniem.

### Loginy

| Miejsce | Zachowanie |
|---|---|
| `/wp-json/wp/v2/users` i każdy adres kontrolera użytkowników | 404 `rest_no_route` dla każdego, kto nie pracuje w panelu; zalogowany klient sklepu dostaje tylko `/wp/v2/users/me` |
| `/?author=N` i `/author/<nazwa>/` | 404 bez przekierowania, dla każdego, kto nie pracuje w panelu |
| Mapa witryny WordPressa (`/wp-sitemap.xml`) | bez części z archiwami autorów (`wp-sitemap-users-1.xml`) |
| oEmbed (`/wp-json/oembed/1.0/embed`) | bez `author_name` i `author_url` |
| Formularz logowania (`wp-login.php`, „Moje konto” sklepu) | jedno zdanie na zły login, zły e-mail i złe hasło, po polsku albo po angielsku według języka strony, z odnośnikiem do odzyskiwania hasła |

„Pracuje w panelu” = zalogowany z uprawnieniem `edit_posts` (filtr `kalmed_security_accounts_capability`) albo `list_users`. Samo „zalogowany” nie wystarcza, bo w sklepie konto zakłada sobie każdy klient.

Czego wtyczka nie zamyka: nazwy wyświetlanej autora w treści strony, mapy witryny tworzonej przez inną wtyczkę (SEO) oraz formularzy „nie pamiętam hasła” i rejestracji, które nadal mówią, czy adres ma konto. Konto, którego nazwa wyświetlana jest taka sama jak login, pokazuje login wszędzie tam, gdzie motyw pokazuje autora; to ustawia się w profilu konta („Przedstawiaj mnie jako”).

### Nagłówki

| Nagłówek | Wartość | Uwagi |
|---|---|---|
| `X-Content-Type-Options` | `nosniff` | |
| `X-Frame-Options` | `SAMEORIGIN` | zdejmowany dla widoku osadzanego wpisu (`/embed/`), który z założenia jest ramką na cudzej stronie |
| `Referrer-Policy` | `strict-origin-when-cross-origin` | strona resetu hasła WooCommerce zachowuje własne `no-referrer` |
| `Strict-Transport-Security` | `max-age=15552000` (180 dni) | tylko gdy adres strony zaczyna się od `https` |

Nagłówki dostaje każda odpowiedź, którą tworzy WordPress (strony, panel, REST, `admin-ajax.php`). Pliki statyczne i strony podane z cache serwera przed uruchomieniem WordPressa dostają je tylko wtedy, gdy cache zapamiętał je razem ze stroną; to sprawdza się na produkcji każdej strony osobno.

## Ustawienia

Ekran „Ochrona panelu” (uprawnienie `manage_options`): pod menu własnej wtyczki strony, gdy ta definiuje stałą `KALMED_CF_MENU_SLUG`, inaczej Narzędzia → KAL-Med Security. Pokazuje stan, konta objęte wymogiem z ich metodami i hasłami aplikacji, formularz wymogu i opis pauzy.

Opcja `kalmed_security_settings`: `require` (czy wymóg jest włączony) i `roles` (dodatkowe role). Po instalacji wymóg jest wyłączony. Usunięcie wtyczki usuwa opcję.

## Pliki

| Plik | Co zawiera |
|---|---|
| `kalmed-security.php` | nagłówek, wersja, wczytanie plików |
| `includes/class-settings.php` | opcja z ustawieniami, lista ról do wyboru |
| `includes/class-logins.php` | REST, archiwum autora, oEmbed, komunikat logowania |
| `includes/class-headers.php` | nagłówki |
| `includes/class-two-factor.php` | wymóg, pauza, stan dla ekranu i kafelka |
| `includes/class-admin.php` | ekran w panelu, zapis ustawień, ostrzeżenia |
| `uninstall.php` | usuwa opcję przy usunięciu wtyczki |
| `tests/` | konta testowe i scenariusze; nie trafia na serwer |

## Dla własnego kodu witryny

```php
\Kalmed\Security\Two_Factor::status();      // stan dla kafelka: active, local, setting, required, pause_until, total, protected, accounts, problem
\Kalmed\Security\Two_Factor::status_text(); // to samo jednym zdaniem
```

Wywołanie zawsze przez `class_exists( '\Kalmed\Security\Two_Factor' )`. Po tej samej klasie własny moduł strony o tym samym zadaniu poznaje, że ma ustąpić.

| Filtr | Do czego |
|---|---|
| `kalmed_security_admin_parent` | pod którym menu jest ekran |
| `kalmed_security_accounts_capability` | uprawnienie, które pozwala widzieć listę kont i archiwa autorów (domyślnie `edit_posts`) |
| `kalmed_security_hide_author_archives` | `__return_false` zostawia archiwa autorów i ich część mapy witryny (strona z blogiem wielu autorów) |
| `kalmed_security_headers` | lista nagłówków: nazwa → wartość; pusta tablica wyłącza wszystkie |
| `kalmed_security_required_roles` | role objęte wymogiem poza administratorami (domyślnie z ustawień) |
| `kalmed_security_require_two_factor` | ostatnie słowo o wymogu; używa go test lokalny |

## Testy lokalne

```bash
node tests/test-security.js --root=C:/Projects/apteka.kalmed.co.uk
node tests/test-security.js --root=C:/Projects/kalmed.co.uk --mailpit=http://localhost:8026
```

Potrzebne: działająca kopia lokalna strony z włączonymi „Two Factor” i tą wtyczką, WP-CLI i PHP z katalogu `.local-server` strony, Mailpit. Części 1–7 działają na każdej stronie, część 8 tylko z WooCommerce. Ostatnia linia: `ALL PASSED` albo `FAILED: n`.

Test zakłada konta `kalmed-2fa-*` (`tests/test-accounts.php`, tylko na `localhost`) i usuwa je na końcu razem z kontami `*@security-test.example`. Na czas części 6–8 kładzie w `mu-plugins` pliki `local-kalmed-security-test-*.php` i plik pauzy; usuwa je, a opcję z ustawieniami przywraca do stanu sprzed testu.

## Ograniczenia wersji 1.0.0

- Sprawdzona na kopii lokalnej sklepu (WordPress 7.2, WooCommerce 11.3.2, WPML 5.4.2, PHP 8.4, „Two Factor” 0.17.0). Na produkcji sklepu działa od 2026-12-15 z wyłączonym wymogiem; co tam potwierdzono, a czego nie: `HANDOVER.md` repozytorium. Na kalmed.co.uk: kopia lokalna sprawdzona 2026-12-17 (66 kontroli, WordPress 7.2, Polylang 3.9.3), na produkcji od tego samego dnia z włączonym wymogiem; szczegóły i lista rzeczy niesprawdzonych: `HANDOVER.md` repozytorium.
- Wymóg z ustawień (opcja `require`) na kopii lokalnej z założenia nie działa, więc test przechodzi tę ścieżkę filtrem `kalmed_security_require_two_factor`. Sam zapis opcji i odmowy są sprawdzone.
- `Strict-Transport-Security` lokalnie nie jest wysyłany (adres `http`); sprawdzony jest tylko warunek w kodzie.
- Kod e-mailem zależy od poczty strony. Gdy poczta nie działa, konto bez własnego drugiego etapu nie wejdzie; wtedy pauza awaryjna.
- Sekret aplikacji uwierzytelniającej „Two Factor” trzyma w bazie otwartym tekstem (`wp_usermeta`); kopia bazy zawiera go razem z kontem.
- Połączenie Jetpack (WooPayments) z kontem, które ma drugi etap: z kodu wynika, że podpisane żądania omijają filtr „Two Factor”; z prawdziwym WordPress.com nie sprawdzone.
