# KAL-Med Mail: historia zmian

## 0.1.0 (2026-12-01)

Pierwsza wersja. Napisana w sesji projektu kalmed.co.uk, sprawdzona tylko lokalnie na atrapie usług Microsoftu; z prawdziwym Microsoft 365 jeszcze nie działała.

- Cała poczta wysyłana przez `wp_mail()` idzie przez Microsoft Graph (`sendMail`) z jednej skrzynki nadawczej. Adres „odpowiedz do”, DW, UDW, treść HTML lub tekstowa i załączniki zostają.
- Logowanie aplikacji hasłem aplikacji (client credentials); token trzymany zaszyfrowany do czasu wygaśnięcia.
- Ekran ustawień: dane połączenia, wiadomość próbna (działa także przy wyłączonej wysyłce), dziennik 50 ostatnich wiadomości bez tematów, treści i pełnych adresów.
- Hasło aplikacji zapisane w bazie zaszyfrowane kluczem z `wp-config.php` strony; ustawienia przypisane do adresu strony, więc kopia bazy na innym komputerze nie wysyła poczty.
- Jedna ponowna próba po braku odpowiedzi, wygasłym tokenie (401) i odpowiedziach „spróbuj później” (429, 503, 504). Nieudana wiadomość nie idzie inną drogą: `wp_mail()` zwraca `false`.
- Przypomnienie w panelu na 30 dni przed wygaśnięciem hasła aplikacji i komunikat po nieudanej wysyłce.
