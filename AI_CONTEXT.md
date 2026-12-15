# AI_CONTEXT – zasady pracy we wspólnym repozytorium kalmed-shared

Wspólne wtyczki WordPress dla kalmed.co.uk (`C:\Projects\kalmed.co.uk`) i sklepu Apteka KAL-Med. Stan prac: `HANDOVER.md`.

## 1. Kto zmienia to repozytorium

- **Jedna sesja naraz.** Właściciel nigdy nie prowadzi dwóch sesji jednocześnie.
- **Zmienia sesja projektu, który jest akurat otwarty** (właściciel, 2026-12-01 wieczorem: „chcę, żeby zmieniała wspólną wtyczkę sesja projektu, który jest akurat otwarty – prowadzę reżim: jeden projekt / sesja w jednym momencie”). Sesja strony, sesja sklepu i sesja otwarta w tym repozytorium mają to samo prawo; notatka `NOTE_FROM_…` nie jest warunkiem zmiany.
- Ta zasada zastępuje wcześniejszą („wspólną wtyczkę zmienia tylko sesja otwarta w jej własnym repozytorium”) i wyjątek z 2026-12-01 dla pierwszej wersji KAL-Med Mail.
- Sesja, która zmienia wtyczkę z projektu strony albo sklepu: czyta najpierw ten plik i `HANDOVER.md`, sprawdza `git status` tego repozytorium (czy poprzednia sesja niczego nie zostawiła), commituje i wypycha zmiany **tutaj**, a w pliku przekazania własnego projektu zapisuje tylko, która wersja jest u niej wdrożona.
- Stan wspólnych narzędzi (która wersja jest gdzie, co sprawdzono, co czeka) zapisuje się tylko w `HANDOVER.md` tego repozytorium. Notatka `NOTE_FROM_…` w drugim projekcie zostaje sposobem przekazania wiadomości, ale jest krótkim wskazaniem na odpowiednią część `HANDOVER.md` (co się zmieniło i gdzie o tym przeczytać), nie kopią stanu: kopia starzeje się po pierwszej zmianie (zasada z 2026-12-07, zgoda właściciela w sesji sklepu).

## 2. Jedna wersja dla obu stron

- Nie ma gałęzi „dla kliniki” i „dla sklepu”. To, co dotyczy jednej strony, jest ustawieniem tej strony (panel, stałe w `wp-config.php`, filtr z jej własnej wtyczki `kalmed-custom-features`).
- Żadnych sekretów w repozytorium: haseł aplikacji, tokenów, danych FTP. Hasła wpisuje właściciel w panelu strony.
- Adresy skrzynek, identyfikatory aplikacji Entra i nazwy menu nie są wpisane w kod.
- Zmiana zrobiona dla jednej strony nie trafia sama na drugą: druga strona wdraża ją po sprawdzeniu u siebie lokalnie.

## 3. Wersje i wydania

- Każda zmiana, która ma trafić na produkcję: nowy numer wersji w nagłówku wtyczki i w stałej `VERSION`, wpis w `CHANGELOG.md` wtyczki.
- `HANDOVER.md` zapisuje, która wersja jest na której produkcji. To samo zapisuje plik przekazania projektu strony.
- Każda wersja wdrożona na produkcję dostaje znacznik Git `<wtyczka>-<wersja>` na wdrożonym commicie (np. `kalmed-cache-1.0.0`), wypchnięty przez `git push origin <znacznik>`. Znacznika się nie przesuwa. Plik przekazania projektu strony zapisuje, który znacznik jest na jego produkcji.
- Start sesji projektu strony porównuje kod na dysku ze znacznikiem swojej wersji wdrożonej, a nie numery wersji: `git diff --stat <znacznik> -- plugins/<wtyczka>` i `git status --short -- plugins/<wtyczka>`. Każda różnica poza dokumentami (`*.md`) i `tests/` znaczy, że kopia lokalna strony działa przez dowiązanie na kodzie, którego jej produkcja nie ma: zgłosić właścicielowi, przetestować u siebie przed jakimkolwiek wdrożeniem i nie wysyłać plików wspólnej wtyczki razem z własną poprawką strony (zasada z 2026-12-07, zgoda właściciela w sesji sklepu; powód: zmiana kodu bez podniesienia numeru wersji przeszłaby niezauważona).
- Commit po każdym zakończonym etapie i `git push` (gałąź `main`). Nigdy force-push.
- `origin` = `https://maciejgekali@github.com/maciejgekali/kalmed-shared.git`. Nazwa konta w adresie jest potrzebna: na komputerze są dwa konta GitHub i dzięki niej Git wybiera właściwe bez pytania.

## 4. Jak wtyczka trafia do projektu i na serwer

