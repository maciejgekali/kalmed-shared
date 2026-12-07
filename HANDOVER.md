# HANDOVER – stan wspólnego repozytorium kalmed-shared

Czytaj w całości na początku pracy nad wspólną wtyczką, zaraz po `AI_CONTEXT.md`. Aktualizuj po każdym zakończonym etapie.

## Która wersja jest gdzie

| Wtyczka | Wersja w repozytorium | kalmed.co.uk lokalnie | kalmed.co.uk produkcja | Apteka |
|---|---|---|---|---|
| KAL-Med Mail | 0.2.0 (2026-12-05) | dowiązana i włączona, bez ustawień (poczta idzie do Mailpita); przez dowiązanie działa tam już kod 0.2.0, **niesprawdzony w tej witrynie** | **0.1.0**, wgrana 2026-12-01 (osiem plików, bez `tests/`), włączona, wysyłka przez Microsoft 365 działa od 2026-12-01 wieczorem (nadawca `reception@kalmed.co.uk`); 0.2.0 wdraża sesja kalmed.co.uk po własnym teście | lokalnie dowiązana i włączona od 2026-12-05, bez ustawień (wysyłka wyłączona), cztery zestawy testów przechodzą; **na produkcji sklepu pliki 0.2.0 od 2026-12-05, 17:00 UTC** (dziesięć plików, bez `tests/`, identyczne z `a455631`; znacznik Git `kalmed-mail-0.2.0`); **włączona przez właściciela 2026-12-05 (między 17:06 a 17:24 UTC), dane z Entra wpisane, wiadomość próbna przez prawdziwy Microsoft 365 doszła** (relacja właściciela); **wysyłka przez wtyczkę włączona przez właściciela 2026-12-07 ok. 10:20 UTC** – od tej chwili pocztę sklepu wysyła KAL-Med Mail przez Microsoft 365 (nadawca `info@apteka.kalmed.co.uk`), z ponawianiem i kopią w „Wysłanych”; WP Mail SMTP Pro zostaje zainstalowany jako droga powrotu; pierwsza kontrola godzinna przez WP-Cron 10:26:47 UTC dobra; zamówienie próbne właściciela: „Testy OK, maile doszły” (dziennik wtyczki: trzy nowe przyjęte wiadomości, żadnej utraconej); odczyt stanu działa od 2026-12-07 (skrót tokenu w kodzie sklepu filtrem `kalmed_mail_status_token_hashes`, token na maszynie monitora) |
| KAL-Med Cache | 1.0.0 (2026-12-05) | nie podpięta; ma jeszcze dwa własne moduły cache (wymiana: zob. „KAL-Med Cache 1.0.0”) | – | lokalnie dowiązana i włączona, scenariusze przechodzą; **na produkcji 1.0.0 od 2026-12-05, 12:48 UTC** (siedem plików, bez `tests/`; włączona kodem sklepu; znacznik Git `kalmed-cache-1.0.0`) |

## Przekazanie do sesji kalmed.co.uk (2026-12-07)

**Decyzja właściciela z 2026-12-07 (sesja apteki):** monitor, KAL-Med Mail i KAL-Med Cache są po stronie sklepu skończone; teraz sesja projektu kalmed.co.uk ma pobrać nowe wersje, przetestować je u siebie i dostosować monitor do swojej strony. Termin wybiera właściciel. Notatka dla tamtej sesji (napisana 2026-12-07 na polecenie właściciela): `C:\Projects\kalmed.co.uk\NOTE_FROM_APTEKA_SESSION_shared-tools-handover-2026-12-07.md`.

| Co | Wersja w repozytorium | Sklep, produkcja | kalmed.co.uk | Notatka z krokami (katalog `C:\Projects\kalmed.co.uk`) |
|---|---|---|---|---|
| Monitor | 2.3.0 (`5001127`), na maszynie od 2026-12-07, 11:37 UTC | pilnuje ścieżki zakupu, stylu, poczty i wersji WordPressa | brak pliku strony – strona nie jest monitorowana | `NOTE_FROM_APTEKA_SESSION_site-monitor.md` |
| KAL-Med Mail | 0.2.0 (`a455631`) | wysyła pocztę sklepu od 2026-12-07, ok. 10:20 UTC | produkcja 0.1.0; kopia lokalna przez dowiązanie działa na 0.2.0, niesprawdzona | `NOTE_FROM_APTEKA_SESSION_mail-plugin-0.2.0.md` |
| KAL-Med Cache | 1.0.0 (`36fef38`) | działa od 2026-12-05, 12:48 UTC | nie podpięta; strona ma dwa własne moduły cache | `NOTE_FROM_APTEKA_SESSION_cache-plugin-ready.md` |

**Co w tych notatkach jest nieaktualne (pisane 04–05.12.2026):**

- `…site-monitor.md`: „Kiedy się tym zająć: nie teraz” – ten moment nadszedł (decyzja wyżej). Monitor ma wersję 2.3.0 i 59 testów, nie 33. Doszły dwa bloki, które strona może mieć w swoim pliku: `mail` (stan poczty; wymaga KAL-Med Mail 0.2.0 na produkcji strony i tokenu na maszynie) oraz `wordpress` (uprzedzenie o nowym wydaniu WordPressa; `autoUpdateHours` według ustawień hostingu tej strony – zapytać właściciela). Opis obu: `monitor/README.md`.
- `…mail-plugin-0.2.0.md`: zdania „0.2.0 nie widziała jeszcze prawdziwego Microsoft 365” i „na maszynie jest jeszcze starsza wersja kodu” – już nieprawdziwe. Aktualna lista rzeczy niesprawdzonych: część „KAL-Med Mail 0.2.0” niżej.
- `…cache-plugin-ready.md`: aktualna. Wykrywanie wdrożenia potwierdzone ponownie 2026-12-07, 11:08 UTC (po wdrożeniu stylu sklepu strony od razu podawały nową wersję).

