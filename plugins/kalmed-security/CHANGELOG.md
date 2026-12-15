# KAL-Med Security: historia zmian

## 1.0.0 (2026-12-15)

Pierwsza wersja. Napisana w sesji projektu Apteki KAL-Med z modułu `includes/security.php` własnej wtyczki strony kalmed.co.uk (tam na produkcji od 2026-12-14). Sprawdzona tylko na kopii lokalnej sklepu; na żadnej produkcji jeszcze nie działała.

- Drugi etap logowania: wymóg dla administratorów i ról dodanych w ustawieniach (kod e-mailem dla konta bez własnego drugiego etapu), zdjęta metoda testowa „Dummy Method”, pauza awaryjna plikiem `two-factor-pause.php` na najwyżej 24 godziny. Sam drugi etap daje wtyczka „Two Factor” z wordpress.org, co najmniej 0.17.0.
- Loginy: kontroler użytkowników REST API i archiwum autora odpowiadają 404 każdemu, kto nie pracuje w panelu; oEmbed bez autora; formularz logowania odpowiada jednym zdaniem na zły login i na złe hasło.
- Nagłówki: `X-Content-Type-Options`, `X-Frame-Options`, `Referrer-Policy`, a na stronie z adresem `https` także `Strict-Transport-Security` (180 dni).
- Ekran „Ochrona panelu”: stan, konta objęte wymogiem z metodami i hasłami aplikacji, formularz wymogu, opis pauzy. Funkcja `Two_Factor::status()` dla kafelka własnej wtyczki strony.
- Testy: `tests/test-security.js` (101 kontroli w sklepie, w tym 34 tylko dla WooCommerce) i `tests/test-accounts.php`.

Różnice wobec modułu źródłowego:

- Wymóg i dodatkowe role są ustawieniem na ekranie (opcja `kalmed_security_settings`), nie stałą w kodzie. Po instalacji wymóg jest wyłączony, a włączyć go może tylko konto z własnym drugim etapem.
- Listę kont w REST API widzi tylko konto z uprawnieniem `edit_posts` albo `list_users`, nie każdy zalogowany: w sklepie konto zakłada sobie każdy klient. Zalogowany klient dostaje nadal `/wp/v2/users/me`.
- Nowe: archiwum autora (`/?author=N`, `/author/<nazwa>/`) odpowiada 404 bez przekierowania. W module źródłowym tego nie było; w sklepie to archiwum podawało login administratora. Mapa witryny WordPressa nie wymienia archiwów autorów.
- Nagłówki przez filtr `kalmed_security_headers`; `X-Frame-Options` zdejmowany dla widoku osadzanego wpisu.
- Komunikat logowania po polsku albo po angielsku według języka strony, z odnośnikiem do strony odzyskiwania hasła tej witryny (w sklepie: „Moje konto”).
- Nazwy sekcji profilu („Two-Factor Options”, „Authenticator App”, „Recovery Codes”) są brane z tłumaczenia wtyczki „Two Factor”, więc ekran podaje je tak, jak pokazuje je profil.
- Przestrzeń nazw `Kalmed\Security`, filtry `kalmed_security_*`.