- Na dysku jest jedna kopia kodu, tutaj. Projekt strony ma dowiązanie katalogu (junction) `wp-content\plugins\<wtyczka>` do `plugins\<wtyczka>` w tym repozytorium. Polecenie: `README.md`.
- Na serwer wysyła projekt strony swoim skryptem wdrożeniowym (FTP), plik po pliku, ze ścieżką `wp-content/plugins/<wtyczka>/…`. Katalogu `tests/` nie wysyłamy.
- Nową wtyczkę na produkcji włącza właściciel w panelu („Wtyczki → Włącz”) albo, gdy właściciel tak zdecyduje, jednorazowy kod własnej wtyczki strony (`activate_plugin()` ze znacznikiem w opcji, zapisanym przed próbą). Tak sklep włącza KAL-Med Cache: decyzja właściciela z 2026-12-05 („jak możesz Ty to zrobić to działaj”); rozciągnięcie jej na inne wtyczki i na kalmed.co.uk to wniosek agenta, nie decyzja właściciela.
- Import bazy z paczki `.wpress` w projekcie strony nie może nadpisać dowiązanego katalogu: `scripts/unpack-wpress.js` projektu musi pomijać dowiązane wtyczki (w kalmed.co.uk od 2026-12-01).

## 5. Kod

- PHP 8.1+, `declare(strict_types=1)`, własna przestrzeń nazw na wtyczkę (`Kalmed\Mail`, `Kalmed\Cache`). Komentarze w kodzie po angielsku, teksty w panelu po polsku.
- Nie zmieniamy rdzenia WordPressa ani cudzych wtyczek; podpinamy się filtrami i akcjami.
- Dane osobowe (pacjenci, klienci): nie zapisujemy tematów, treści ani pełnych adresów wiadomości w dziennikach.
- Testy każdej wtyczki leżą w jej katalogu `tests/` i dają się uruchomić lokalnie bez prawdziwych danych dostępowych.

## 6. Przed wydaniem

1. `php -l` dla każdego pliku.
2. Scenariusze z `tests/` przechodzą na lokalnym WordPressie.
3. Ekran wtyczki w panelu otwiera się bez ostrzeżeń PHP.
4. Wpis w `CHANGELOG.md` i w `HANDOVER.md`.

## 7. Monitor stron (`monitor/`)

- To nie jest wtyczka WordPress: nie trafia na serwer strony i nie dotyczą go punkty 3, 4 i 6. Opis i stan: `monitor/README.md`.
- Jeden monitor dla wszystkich stron. Strona to plik w `monitor/config/production/sites/`, rodzaj sprawdzenia to plik w `monitor/scenarios/`. Od 2026-12-15 jedną ze stron jest aplikacja EHR przychodni (`ehr.json`; projekt `C:\Projects\kalmedpro.co.uk`, nie WordPress) – jej plik i scenariusz zmienia sesja projektu EHR. Sesja projektu danej strony dopisuje i poprawia swoje pliki; części wspólnej (`monitor.mjs`, `lib/`) nie zmienia pod jedną stronę. Oczekiwania co do wyglądu jednej strony zapisuje się w bloku `style` jej pliku, nie w kodzie.
- Sekrety (token bota Telegram, adres sygnału życia) żyją tylko na maszynie, na której monitor działa, w zmiennych środowiskowych. Nie trafiają do repozytorium, plików ustawień ani dzienników.
- Monitor nigdy nie składa zamówienia, nie loguje się i nie wysyła formularzy poza dodaniem produktu do koszyka. Scenariusz, który miałby wysłać formularz (np. kontaktowy), wymaga wcześniejszej zgody właściciela. W rezerwacji online aplikacji EHR (`scenarios/online-booking.mjs`, od 2026-12-15) monitor klika wybory (przychodnia, specjalista, usługa, termin), ale niczego nie wpisuje i nie naciska przycisku wysyłki kodu: zatrzymuje się na pustym formularzu z danymi pacjenta.
- Przeglądarka monitora ładuje tylko monitorowaną stronę; zapytań do obcych adresów nie odblokowujemy poza listą `allowHosts` danej strony.
- Przed zmianą, w katalogu `monitor/`: `npm ci`, `npm run browser:install`, `npm test` oraz przejście na kopii lokalnej (`node monitor.mjs --config-dir config/local --dry-run`).
- Maszyna, na której monitor działa, jest wspólna z projektem Trade-AI (bot handlujący prawdziwymi pieniędzmi) i ma twarde warunki: `monitor/deploy/README.md`. Bez zgody strony Trade-AI nie zmienia się minut zegara ani limitu czasu przejścia, nie wyłącza się piaskownicy przeglądarki i nie dodaje niczego, co łączy się z `localhost`. Kod trafia tam skryptem `monitor/deploy/push-to-server.sh`, nie przez `git pull`.
- Wersja Playwrighta jest przypięta w `package.json`. Podniesienie jej zmienia przeglądarkę na maszynie, więc robi się je osobnym commitem i sprawdza testami.