**Proponowana kolejność (propozycja sesji apteki, nie decyzja właściciela):**

1. Plik strony w monitorze (rodzaj `pages`, blok `style`). Nie zmienia kodu strony ani części wspólnej, a kalmed.co.uk nie jest dziś monitorowana wcale.
2. KAL-Med Mail 0.2.0 na produkcję kalmed.co.uk po własnym teście; potem bloki `mail` i `wordpress` w pliku strony.
3. KAL-Med Cache zamiast dwóch modułów strony, z integracją Polylang. To zmienia wspólny kod (nowa wersja wtyczki), więc sklep wdraża ją dopiero po teście u siebie; sesja kalmed.co.uk zostawia wtedy notatkę `NOTE_FROM_KALMED_SESSION_….md` w projekcie apteki.

**Na co uważać:**

- **Jedna sesja naraz nad `kalmed-shared`.** Kopia lokalna sklepu działa na tym kodzie przez dowiązanie katalogów. Sesja apteki robi 07–08.12.2026 rundę aktualizacji wtyczek sklepu i testuje ją lokalnie: zmiana w `plugins/` w tym czasie zafałszuje jej wyniki. Zmiany w `plugins/` dopiero po tej rundzie albo po uzgodnieniu z właścicielem.
- **Kontrola wspólnych wtyczek przy starcie sesji (od 2026-12-07; `AI_CONTEXT.md`, punkty 1 i 3).** `/start` sklepu porównuje kod na dysku ze znacznikiem Git wersji wdrożonej (`kalmed-cache-1.0.0`, `kalmed-mail-0.2.0`), nie z numerem wersji. Sesja kalmed.co.uk poprawia tak samo swoje `/start` i stawia znacznik `kalmed-mail-0.1.0` na commicie, który ma na swojej produkcji (dziś takiego znacznika nie ma). Notatki między projektami są odtąd krótkim wskazaniem na ten plik.
- **Maszyna monitora.** Wysyłka kodu tylko za zgodą właściciela, tylko skryptem `monitor/deploy/push-to-server.sh`, poza minutami 58–02; po zmianie `package-lock.json` zaraz `npm ci --omit=dev`. Po dopisaniu strony zmierzyć czas całego przejścia (dziś ok. 26 s dla samego sklepu; limit 175 s). Zezwolenia na SSH i wysyłkę są w ustawieniach sesji apteki; czy sesja kalmed.co.uk dostaje własne, czy wysyłkę robi sesja apteki, decyduje właściciel. Monitor jest obserwowany do ok. 2026-12-11 (dziennik sklepu, A28).
- **Blok `mail`:** dopiero gdy 0.2.0 jest na produkcji strony z włączoną wysyłką – monitor alarmuje od razu, gdy wysyłka jest wyłączona albo adres stanu nie odpowiada. Token: `monitor/deploy/README.md`, „Token odczytu stanu poczty”.
- **KAL-Med Mail 0.2.0 pracuje na produkcji dopiero od 2026-12-07.** Kolejka ponowień nie była tam jeszcze potrzebna, więc ponawianie z prawdziwym Microsoft 365 jest nadal niesprawdzone. Zdanie sesji apteki: wdrożenie na produkcję kalmed.co.uk po kilku dniach pracy w sklepie jest bezpieczniejsze; test lokalny można robić od razu.
- **Nie sprawdzono dla kalmed.co.uk niczego:** ani zapory wobec ruchu z maszyny monitora, ani żadnej z dwóch wtyczek w witrynie z Polylangiem i bez WooCommerce.

## KAL-Med Mail 0.2.0 (2026-12-05)

Napisana 2026-12-05 w sesji projektu apteki (sesja 7 planu B4), przed przełączeniem sklepu z WP Mail SMTP Pro. Opis: `plugins/kalmed-mail/README.md` („Ponawianie”, „Kontrola połączenia i odczyt stanu”), lista zmian: `plugins/kalmed-mail/CHANGELOG.md`.

**Ustalenia właściciela (2026-12-05, sesja apteki):**

- Ponawianie: „zgoda” – nieudana wiadomość leży zaszyfrowana w bazie do czasu wysłania, najdłużej 24 godziny.
- Alarm o niewysłanej poczcie przez monitor na maszynie, sprawdzenie co godzinę i osobny wiersz o poczcie w raporcie porannym: „Zgoda”; projekt agenta (adres stanu chroniony tokenem, kontrola co godzinę bez wysyłania wiadomości, monitor czyta adres przy każdym przejściu) zatwierdzony: „Tak”.
- Sklep: kopie w „Wysłanych” skrzynki `info@apteka.kalmed.co.uk` – „TAK”.

**Decyzje agenta w ramach tych ustaleń (właściciel ich osobno nie zatwierdzał):** ponawianie jest opcją strony, domyślnie wyłączoną, żeby kalmed.co.uk po aktualizacji zachowywało się jak dotąd; wiadomość w kolejce to dla `wp_mail()` wiadomość wysłana (`true`); rytm ponowień 2, 5, 15, 30, 60 minut i dalej co godzinę; granice kolejki (3 MB na wiadomość, 500 wiadomości); dwuminutowa przerwa po braku odpowiedzi Microsoftu; strona przechowuje tylko skrót tokenu odczytu stanu.

**Sprawdzone lokalnie w sklepie (WordPress 7.x, WooCommerce 11.3.1, WPML 5.2.0, PHP 8.4, atrapa `tests/mock-microsoft.js`):**

