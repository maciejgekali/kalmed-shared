# KAL-Med Mail: historia zmian

## 0.2.0 (2026-12-05)

Napisana w sesji projektu Apteki KAL-Med, przed przełączeniem sklepu z WP Mail SMTP Pro. Sprawdzona tylko lokalnie na atrapie usług Microsoftu.

**Dla strony, która niczego nie zmieni w ustawieniach, wysyłka działa jak w 0.1.0.** Nowe są: licznik utraconych wiadomości, kontrola co godzinę (uruchamia się sama, gdy wysyłka jest włączona) i dwie nowe części ekranu ustawień.

- **Ponawianie (opcja, domyślnie wyłączona).** Wiadomość, której Microsoft 365 nie przyjął, czeka zaszyfrowana w bazie strony i jest ponawiana przez 24 godziny (po 2, 5, 15, 30, 60 minutach, potem co godzinę). `wp_mail()` zwraca dla niej `true`. Po dobie wiadomość jest usuwana i liczona jako utracona. Szczegóły i wyjątki: README, „Ponawianie”.
- **Krótsze czekanie żądania strony przy włączonym ponawianiu:** jedna próba zamiast dwóch, a po braku odpowiedzi Microsoftu kolejne wiadomości przez 2 minuty idą od razu do kolejki.
- **Kontrola połączenia co godzinę:** prośba o nowy token aplikacji, bez wysyłania wiadomości. Wynik na ekranie ustawień i w komunikacie panelu.
- **Adres stanu dla monitora:** `GET /wp-json/kalmed-mail/v1/status`, chroniony tokenem, same liczby i godziny. Token tworzy się na ekranie ustawień (strona przechowuje tylko skrót), stałą `KALMED_MAIL_STATUS_TOKEN` albo filtrem `kalmed_mail_status_token_hashes`.
- **Licznik utraconych wiadomości** (7 dni wstecz): każda wiadomość, dla której `wp_mail()` zwróciło `false`, i każda porzucona przez kolejkę.
- **Ekran ustawień:** opcja „Ponawianie”, tabela „Kolejka ponowień i kontrola połączenia” z przyciskami „Sprawdź połączenie teraz” i „Wyślij kolejkę teraz”, część „Odczyt stanu przez monitor”. Dziennik rozróżnia: przyjęta, przyjęta po ponowieniu, w kolejce ponowień, nieudana, utracona po ponawianiu.
- **Odinstalowanie** usuwa także kolejkę z czekającymi wiadomościami, licznik, token odczytu stanu i zaplanowane zadania. Wyłączenie wtyczki usuwa tylko zaplanowane zadania; czekające wiadomości zostają.
- Na serwer idzie teraz dziesięć plików (doszły `includes/class-queue.php` i `includes/class-health.php`).
- Testy: nowy `tests/scenarios-queue.php` (76 sprawdzeń), `tests/coexistence-wp-mail-smtp.php` (17, praca obok WP Mail SMTP Pro) i `tests/woocommerce-emails.php` (28, wszystkie wiadomości sklepu). Atrapa przyjmuje skrzynkę jako drugi argument i zna znaczniki `[400]` i `[500-once]`.

Zmiany w kodzie, które mogą obchodzić inną stronę: `Graph_Error` ma czwarte pole `stage` (`token`, `send`, `local`); `Graph::send_mail()` ma trzeci, opcjonalny argument; `Log::counts()` zwraca dodatkowe pola.

## 0.1.0 (2026-12-01)

Pierwsza wersja. Napisana w sesji projektu kalmed.co.uk, sprawdzona tylko lokalnie na atrapie usług Microsoftu; z prawdziwym Microsoft 365 jeszcze nie działała.

- Cała poczta wysyłana przez `wp_mail()` idzie przez Microsoft Graph (`sendMail`) z jednej skrzynki nadawczej. Adres „odpowiedz do”, DW, UDW, treść HTML lub tekstowa i załączniki zostają.
- Logowanie aplikacji hasłem aplikacji (client credentials); token trzymany zaszyfrowany do czasu wygaśnięcia.
- Ekran ustawień: dane połączenia, wiadomość próbna (działa także przy wyłączonej wysyłce), dziennik 50 ostatnich wiadomości bez tematów, treści i pełnych adresów.
- Hasło aplikacji zapisane w bazie zaszyfrowane kluczem z `wp-config.php` strony; ustawienia przypisane do adresu strony, więc kopia bazy na innym komputerze nie wysyła poczty.
- Jedna ponowna próba po braku odpowiedzi, wygasłym tokenie (401) i odpowiedziach „spróbuj później” (429, 503, 504). Nieudana wiadomość nie idzie inną drogą: `wp_mail()` zwraca `false`.
- Przypomnienie w panelu na 30 dni przed wygaśnięciem hasła aplikacji i komunikat po nieudanej wysyłce.