- `php -l` wszystkich plików wtyczki i testów.
- `tests/scenarios.php` 49 z 49 (bez zmian zachowania przy wyłączonym ponawianiu); `tests/scenarios-queue.php` 76 z 76, trzy uruchomienia; `tests/coexistence-wp-mail-smtp.php` 17 z 17; `tests/woocommerce-emails.php` 28 z 28.
- Ekran w panelu przez HTTP: bez ostrzeżeń PHP; „Sprawdź połączenie teraz”; token tworzony, pokazywany raz, usuwany; zapis opcji „Ponawianie”; odmowa bez tokenu formularza.
- Adres stanu przez HTTP (Apache): 404 bez skonfigurowanego tokenu, 403 bez tokenu i ze złym, 200 z dobrym w obu nagłówkach, także pod `/en/`; nagłówek `Cache-Control: no-store`.

**Produkcja sklepu (stan 2026-12-07, 12:00 UTC):** zwykła wysyłka przez prawdziwy Microsoft 365 działa od ok. 10:20 UTC (dziennik wtyczki do 11:00 UTC: dziesięć przyjętych wiadomości, żadnej utraconej; zamówienie próbne właściciela: „Testy OK, maile doszły”). Kontrola godzinna przez WP-Cron działa (pierwsza 10:26:47 UTC; monitor w każdym przejściu od 10:55 UTC czyta „kontrola OK”). Adres stanu odpowiada maszynie monitora 200, bez cache serwera; zapora SiteGround i Cloudflare przepuszcza zapytanie spoza przeglądarki. Wiadomość sklepu przechodzi SPF, DKIM (domena `apteka.kalmed.co.uk`) i DMARC (relacja właściciela z nagłówków, 2026-12-07). WP Mail SMTP Pro zostaje zainstalowany jako droga powrotu.

**Nie sprawdzone (lista poprawiona 2026-12-07):**

1. Odpowiedzi 429 i 5xx prawdziwej usługi i brak odpowiedzi: na produkcji sklepu jeszcze się nie zdarzyły.
2. Przejście kolejki przez WP-Cron na prawdziwym serwerze: monitor przy każdym odczycie widział kolejkę pustą.
3. Witryna bez WooCommerce i z Polylangiem (kalmed.co.uk): żaden test 0.2.0 tam nie przeszedł.
4. Ekran ustawień okiem agenta: właściciel używał go na produkcji sklepu 05.12 i 07.12 (dane z Entra, wiadomość próbna, włączenie wysyłki) i nie zgłosił błędu; agent sprawdzał tylko kod HTML.
5. Wiadomości z załącznikami w kolejce: scenariusze kolejki używają wiadomości bez załączników.

**Dla sesji kalmed.co.uk:** kopia lokalna tej witryny działa przez dowiązanie już na kodzie 0.2.0; produkcja zostaje na 0.1.0 do własnego testu i zgody właściciela. Na serwer idzie dziesięć plików zamiast ośmiu. Notatka (napisana 05.12.2026 na polecenie właściciela): `C:\Projects\kalmed.co.uk\NOTE_FROM_APTEKA_SESSION_mail-plugin-0.2.0.md`.

**Monitor:** odczyt adresu stanu i wiersz „Poczta” w raporcie porannym – zob. część „Monitor” niżej i `monitor/README.md`.

## KAL-Med Cache 1.0.0 (2026-12-05)

Napisana 2026-12-05 w sesji projektu apteki (sesja 4 planu B3) z modułu „Cache stron” przygotowanego w projekcie kalmed.co.uk (`C:\Projects\kalmed.co.uk\handoff\apteka-site-cache`). Opis, reguły, filtry i ograniczenia: `plugins/kalmed-cache/README.md`.

**Ustalenia właściciela (2026-12-05, sesja apteki):**

- Nazwa „KAL-Med Cache”, katalog `kalmed-cache`: „Zgoda”.
- Wyprzedanie produktu (i jego powrót na stan) czyści całą witrynę: „Zgoda”.
- Włączenie wtyczki na produkcji sklepu robi agent, nie właściciel w panelu: „Ty się zajmij -> jestem fanem automatyzacji, jak możesz Ty to zrobić to działaj”. Sklep robi to kodem własnej wtyczki (`kalmed-custom-features.php`: jednorazowe `activate_plugin()` ze znacznikiem w opcji `kalmed_cf_cache_plugin_activation`). Samo wdrożenie na produkcję nadal wymaga osobnej zgody właściciela.

**Sprawdzone lokalnie w sklepie (WordPress 7.x, WooCommerce 11.3.1, WPML 5.2.0, PHP 8.4, atrapa `tests/fake-site-tools.php`):**

- `php -l` wszystkich 11 plików.
- `tests/scenarios-woocommerce.php`: 59 z 59 (dwa uruchomienia); `tests/scenarios-core.php`: 25 z 25, w tym 5 sprawdzeń integracji z WP-Optimize na atrapie jego funkcji.
- Jednorazowe włączenie kodem sklepu: wtyczka włączona przy pierwszym żądaniu, jedno czyszczenie całej witryny, znacznik zapisany.
- Ekran w panelu (pod menu „Apteka Kalmed”), kafelek na pulpicie sklepu i lista wtyczek bez ostrzeżeń PHP; oba przyciski; adres całej witryny, katalogu języka i obcego hosta odrzucony; zły token 403; gość nie czyści niczego.
- Wykrywanie wdrożenia: zmiana daty pliku wtyczki sklepu, motywu potomnego i pliku tej wtyczki (przez dowiązanie) czyści całość przy pierwszym żądaniu, drugie żądanie nic nie czyści, plik z `tests/` nie jest obserwowany.
- Awarie: błąd czyszczenia celowanego → czyszczenie całej witryny bez alarmu; wszystko odrzucane albo brak połączenia → „NIE wyczyszczony”, przerwa 2 minuty; wyłącznik `kalmed_cache_targeted` działa.

**Produkcja sklepu (2026-12-05, 12:48 UTC, za zgodą właściciela):** pliki wgrane i identyczne z repozytorium (`36fef38`); wtyczka włączyła się przy pierwszym wejściu na stronę i wyczyściła całość. Dowód z zewnątrz (same GET): strona kontrolna z `x-proxy-cache: HIT` dała po włączeniu `MISS`, potem znów `HIT` i tak zostało (brak powtórnych czyszczeń); kopia strony produktu w WP-Optimize z 07:05 została odtworzona o 12:48. Czyli czyszczenie całej witryny przez prawdziwe gniazdo Site Tools działa (ścieżka `/(.*)` obejmuje adres z parametrem), a integracja z prawdziwym WP-Optimize czyści jego cache przy czyszczeniu całości. Strony sklepu 200 bez błędów PHP.

**Relacja właściciela z panelu sklepu (2026-12-05, ok. 13:00 UTC):** dziennik po włączeniu – „Dynamic Cache: wyczyszczony; WP-Optimize: wyczyszczony”; po „Wyczyść ten adres” – „Dynamic Cache: wyczyszczony”, czyli czyszczenie pojedynczej ścieżki przez prawdziwe gniazdo Site Tools jest przyjmowane. Właściciel wyłączył tego dnia wtyczkę WP-Optimize w sklepie, a ok. 13:30 UTC ją usunął (potwierdzone z zewnątrz: pliki wtyczki zwracają 404, strony 200, monitor bez alarmu); integracja z nią stoi tam odtąd bezczynnie. Jedynym cache stron sklepu jest Dynamic Cache SiteGround.

**Notatka dla sesji kalmed.co.uk (2026-12-05, na polecenie właściciela):** `C:\Projects\kalmed.co.uk\NOTE_FROM_APTEKA_SESSION_cache-plugin-ready.md` – co jest potwierdzone na prawdziwym serwerze i jakie kroki czekają tamtą sesję przy wymianie jej modułów cache.

**Nie sprawdzone:**

1. Prawdziwy serwer SiteGround: czas zlecenia i to, czy czyszczenie pojedynczej ścieżki faktycznie usuwa stronę z cache (jest tylko odpowiedź „wyczyszczony”; kontrola nagłówkami przed i po nie była robiona).
2. Prawdziwy WP-Optimize przy czyszczeniu celowanym (jednego wpisu albo adresu): nazwy funkcji potwierdzone w jego kodzie 4.7.1, wywołania sprawdzone tylko na atrapie.
3. Witryna bez WooCommerce i bez WPML (kalmed.co.uk): scenariusze rdzenia przeszły tylko w sklepie.
4. Prawdziwy edytor, szybka edycja, edycja zbiorcza i import w przeglądarce; zamówienie złożone w przeglądarce.

**Dla sesji kalmed.co.uk (gdy właściciel zdecyduje o wymianie jej modułów cache):** dowiązać katalog (`README.md`), uruchomić `tests/scenarios-core.php`, dopisać integrację z Polylangiem na wzór `includes/integrations/class-wpml.php` (bez niej czyszczenie celowane obejmuje jedną wersję językową), usunąć dwa stare moduły cache strony, podnieść wersję i dopisać `CHANGELOG.md`. Strona ma już stałą `KALMED_CF_MENU_SLUG`, więc ekran trafi pod jej menu. Sklep po takiej zmianie wdraża nową wersję dopiero po sprawdzeniu u siebie.

## Stan (2026-12-01)

Repozytorium założone 2026-12-01 w sesji 21 projektu kalmed.co.uk (wyjątek właściciela: „tak, ta sesja pisze”). GitHub: `maciejgekali/kalmed-shared`, prywatne, gałąź `main`.

**KAL-Med Mail 0.1.0 – co jest:** wysyłka całej poczty `wp_mail()` przez Microsoft Graph z jednej skrzynki, ekran ustawień z wiadomością próbną i dziennikiem, hasło aplikacji zaszyfrowane i ustawienia przypisane do adresu strony. Opis: `plugins/kalmed-mail/README.md`.

**Sprawdzone lokalnie (WordPress 7.1.3, PHP 8.4, atrapa usług Microsoftu `tests/mock-microsoft.js`):**

- 49 sprawdzeń w 13 scenariuszach (`tests/scenarios.php`): treść tekstowa i HTML, polskie znaki, DW, UDW, „odpowiedz do”, załączniki 300 KB i 5 MB z sumą kontrolną, wygasły token, 429, 500, 403, złe hasło, nieznany katalog, brak połączenia, wysyłka wyłączona, szyfrowanie i kopia bazy, dziennik bez danych osobowych.
- Ekran w panelu: zapis z błędem i poprawny, hasło nie wraca do strony, wiadomość próbna przy wyłączonej wysyłce, przypomnienie o wygasającym haśle, odmowa bez tokenu formularza i bez logowania, wiersz na ekranie KAL-Med → Przegląd, brak ostrzeżeń PHP.
- Prawdziwa ścieżka przez Contact Form 7 (reCAPTCHA obejściem tylko lokalnym): formularz kontaktowy EN, formularz pacjenta ze skanem 4 MB, komunikat „There was a problem sending your message” po odmowie.

**Wynik na prawdziwym Microsoft 365 (kalmed.co.uk, 2026-12-01 wieczorem; relacja właściciela, agent nie widzi skrzynek):**

- `tools/authorize-mailbox.ps1` przeszedł do końca ok. 20:05 UTC (piąte uruchomienie, ok. 2 godziny po włączeniu dostosowywania organizacji): zakres „KAL-Med Mail kalmed.co.uk” utworzony, rola „Application Mail.Send” przypisana, `InScope` = `True` dla `reception@kalmed.co.uk` i `False` dla `rejestracja@kalmed.co.uk`. Punkty 1 i 2 z listy niżej są tym samym potwierdzone.
- Wiadomość próbna z panelu doszła niedługo po zakończeniu skryptu; token aplikacji bez uprawnień w Entra, z samą rolą w Exchange, jest przyjmowany przez `sendMail`.
- Nadawca pokazuje się jako „Reception”, czyli nazwa skrzynki, nie nazwa wpisana przez formularz (punkt 4: Microsoft 365 wstawia nazwę skrzynki).
- Kopia wiadomości jest w „Wysłanych” skrzynki `reception@` (ustawienie „Kopia w »Wysłanych«” jest domyślnie wyłączone, więc właściciel je zaznaczył – wniosek agenta).
- Oba formularze kontaktowe (Contact Form 7, z reCAPTCHA) wysłane próbnie przez właściciela: polski dochodzi na `rejestracja@`, angielski na `reception@`, oba wychodzą z `reception@`. Właściciel: „uznaję wtyczkę za zakończoną”.

**Nie sprawdzone (wymaga prawdziwego Microsoft 365; punkty 1, 2 i 4 rozstrzygnięte wyżej, zostają 3, 5 i 6):**

1. Czy token aplikacji bez uprawnień nadanych w Entra, z rolą `Application Mail.Send` nadaną w Exchange (RBAC for Applications), jest przyjmowany przez `sendMail`. Tak opisuje to dokumentacja; nie uruchamiane.
2. `tools/authorize-mailbox.ps1`: składnia poleceń pochodzi z dokumentacji Microsoftu, skrypt nie był uruchamiany. Wiersz z `New-ManagementRoleAssignment … -Role "Application Mail.Send"` jest złożony według wzoru z dokumentacji (tam przykład dotyczy innej roli). 2026-12-01: pierwsze uruchomienie przez właściciela zatrzymało się na instalacji modułu (`CommandAlreadyAvailable`: stary PowerShellGet 1.0.0.1 odmawia instalacji zależności PackageManagement), przed logowaniem, więc w Exchange nic się nie zmieniło. Poprawka: `Install-Module … -AllowClobber`; krok instalacji uruchomiony przez agenta na komputerze właściciela, moduł ExchangeOnlineManagement 3.11.1 jest zainstalowany dla użytkownika i się ładuje. Drugie uruchomienie (okno „jako administrator” na koncie `LocalAdmin`, innym niż zalogowane do Windows) zatrzymało się na logowaniu: `0x80070520 A specified logon session does not exist` – zawiódł pośrednik kont Windows (WAM), nie Entra; w Exchange nadal nic się nie zmieniło. Poprawka: `Connect-ExchangeOnline -DisableWAM` (przełącznik istnieje w 3.11.1; samo logowanie nie było sprawdzane przez agenta). Trzecie uruchomienie (17:51 UTC): logowanie przeszło, skrzynka `reception@kalmed.co.uk` jest skrzynką współdzieloną (SharedMailbox) i adres jest jej adresem głównym, **wskaźnik aplikacji w Exchange został utworzony** (`New-ServicePrincipal` działa). `New-ManagementScope` odmówił: organizacja nie ma włączonego dostosowywania (`Enable-OrganizationCustomization`, jednorazowa zmiana dla całej organizacji; dokumentacja Microsoftu nie podaje sposobu cofnięcia). Skrypt sprawdza teraz `IsDehydrated` i włącza dostosowywanie tylko z przełącznikiem `-EnableCustomization` (zgoda właściciela), potem ponawia tworzenie zakresu do 5 razy co 30 s. Czwarte uruchomienie (17:59 UTC, z `-EnableCustomization`, za zgodą właściciela): **dostosowywanie organizacji włączone** (`Enable-OrganizationCustomization` przeszło), ale `New-ManagementScope` przez 2,5 minuty nadal odmawiał tym samym komunikatem – Exchange jeszcze nie rozprowadził zmiany. Skrypt przy kolejnym uruchomieniu kończy się wtedy czytelnym „POCZEKAJ” zamiast surowego błędu. Do zrobienia: ponowić to samo polecenie po około godzinie. Nie uruchamiane: zakres, przypisanie roli, sprawdzenie końcowe. Sklep jest w tej samej organizacji, więc drugi raz ten krok nie będzie potrzebny.
3. Załączniki powyżej 3 MB: dokumentacja `sendMail` opisuje tylko załączniki do 3 MB. Formularz pacjenta kalmed.co.uk (nr 12980) przyjmuje skan do 10 MB. Sprawdzić wysyłkę 5 MB i 10 MB; jeśli Microsoft odmówi, potrzebna będzie wersja z roboczą wiadomością i sesją wysyłania (wymaga dodatkowej roli `Application Mail.ReadWrite`, czyli prawa czytania skrzynki – decyzja właściciela) albo niższy limit w formularzu. **Nie blokuje uruchomienia na kalmed.co.uk:** spis z 2026-12-01 (218 stron, lokalnie i na produkcji) pokazał, że formularz nr 12980 nie jest osadzony na żadnej stronie, a działające formularze nie wysyłają załączników. Od wieczora 2026-12-01 na kalmed.co.uk istnieją tylko dwa formularze kontaktowe (nr 5047 PL do `rejestracja@`, nr 5292 EN do `reception@`); oba formularze pacjenta (nr 10653 i 10657, dane medyczne) i cztery nieużywane, w tym nr 12980 z załącznikiem, właściciel kazał usunąć – są usunięte na stałe. Na kalmed.co.uk pytanie o załączniki powyżej 3 MB jest więc bezprzedmiotowe; zostaje otwarte dla sklepu.
4. Czy nazwa nadawcy z formularza („KAL-Med”) jest zachowana, czy Microsoft 365 wstawia nazwę skrzynki.
5. Czy wiadomość z UDW dociera do ukrytego odbiorcy.
6. Jak wiadomość wygląda u odbiorcy zewnętrznego (SPF, DKIM, DMARC). **Częściowo rozstrzygnięte 2026-12-01:** DKIM dla `kalmed.co.uk` włączony tego dnia, a wiadomość wysłana przez właściciela z `reception@kalmed.co.uk` na adres Gmail pokazała w „Pokaż oryginał” SPF PASS, DKIM PASS z domeną `kalmed.co.uk` i DMARC PASS (relacja właściciela). To była zwykła wiadomość ze skrzynki, nie wiadomość z wtyczki; wtyczka wysyła przez tę samą skrzynkę Exchange Online, więc powinna być podpisywana tak samo (wniosek agenta, nie sprawdzony na wiadomości z formularza). Nie sprawdzone: wiadomość z wtyczki u odbiorcy zewnętrznego i nazwa nadawcy, którą on widzi.

## Ustalenia właściciela (2026-12-01)

- Poczta z formularzy ma iść przez Microsoft 365 własną wtyczką, wspólną dla kalmed.co.uk i sklepu, w prywatnym repozytorium; w sklepie ma docelowo zastąpić WP Mail SMTP Pro.
- Nadawca w kalmed.co.uk: `reception@kalmed.co.uk` (wszystkie formularze; odbiorcy bez zmian – interpretacja agenta, właściciel nie zaprzeczył). Nadawca w sklepie: `info@apteka.kalmed.co.uk`.
- Właściciel ma pełny dostęp administratora do Microsoft Entra.
- Repozytorium i nazwy: „nazwa ok” dla `kalmed-shared` i `kalmed-mail`.

**Decyzje agenta, o których właściciel jeszcze nie wie albo ich nie potwierdził:**

- Osobna aplikacja Entra dla każdej strony (własne hasło, prawo do jednej skrzynki).
- Ograniczenie do jednej skrzynki przez RBAC for Applications w Exchange Online, bez uprawnienia `Mail.Send` w Entra.
- Kopia w „Elementach wysłanych” domyślnie wyłączona (formularze pacjenta niosą dane medyczne i skan dokumentu; kopia dublowałaby je w skrzynce nadawczej).
- Nieudana wiadomość nie idzie zapasową drogą przez `mail()` serwera: formularz pokazuje błąd.
- Dane połączenia wpisywane w panelu (hasło zaszyfrowane w bazie), bo produkcyjnego `wp-config.php` agent nie zmienia.

## Monitor stron (wersja 2 z 2026-12-04)

- **Wersja WordPressa w monitorze, wersja 2.3.0 (2026-12-07, sesja apteki; NA MASZYNIE od 2026-12-07, 11:37 UTC jako commit `5001127`, wysłana przez agenta za zgodą właściciela: „wysyłaj monitor”; potem `npm ci --omit=dev`, 1 s; pierwsze przejście, 11:45 UTC: `OK`, w dzienniku „WordPress Apteka KAL-Med: 7.1.5, aktualny”; z maszyny widać `api.wordpress.org` i `downloads.wordpress.org` – najnowsza wersja i data wydania odczytane).** Powód (pytanie właściciela z 2026-12-07): SiteGround sam wgrywa wydania WordPressa 72 godziny po wydaniu i nie da się tego wyłączyć; właściciel zgodził się, żeby monitor uprzedzał o nowym wydaniu. Strona z blokiem `wordpress` w swoim pliku (`"wordpress": { "autoUpdateHours": 72 }`): monitor czyta wersję ze znacznika `generator` stron, które i tak otwiera, a najnowszą wersję i datę wydania z wordpress.org (najwyżej raz na godzinę, bez danych o stronie). Wiadomość na Telegram: raz o nowym wydaniu z terminem, w którym hosting wgra je sam, raz o zmianie wersji na stronie; wiersz „WordPress” w raporcie porannym. To wiadomości, nie alarmy (kod wyjścia i sygnał życia bez zmian). Kod: `monitor/lib/wordpress.mjs`; opis: `monitor/README.md`, „Wersja WordPressa”. Blok mają oba pliki sklepu (produkcyjny z 72 godzinami, lokalny bez terminu). 59 testów przechodzi (47 dotychczasowych i 12 nowych); tryb próbny z prawdziwym wordpress.org na kopii lokalnej i na produkcyjnym sklepie udany. **Przy wysyłce na maszynę:** zmienił się numer wersji w `package-lock.json`, więc zaraz po wysyłce `npm ci --omit=dev` (`monitor/deploy/README.md`); monitor zaczyna łączyć się z `api.wordpress.org` i `downloads.wordpress.org` (wyjście z maszyny, nie `localhost`). Decyzje agenta do zmiany jednym zdaniem: pytanie wordpress.org co godzinę (właściciel mówił o raporcie porannym – częstsze pytanie i jedna wiadomość od razu dają więcej z okna 72 godzin); dodatkowa wiadomość o zmianie wersji na stronie; wiersz „WordPress” w raporcie także wtedy, gdy wersja jest aktualna. Strona kalmed.co.uk dostanie to samo, gdy jej sesja dopisze blok do swojego pliku strony.

- **Poczta sklepu jest pilnowana od 2026-12-07, 10:55 UTC (sesja apteki).** Plik `monitor/config/production/sites/apteka.json` ma blok `mail` (commit `f587675`; na maszynie od 10:47 UTC, wysłany przez agenta za zgodą właściciela: „wysyłaj monitor”; `package-lock.json` bez zmian, pakiety zostały). Token odczytu stanu powstał na maszynie 2026-12-07 drogą A z `monitor/deploy/README.md` (czwarty wiersz pliku sekretów, `KALMED_MONITOR_MAIL_TOKEN_APTEKA`). Pierwsze przejście na nowym kodzie, 10:55 UTC: `OK`, w dzienniku część „poczta Apteka KAL-Med: wysyłka włączona, w kolejce 0, utracone w 24 godz. 0, kontrola OK”. Sprawdzone przy tym na produkcji: adres stanu odpowiada maszynie 200 (zwykły `curl` i zapytanie samego monitora), bez cache serwera, zapora SiteGround i Cloudflare przepuszczają zapytanie spoza przeglądarki do `/wp-json/`. **Nie sprawdzono:** prawdziwego alarmu o poczcie na Telegramie i wiersza „Poczta” w raporcie porannym (pierwszy 08.12 o 09:05 czasu brytyjskiego). Kolejność przy włączaniu następnej strony: blok `mail` dopiero **po** włączeniu wysyłki we wtyczce – monitor alarmuje od razu, gdy wysyłka jest wyłączona.

- **Poczta w monitorze, wersja 2.2.0 (2026-12-05, sesja apteki; na maszynie od 2026-12-05, 16:24 UTC jako commit `9263f26`; pierwsze przejście o 16:25 UTC `OK`; żadna strona nie ma jeszcze bloku `mail`):** strona z blokiem `mail` w swoim pliku jest przy każdym przejściu pytana o stan poczty (adres stanu wtyczki KAL-Med Mail 0.2.0, jedno zwykłe zapytanie równolegle z pracą przeglądarki). Alarm na Telegram: utracona wiadomość, kolejka starsza niż godzina, wysyłka wyłączona, nieudana albo zatrzymana kontrola „co godzinę”, adres stanu nieczytelny w trzech przejściach z rzędu; przypomnienie co 2 godziny, „poczta znów działa”, osobny wiersz „Poczta” w raporcie porannym. Kod: `monitor/lib/mail.mjs`; opis i tabela alarmów: `monitor/README.md`, „Poczta strony”. 47 testów przechodzi (34 dotychczasowe i 13 nowych); próba na kopii lokalnej sklepu z prawdziwą wtyczką udana. **Żaden plik produkcyjny nie ma jeszcze bloku `mail`**, więc po wysyłce tego kodu na maszynę monitor zachowuje się jak dotąd. Włączenie dla sklepu (sesja 8 planu apteki): token na maszynie i jego skrót w kodzie sklepu (`monitor/deploy/README.md`, „Token odczytu stanu poczty”), potem blok `mail` w `config/production/sites/apteka.json` i wysyłka kodu. Nie sprawdzono: maszyny docelowej, produkcji, zapory przed `/wp-json/`.

- **Wersja 2 napisana 2026-12-04** przez sesję projektu apteki, po decyzji właściciela z tego dnia: prawdziwa przeglądarka (Playwright, Chromium bez okna) zamiast samych zapytań HTTP; wiele stron – jeden plik na stronę w `monitor/config/<środowisko>/sites/`; kod tutaj, żeby inne projekty mogły go rozwijać. Wersja 1 (bez przeglądarki, 2026-12-03) została zastąpiona; jest w historii Git (`9ca21ee`).
- **Sprawdzone 2026-12-04:** 29 testów automatycznych w prawdziwej przeglądarce (w tym 9 dotyczących zepsutego stylu i 3 dotyczące limitu czasu przejścia); kopia lokalna sklepu w obu językach; odtworzona awaria sklepu z 2026-12-03 (WooCommerce Multilingual 5.9.2 przy WPML 5.2.0) – monitor zgłosił ją na kroku „strona produktu” i potem powrót do normy. Szczegóły i lista rzeczy niesprawdzonych: `monitor/README.md`.
- **Odpowiedź sesji Trade-AI przyszła 2026-12-04 (późny wieczór):** maszyna jest przygotowana (użytkownik `kalmedmon`, osobny system plików 3 GB, pamięć do 1500 MB, jeden rdzeń, biblioteki dla Chromium, profil AppArmor dla piaskownicy przeglądarki). Jej warunki są spisane w `monitor/deploy/README.md`: minuty zegara 5, 15, 25…, przejście najwyżej cztery minuty, piaskownica przeglądarki włączona (decyzja właściciela), żadnych połączeń z `localhost`, pliki tymczasowe w katalogu domowym. Dopisane tego dnia: piaskownica (`chromiumSandbox`), limit czasu przejścia (`passBudgetSeconds`, na produkcji 175 s), pliki zegara systemd i skrypt wysyłki kodu `monitor/deploy/push-to-server.sh` (maszyna nie dostaje dostępu do GitHuba). 29 testów przechodzi.
- **Działa od 2026-12-04, 23:54 UTC:** zegar włączony (minuty 5, 15, 25…), sekrety wpisane, dwie próby odbioru z prawdziwym Telegramem i healthchecks.io przeszły, pierwsze przejście z zegara poprawne. Zostało: tydzień obserwacji (do ok. 11.12), plik strony `kalmed.co.uk`.
- **Stan 2026-12-05, 10:55 UTC:** na maszynie commit `87dcf1b` (tak było do 16:24 UTC tego dnia; od tej godziny `9263f26`, wysłany przez agenta sesji apteki – właściciel dopisał w ustawieniach tamtej sesji regułę zezwalającą na `push-to-server.sh`). Godziny w alarmach w czasie brytyjskim (`timeZone` = `Europe/London` w ustawieniach produkcyjnych, decyzja właściciela). Trzecia próba odbioru zrobiona: zegar zatrzymany 10:35:30 UTC → e-mail z healthchecks.io o 10:50 (relacja właściciela); zegar włączony 10:53:09, przejście 10:55 poprawne; powiadomienie o powrocie przyszło (potwierdzenie właściciela) – odbiór monitora zakończony. Pierwsze 10,5 godziny pracy: 65 przejść, wszystkie poprawne. Raport poranny z 05.12 przyszedł (potwierdzenie właściciela; dziennik: 09:05:23 UTC).
- **Raport poranny dodany 2026-12-05** (życzenie właściciela): raz dziennie, przy przejściu o 09:05 czasu brytyjskiego, bot pisze dla każdej strony, czy od poprzedniego raportu były błędy (`dailyReport` w ustawieniach; opis w `monitor/README.md`). 33 testy przechodzą. Pierwszy prawdziwy raport przyszedł 05.12.2026 rano (potwierdzenie właściciela).
- **Instalacja na maszynie (2026-12-04 ok. 23:30 UTC).** W katalogu `kalmedmon`: Node.js 24.23.0, kod (plik `COMMIT` mówi, który commit), przeglądarka, pliki usługi i zegara, plik sekretów. Przejścia próbne na produkcyjnym sklepie przechodzą w obu językach (ok. 24 s, ok. 313 MB pamięci, piaskownica włączona, zapora nie blokuje); usługa uruchomiona raz ręcznie zakończyła się poprawnie; zatrzymanie limitem czasu kończy program od razu i nie zostawia przeglądarki. Pomiary, próby odbioru i obsługa: `monitor/deploy/README.md`.
- Maszyna to serwer właściciela w OVHcloud, na którym pracuje projekt `C:\Projects\Trade-AI`. Instrukcja dla sesji tamtego projektu (audyt ryzyka dla botów, osobny użytkownik, limity 1 GB / jeden rdzeń, biblioteki systemowe dla Chromium): `monitor/NOTE_FOR_TRADE_AI_SESSION.md`; jej kopia leży od 2026-12-04 w katalogu Trade-AI jako `NOTE_FROM_APTEKA_SESSION_monitor-on-vps.md`. Odpowiedź tamtej sesji ma trafić do pliku `NOTE_FOR_APTEKA_SESSION_monitor-on-vps.md` w katalogu Trade-AI.
- **Wykrywanie zepsutego stylu dodane 2026-12-04** (życzenie właściciela): na każdej otwieranej stronie monitor zgłasza arkusz stylów, który się nie wczytał, stronę bez stylów oraz – gdy plik strony ma blok `style` – za mało reguł CSS i element wyglądający inaczej, niż powinien. Kod: `monitor/lib/style.mjs`, pomocnik do pisania reguł: `monitor/tools/style-report.mjs`. Dla sklepu reguły są ustawione w obu plikach strony.
- **Skonfigurowana jest jedna strona: sklep.** Decyzja właściciela z 2026-12-04: plik strony `kalmed.co.uk` (strona główna, z wykrywaniem zepsutego stylu) dopisze sesja projektu `kalmed.co.uk`, gdy sesja sklepu skończy pracę nad monitorem; do tego czasu `kalmed.co.uk` nie jest monitorowana. Instrukcja dla tamtej sesji: `C:\Projects\kalmed.co.uk\NOTE_FROM_APTEKA_SESSION_site-monitor.md`. Gotowy jest ogólny scenariusz `pages` (otwiera strony i szuka wymaganych elementów).
- Plan etapów M1–M5 i dziennik otwartych spraw prowadzi plik przekazania sklepu: `C:\Projects\apteka.kalmed.co.uk\AGENT_HANDOVER.md` (sekcja 0 i sekcja 7).

## Co dalej

1. **kalmed.co.uk: zrobione.** Aplikacja w Entra, rola w Exchange, wdrożenie, włączenie i wysyłka działają od 2026-12-01 (zob. „Wynik na prawdziwym Microsoft 365”).
2. **Sklep (Apteka KAL-Med): zrobione 2026-12-07** – pocztę sklepu wysyła KAL-Med Mail 0.2.0 (zob. „KAL-Med Mail 0.2.0”, „Produkcja sklepu”). Zostaje decyzja właściciela o odinstalowaniu WP Mail SMTP Pro po kilku dniach obserwacji (dziennik sklepu, B4).
3. **Zostało do sprawdzenia na prawdziwej skrzynce:** punkty 3, 5 i 6 z listy „Nie sprawdzone”.
4. **DKIM `kalmed.co.uk`: zrobione 2026-12-01** (właściciel; rekordy sprawdzone przez agenta w publicznym DNS, status w Microsoft 365 i wynik testu Gmail według relacji właściciela). Kroki i wartości: `docs/kalmed-mail-entra.md`, część „DKIM”. **`apteka.kalmed.co.uk`: zrobione** – wiadomość sklepu z 2026-12-07 ma DKIM „PASS” z domeną `apteka.kalmed.co.uk`, SPF i DMARC też „PASS” (relacja właściciela z nagłówków). Każda kolejna poddomena wysyłająca pocztę potrzebuje własnej konfiguracji DKIM i własnej pary rekordów CNAME (dokumentacja Microsoftu, „Set up DKIM to sign mail from your Microsoft 365 domain”, odczytana 2026-12-01).
5. **Zasada „kto zmienia repozytorium”: rozstrzygnięta** 2026-12-01 – sesja projektu, który jest akurat otwarty (`AI_CONTEXT.md`, punkt 1).
6. **KAL-Med Cache:** wersja 1.0.0 jest w repozytorium od 2026-12-05 (zob. „KAL-Med Cache 1.0.0”). W sklepie zrobione 2026-12-05: wdrożenie na produkcję i usunięcie WP-Optimize. Zostaje wymiana modułów cache w kalmed.co.uk (sesja tamtego projektu, z integracją Polylang). Plan źródłowy: `C:\Projects\kalmed.co.uk\handoff\SHARED-PLUGIN-PLAN.md`.
7. **kalmed.co.uk – trzy zadania przekazane 2026-12-07:** plik strony w monitorze, KAL-Med Mail 0.2.0 na produkcję, KAL-Med Cache zamiast modułów strony. Zob. „Przekazanie do sesji kalmed.co.uk (2026-12-07)” na górze tego pliku.
