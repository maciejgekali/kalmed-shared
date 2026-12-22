# Monitor stron KAL-Med

Sprawdza z zewnątrz, w **prawdziwej przeglądarce**, czy strony działają tak, jak widzi je klient. W sklepie przechodzi ścieżkę zakupu jako gość: otwiera stronę produktu, klika „Dodaj do koszyka”, pobiera mini-koszyk, otwiera koszyk i stronę zamówienia, po polsku i po angielsku. **Nigdy nie składa zamówienia** i nie loguje się. Gdy coś nie działa, wysyła wiadomość na Telegram.

Powstał po awarii sklepu z 03.12.2026: strona główna otwierała się poprawnie, a błąd krytyczny pojawiał się na stronie produktu i w koszyku, więc zwykły monitor „czy strona odpowiada” by go nie zauważył.

**Stan na 04.12.2026:** wersja 2 (przeglądarka, wiele stron, wykrywanie zepsutego stylu) jest napisana i sprawdzona na kopii lokalnej sklepu, łącznie z odtworzoną awarią z 03.12. **Od 04.12.2026, 23:54 UTC monitor działa na maszynie w OVHcloud i co 10 minut (minuty 5, 15, 25…) przechodzi produkcyjny sklep**; alarmy idą przez bota na Telegramie, sygnał życia do healthchecks.io. Warunki maszyny, pomiary, próby odbioru, pliki zegara i obsługa: [`deploy/README.md`](deploy/README.md). Skonfigurowane są dwie strony: sklep `apteka.kalmed.co.uk` i, od wersji 2.4.0 z 09.12.2026, strona przychodni `kalmed.co.uk` (plik strony napisała sesja tamtego projektu; co sprawdza: część „Co sprawdza na kalmed.co.uk”; od kiedy jest na maszynie: `HANDOVER.md` repozytorium). Plan etapów i otwarte sprawy: plik przekazania projektu sklepu (`AGENT_HANDOVER.md`, sekcje 0 i 7).

**Od wersji 2.5.0 (15.12.2026)** jest trzeci plik strony: aplikacja EHR przychodni `kalmedpro.co.uk` – rezerwacja online przechodzona w przeglądarce i poczta aplikacji (plik strony i rodzaj sprawdzenia napisała sesja projektu EHR). Co sprawdza: część „Co sprawdza na kalmedpro.co.uk (EHR)”; na maszynie od 15.12.2026, 20:27 UTC, szczegóły: `HANDOVER.md` repozytorium.

**Od wersji 2.6.0 (18.12.2026)** plik strony może mieć blok `newsletter`: monitor czyta wtedy stan wysyłki newslettera tej strony i pisze na Telegram, gdy wysyłka została wstrzymana, stoi, gubi wiadomości albo się skończyła (napisała sesja projektu kalmed.co.uk w dniu pierwszej prawdziwej wysyłki). Opis: część „Newsletter strony (blok `newsletter`)”; czy jest na maszynie: `HANDOVER.md` repozytorium.

## Jak działa

- Program `monitor.mjs` (Node.js 20 lub nowszy) steruje przeglądarką Chromium bez okna przez bibliotekę Playwright. Jedno uruchomienie = jedno przejście wszystkich stron po kolei, jedna przeglądarka naraz, potem program się kończy. Uruchamia go zegar systemowy (docelowo co 10 minut).
- Przeglądarka ładuje **tylko monitorowaną stronę**. Zapytania do innych adresów (statystyki, reklamy, czcionki, osadzone treści) są blokowane, więc monitor nie pojawia się w statystykach Google, a na maszynie nie działają cudze skrypty.
- Nieudane przejście jest powtarzane po 60 s. Alarm idzie dopiero, gdy powtórka też się nie uda.
- Przeglądarka działa z własną piaskownicą (ustawienie `chromiumSandbox`, domyślnie włączone). Gdy nie może z nią wystartować, monitor zgłasza, że nie uruchomił przeglądarki; sam piaskownicy nie wyłącza.
- Przejście może mieć limit czasu (`passBudgetSeconds`; na produkcji 175 s, bo zegar na maszynie ubija przejście przed upływem czterech minut). Sprawdzenie, na które zabrakło czasu, nie jest ani awarią, ani potwierdzeniem, że strona działa: stan strony się nie zmienia, a sygnał życia idzie jako „awaria” z opisem „PRZEJŚCIE NIEPEŁNE”. Awaria, na której powtórkę zabrakło czasu, jest zgłaszana z dopiskiem „Sprawdzone raz”.
- W czasie awarii: jedna wiadomość na początku, przypomnienie co 30 minut, wiadomość o powrocie do normy. Każda strona ma własny stan, więc awaria jednej nie zagłusza drugiej. Godziny w wiadomościach podaje strefa z ustawienia `timeZone` (domyślnie `Europe/Warsaw`; na produkcji od 05.12.2026 `Europe/London`, tak samo jak raport poranny – decyzja właściciela).
- **Raport poranny** (ustawienie `dailyReport`, na produkcji 09:00 czasu brytyjskiego): raz dziennie, przy pierwszym przejściu o tej godzinie albo później (czyli o 09:05), bot wysyła jedną wiadomość z wierszem dla każdej strony, np. `apteka.kalmed.co.uk – żadnych błędów (sprawdzeń: 144)`. Zielona kropka: od poprzedniego raportu nic się nie stało; żółta: były awarie albo niepełne sprawdzenia, ale teraz strona działa; czerwona: awaria trwa. Osobny wiersz mówi, ile przejść monitor nie widział nic (brak przeglądarki albo internetu). Raport nie uruchamia dodatkowego przejścia. Przy około 144 przejściach na dobę wyraźnie mniejsza liczba sprawdzeń oznacza, że monitor przez część doby nie działał. Brak raportu rano też jest sygnałem: monitor albo Telegram nie działa (wtedy powinien już być alarm z healthchecks.io).
- Przy każdej awarii zostaje zrzut ekranu tego, co widziała przeglądarka (katalog `failures`, ostatnich 20).
- Zapora, która pokaże monitorowi test „czy jesteś człowiekiem” (Cloudflare, SiteGround), jest zgłaszana osobno jako „monitor zablokowany”, a nie jako awaria strony.
- Sygnał życia (healthchecks.io): jeden po każdym przejściu. Gdy któraś strona nie działa, wiadomości nie udało się wysłać albo przeglądarka się nie uruchomiła, sygnał idzie jako „awaria” – to druga, niezależna droga powiadomienia. Gdy maszyna z monitorem nie ma internetu, sygnał nie idzie wcale i alarm podnosi healthchecks.io.

## Co wykrywa w sklepie

| Krok | Co musi się udać |
|---|---|
| strona produktu | strona odpowiada i nie jest stroną błędu |
| dodanie do koszyka | prawdziwe kliknięcie przycisku kończy się produktem w koszyku |
| mini-koszyk | zapytanie w tle o zawartość koszyka zwraca dodany produkt |
| koszyk | strona koszyka ma pozycję i przycisk przejścia do zamówienia |
| strona zamówienia | jest formularz i przycisk zamówienia, a skrypty strony same przeliczyły podsumowanie |

Do tego: błąd serwera (HTTP 500 i wyżej) w dowolnym zapytaniu strony w czasie wizyty przerywa przejście. Dzięki przeglądarce monitor zauważa też awarie, przy których serwer odpowiada poprawnie, ale strona nie działa: przycisk, który przestał reagować, albo skrypty zamówienia, które się nie uruchomiły.

Produkt testowy: lista kilku identyfikatorów na język. Gdy pierwszy zniknie ze sklepu albo skończy się na stanie, monitor bierze następny.

## Co sprawdza na kalmed.co.uk

Strona przychodni nie ma sklepu, więc monitor niczego nie klika: w każdym przejściu otwiera cztery adresy po polsku i cztery po angielsku (rodzaj sprawdzenia `pages`, plik `config/production/sites/kalmed.json`). Zakres wybrał właściciel 09.12.2026: strony główne, cenniki i kontakt w obu językach.

| Krok | Adres PL / EN | Co musi się udać |
|---|---|---|
| wejście | `/` | przeglądarka polska trafia na stronę polską, angielska na angielską (przekierowanie robi WordPress przy każdym wejściu, bez cache); jest nagłówek H1, menu, link do rezerwacji online i stopka |
| strona główna bez cache | `/strona-glowna/`, `/home-page/` z dopiskiem `?kalmon=…` | WordPress buduje stronę w tym przejściu (opis: „Strona pytana z pominięciem cache”); jest formularz kontaktowy |
| cennik | `/strona-glowna/cennik/`, `/home-page/services-pricing/` | jest sekcja badań laboratoryjnych i link do rezerwacji |
| kontakt | `/strona-glowna/kontakt/`, `/home-page/contact/` | jest formularz i numer telefonu jako link |

Od 09.12.2026 plik strony ma też blok `mail`: w każdym przejściu monitor czyta stan poczty strony (wtyczka KAL-Med Mail 0.2.0; opis i alarmy: część „Poczta strony (blok `mail`)” niżej). Token leży na maszynie w zmiennej `KALMED_MONITOR_MAIL_TOKEN_KALMED`, a jego skrót w module `mail-monitor.php` własnej wtyczki strony. Adres stanu działa na tej stronie tylko pod `/wp-json/…` (pod `/en/wp-json/…` jest 404), czyli pod adresem domyślnym.

Od 18.12.2026 plik strony ma też blok `newsletter`: w każdym przejściu monitor czyta stan wysyłki newslettera przychodni (moduł `newsletter-status.php` własnej wtyczki strony; opis i wiadomości: część „Newsletter strony (blok `newsletter`)” niżej). Token leży na maszynie w zmiennej `KALMED_MONITOR_NEWSLETTER_TOKEN_KALMED`, a jego skrót w stałej `TOKEN_HASHES` tego modułu (wtyczka strony 0.131.0).

Na każdym z tych adresów działa wykrywanie zepsutego stylu (część niżej) z regułami tej strony:

- co najmniej 3200 reguł CSS (strony mają ich 6400–6800);
- treść ma ograniczoną szerokość (`.infinite-container`, `max-width` różne od `none`) – tę regułę daje arkusz opcji motywu `uploads/gdlr-style-custom.css`;
- pozycje menu stoją obok siebie (`float: left`) – arkusz motywu;
- sekcje kreatora stron mają swój układ (`position: relative`) – arkusz kreatora GoodLayers;
- strona linkuje arkusz opcji motywu z katalogu `uploads` (wpis `link[…gdlr-style-custom.css]` w `expect`). Gdy tego pliku nie ma, motyw po cichu podpina swój arkusz domyślny: strona się nie rozsypuje, ale traci kolory i ustawienia przychodni. Wtedy wiadomość brzmi „strona niekompletna, brak: link[…]”.

Monitor niczego tu nie wysyła: formularz kontaktowy jest tylko szukany na stronie, a rezerwacja online (`kalmedpro.co.uk`, inny serwer) nie jest otwierana. Ślad na stronie: osiem wejść na przejście, z czego cztery docierają do WordPressa (dwa przekierowania z `/` i dwie strony główne bez cache), pozostałe podaje cache serwera.

Kiedy trzeba poprawić plik strony: zmiana adresu którejś z sześciu stron, usunięcie formularza ze strony głównej albo kontaktu, zmiana klasy `kalmed-lab-rows` w cenniku, wyłączenie w Polylangu wykrywania języka przeglądarki, wymiana motywu. Sama zmiana treści, kolorów albo szerokości strony alarmu nie budzi.

## Co sprawdza na kalmedpro.co.uk (EHR)

Aplikacja EHR przychodni nie jest WordPressem (Next.js w Google Cloud, osobny projekt `C:\Projects\kalmedpro.co.uk`). Monitor pilnuje w niej dwóch rzeczy, które widzi pacjent: rezerwacji online i poczty. Plik strony: `config/production/sites/ehr.json`, rodzaj sprawdzenia `online-booking` (`scenarios/online-booking.mjs`). Napisała je sesja projektu EHR 15.12.2026 na polecenie właściciela.

**Rezerwacja online (`/booking`).** W każdym przejściu przeglądarka przechodzi rezerwację tak jak pacjent:

| Krok | Co musi się udać |
|---|---|
| strona rezerwacji | strona odpowiada, a jej skrypty pobierają listę przychodni i specjalistów (`/api/public/schedule`); lista nie jest pusta |
| wybór przychodni, specjalisty, usługi | kliknięcia pokazują kolejne ekrany (wybór trybu wizyty, gdy specjalista ma oba). W przychodni, w której pacjent może wybrać kilka usług naraz (pola wyboru i przycisk „Continue”; w EHR od grudnia 2026 przełącznik przy przychodni), monitor zaznacza pierwszą usługę i naciska „Continue”; nieczynny „Continue” po zaznaczeniu usługi jest awarią |
| kalendarz | aplikacja oddaje terminy specjalisty i rysuje kalendarz; jest dzień z wolną godziną |
| wybór terminu | kliknięcie dnia pokazuje godziny; kliknięcie godziny i „Next Step” prowadzi dalej |
| dane pacjenta | jest formularz z danymi pacjenta i przycisk wysyłki kodu, nieczynny przy pustym formularzu |

**Tu monitor się zatrzymuje.** Niczego nie wpisuje i nie naciska przycisku wysyłki kodu. Kod weryfikacyjny, tymczasowa blokada terminu w kalendarzu i e-mail powstają w aplikacji dopiero po sprawdzeniu „czy jesteś człowiekiem” (Cloudflare Turnstile) na tym formularzu. Skrypt tego sprawdzenia przychodzi z innego adresu i jest w przeglądarce monitora zablokowany jak każdy obcy adres. Przejście zostawia więc w aplikacji same odczyty: pobranie listy przychodni i jedno pobranie kalendarza na każdego sprawdzanego specjalistę i miesiąc. W kalendarzu przychodni nic nie powstaje.

**Tylko jedna przychodnia: „Laboratory Tests” (decyzja właściciela z 15.12.2026: „bot tylko sprawdza klinikę badań laboratoryjnych – oszczędzimy koszta i czas pracy bota”).** Plik strony ma `"clinic": "Laboratory Tests"`, więc monitor klika tę przychodnię i jej specjalistów, a pozostałych przychodni nie dotyka. Powód: każde pobranie kalendarza każe aplikacji przeczytać z bazy wszystkie wizyty danego specjalisty (od kilkunastu do ponad pięciu tysięcy dokumentów), a to kosztuje. Dnia 15.12.2026 ta przychodnia miała jednego specjalistę (tylko wizyty w przychodni, bez wyboru trybu), ok. 1 070 dokumentów na pobranie kalendarza; pierwsza przychodnia z listy – ponad 5 000. Skutki tego wyboru:

- Awaria wspólna dla całej rezerwacji (strona, lista przychodni, kalendarz, formularz) jest widoczna tak samo. Kłopot jednej innej przychodni (np. specjalista bez usług albo bez godzin pracy) nie jest.
- Gdy przychodnia zniknie z rezerwacji albo ktoś zmieni jej nazwę, monitor zgłosi „rezerwacja nie ma przychodni „Laboratory Tests” (wyłączona albo zmieniona nazwa)” – wtedy trzeba poprawić `clinic` w pliku strony (nazwa bez rozróżniania wielkości liter albo identyfikator przychodni).
- Bez `clinic` monitor szedłby przez przychodnie w kolejności ze strony.

Specjalista bez wolnego terminu to zwykła sytuacja (komplet pacjentów, urlop), więc monitor sprawdza następny miesiąc (`months`, domyślnie 2), a potem następnego specjalistę tej przychodni w kolejności ze strony (`maxPractitioners`, domyślnie 8); dla każdego otwiera stronę od nowa. Gdy żaden nie ma wolnego terminu, zgłasza „brak wolnego terminu” – pacjent nie może wtedy zarezerwować badań. Wyłącznik: `"noFreeSlot": "ok"` w scenariuszu pliku strony.

Elementy strony monitor znajduje po znacznikach `data-testid="booking-…"` w kodzie aplikacji (lista: `defaults.selectors` w `scenarios/online-booking.mjs`; plik strony może je podmienić w `selectors`). Zmiana tych znaczników albo kolejności ekranów rezerwacji wymaga poprawki scenariusza.

Czego to **nie** sprawdza: samego sprawdzenia „czy jesteś człowiekiem”, wysyłki kodu, potwierdzenia rezerwacji i płatności; zdjęć specjalistów (przychodzą z innego adresu).

**Poczta aplikacji (blok `mail`).** Aplikacja wysyła e-maile (kody rezerwacji, potwierdzenia, przypomnienia) przez Microsoft 365 i nie ma drogi zapasowej. Jej adres stanu (`/api/public/monitor/mail-status`) odpowiada w tym samym układzie co wtyczka KAL-Med Mail, więc działa zwykły blok `mail` z własnym `statusPath` i własnymi zwrotami (`wording`). Różnice wobec strony na WordPressie:

- kolejki ponowień nie ma (zawsze 0): wiadomość, której Microsoft nie przyjął, jest od razu „utracona” i zgłaszana raz;
- kontrola połączenia wykonuje się przy każdym odczycie stanu (aplikacja loguje się do Microsoftu, niczego nie wysyła), nie co godzinę; odmowa (400, 401, 403) jest zgłaszana od razu, brak odpowiedzi po drugim odczycie z rzędu;
- wyłączona albo niepełna wysyłka znaczy tu, że e-maile nie wychodzą wcale (stąd własne zwroty w pliku strony).

Token: zmienna `KALMED_MONITOR_MAIL_TOKEN_EHR` na maszynie; aplikacja zna tylko jego skrót (`lib/monitoring/status-token.ts` w projekcie EHR). Bez tokenu w aplikacji adres odpowiada 404, ze złym albo bez tokenu w zapytaniu 403.

Ślad w aplikacji: jedno wejście na `/booking`, dwa odczyty `/api/public/schedule` (lista przychodni i kalendarz; trzy, gdy wolny termin jest dopiero w następnym miesiącu) i jeden odczyt stanu poczty na przejście. Aplikacja wpuszcza ruch tylko z Europy i USA (blokada krajów w jej `proxy.ts`); maszyna monitora jest w Europie.

## Zepsuty styl

Strona może odpowiadać poprawnie i mieć wszystkie elementy, a mimo to wyglądać jak goły tekst, bo nie wczytał się jej styl. Typowa przyczyna w WordPressie: wtyczka przyspieszająca skleja arkusze stylów w jeden plik w pamięci podręcznej, plik znika, a zapamiętana strona dalej na niego wskazuje. Monitor sprawdza to na **każdej stronie, którą otwiera**, w każdym rodzaju sprawdzenia.

Zawsze, bez żadnych ustawień:

- arkusz stylów monitorowanej strony, na który serwer odpowiedział błędem (HTTP 400 i wyżej) albo który nie doszedł;
- arkusz podpięty w stronie, którego przeglądarka nie zastosowała (na przykład serwer oddał zamiast niego stronę HTML);
- strona, która nie ma żadnych stylów (motyw nie wypisał nagłówka).

Dodatkowo, gdy plik strony ma blok `style` (opis niżej): za mało reguł CSS oraz element, który wygląda inaczej, niż powinien.

Gdy jedynym problemem jest wygląd, wiadomość brzmi „strona wyświetla się bez stylu albo ze zepsutym stylem”, a nie „ścieżka zakupu nie działa”. Zrzut ekranu pokazuje, co zobaczyłby klient.

Czego to **nie** wykrywa: zmian wyglądu, których nie opisuje żadna reguła (inny kolor, przesunięty baner), brakujących obrazków, stylów wczytywanych z innych adresów niż monitorowana strona i jej `allowHosts` (są blokowane; dziennik wymienia takie adresy jako „arkusze stylów z innych adresów, niesprawdzane”).

## Ślad na stronie

Każde przejście zostawia w sklepie jedną sesję gościa z koszykiem na język (WooCommerce usuwa je sam po 48 godzinach). Przy uruchamianiu co 10 minut to około 290 sesji na dobę. Stanu magazynu monitor nie zmienia.

## Pliki

| Plik | Co to |
|---|---|
| `monitor.mjs` | program: kolejność stron, powtórka, alarmy, sygnał życia |
| `scenarios/woocommerce-purchase.mjs` | ścieżka zakupu w sklepie WooCommerce |
| `scenarios/pages.mjs` | sprawdzenie stron witryny bez sklepu (otwiera strony, szuka wymaganych elementów, niczego nie klika) |
| `scenarios/online-booking.mjs` | rezerwacja online aplikacji EHR: przejście do formularza z danymi pacjenta, bez wpisywania i wysyłania czegokolwiek |
| `lib/common.mjs` | rozpoznawanie strony błędu i zapory |
| `lib/style.mjs` | wykrywanie strony bez stylu albo ze zepsutym stylem |
| `lib/mail.mjs` | odczyt stanu poczty strony (wtyczka KAL-Med Mail), alarm o poczcie, wiersz „Poczta” w raporcie porannym |
| `lib/newsletter.mjs` | odczyt stanu wysyłki newslettera strony, wiadomości o wstrzymaniu, stojącej kolejce, nieudanych wiadomościach i końcu wysyłki, wiersz „Newsletter” w raporcie porannym |
| `lib/wordpress.mjs` | wersja WordPressa strony i najnowsze wydanie: wiadomość o nowym wydaniu i o zmianie wersji, wiersz „WordPress” w raporcie porannym |
| `tools/style-report.mjs` | pomocnik do pisania reguł stylu: pokazuje arkusze, liczbę reguł CSS i wygląd wskazanych elementów |
| `config/production/` | ustawienia dla produkcji: `settings.json` i jeden plik na stronę w `sites/` |
| `config/local/` | to samo dla kopii lokalnych: sklep (`http://localhost:8080`), kalmed.co.uk (`http://localhost:8090`) i aplikacja EHR (`http://localhost:3000`, serwer deweloperski projektu EHR); jedną stronę wybiera `--only apteka`, `--only kalmed` albo `--only ehr` |
| `tests/monitor.test.mjs` | testy w prawdziwej przeglądarce z atrapą sklepu, Telegrama i healthchecks.io |
| `deploy/` | maszyna docelowa: warunki uzgodnione z Trade-AI, kroki instalacji i obsługa (`README.md`), pliki zegara systemd, skrypt wysyłki kodu `push-to-server.sh` |
| `NOTE_FOR_TRADE_AI_SESSION.md` | prośba do sesji Trade-AI z 04.12.2026 (wymagania wobec maszyny); odpowiedź jest streszczona w `deploy/README.md` |

## Jak dodać stronę

Nowa strona to jeden plik `config/production/sites/<nazwa>.json`. Nazwa pliku jest identyfikatorem strony (plik stanu, nazwy zrzutów ekranu).

Sklep WooCommerce:

```json
{
  "name": "Nazwa w wiadomościach",
  "baseUrl": "https://adres-bez-ukośnika-na-końcu",
  "type": "woocommerce-purchase",
  "allowHosts": [],
  "scenarios": [
    { "label": "PL", "locale": "pl-PL", "prefix": "", "productIds": [1, 2, 3], "cartPath": "/koszyk/", "checkoutPath": "/checkout/" }
  ]
}
```

Witryna bez sklepu:

```json
{
  "name": "Nazwa w wiadomościach",
  "baseUrl": "https://adres-bez-ukośnika-na-końcu",
  "type": "pages",
  "scenarios": [
    { "label": "PL", "pages": [ { "path": "/", "expect": ["header", "footer"] }, { "path": "/kontakt/", "expect": ["form"] } ] }
  ]
}
```

Rezerwacja online aplikacji EHR (opis: „Co sprawdza na kalmedpro.co.uk (EHR)”):

```json
{
  "name": "Nazwa w wiadomościach",
  "baseUrl": "https://adres-bez-ukośnika-na-końcu",
  "type": "online-booking",
  "scenarios": [ { "label": "rezerwacja", "locale": "en-GB", "clinic": "Laboratory Tests" } ]
}
```

Nieobowiązkowe w scenariuszu: `clinic` (nazwa albo identyfikator jedynej przychodni do przejścia; bez niego wszystkie w kolejności ze strony), `path` (domyślnie `/booking`), `maxPractitioners` (8), `months` (2), `noFreeSlot` (`"fail"` albo `"ok"`), `selectors` (podmiana pojedynczych selektorów; od 22.12.2026 jest wśród nich `continue`, przycisk „Continue” ekranu z kilkoma usługami).

- `allowHosts`: dodatkowe adresy, z których strona ładuje własne pliki (np. osobny adres na obrazki). Wszystko inne jest blokowane.
- `expect`: selektory CSS elementów, które muszą być na stronie.
- `"fresh": true` przy stronie (tylko rodzaj `pages`): strona jest pytana z pominięciem cache – opis niżej.
- Nowy rodzaj sprawdzenia (np. formularz rezerwacji) to nowy plik w `scenarios/` i jeden wpis w `SCENARIOS` na początku `monitor.mjs`.

### Strona pytana z pominięciem cache (`"fresh": true`, od wersji 2.4.0)

Cache stron przed witryną (Dynamic Cache SiteGround, Cloudflare) podaje zapamiętaną kopię także wtedy, gdy WordPress za nim już nie działa. Monitor, który otwiera tylko zapamiętane strony, widziałby wtedy „wszystko w porządku”, a błąd zobaczyłby każdy, kto trafia na stronę, której cache jeszcze nie ma albo której nie zapamiętuje (na kalmed.co.uk na przykład wejście na adres główny `/`).

Strona z `"fresh": true` jest w każdym podejściu pytana pod adresem z nowym dopiskiem `?kalmon=<losowe>`, którego cache jeszcze nie zna, więc odpowiedź buduje sama witryna. W wiadomościach krok nazywa się wtedy „strona /adres/ (bez cache)”.

```json
{ "path": "/strona-glowna/", "fresh": true, "expect": ["h1", "footer"] }
```

- Dopisek działa tam, gdzie cache traktuje nieznany parametr adresu jako osobną stronę. Dla Dynamic Cache SiteGround sprawdzone 09.12.2026 na kalmed.co.uk: pierwszy adres z nowym dopiskiem daje `x-proxy-cache: MISS`.
- Każda taka strona to jedno pełne zbudowanie strony przez WordPressa na przejście (144 na dobę), więc oznacza się nią jedną albo dwie strony, nie wszystkie. Tę samą stronę warto mieć na liście także bez `fresh`: wtedy monitor widzi i to, co dostaje zwykły odwiedzający, i to, czy witryna za cache żyje.
- Sklep tego nie potrzebuje: koszyk i strona zamówienia nigdy nie są w cache.

### Reguły stylu (blok `style`)

Nieobowiązkowy blok w pliku strony; działa w każdym rodzaju sprawdzenia i dotyczy każdej otwieranej strony. W sprawdzeniu `pages` pojedyncza strona może mieć własny blok `style` – jego reguły dochodzą do reguł całej witryny.

```json
"style": {
  "minRules": 1000,
  "checks": [
    { "selector": "#main-container", "property": "display", "equals": "flex" },
    { "selector": "#header .ct-container", "property": "max-width", "not": "none" }
  ],
  "ignore": ["/wp-content/plugins/jakas-wtyczka/brakujacy.css"]
}
```

- `minRules`: ile reguł CSS strona musi mieć co najmniej. Ustaw na około połowę najmniejszej liczby z dziennika („najmniej reguł CSS na stronie”), żeby zwykłe zmiany nie budziły alarmu.
- `checks`: element (`selector`) i właściwość CSS (`property`), której wartość obliczoną przez przeglądarkę porównujemy: `equals` (równa; może być lista dopuszczalnych wartości), `not` (różna), `contains` (zawiera fragment), `min` / `max` (liczba, np. szerokość w pikselach). Element musi być na każdej stronie, której reguła dotyczy – jego brak też jest zgłaszany.
- `ignore`: fragmenty adresów arkuszy, których brak jest znany i nieszkodliwy.
- `"enabled": false` wyłącza sprawdzanie stylu (dla całej witryny albo jednej strony).

Dobra reguła opisuje coś, co daje dopiero styl motywu, a czego właściciel nie zmienia w ustawieniach wyglądu: układ (`display: flex`), ograniczenie szerokości (`max-width` różne od `none`). Zła reguła to konkretny kolor albo szerokość w pikselach: zmiana wyglądu zrobiona celowo podniosłaby alarm.

Wartości do reguł pokazuje pomocnik (tylko czyta strony, niczego nie klika):

```text
node tools/style-report.mjs https://adres/ https://adres/kontakt/ --probe "#main-container|display" --probe "header|position"
```

### Poczta strony (blok `mail`)

Nieobowiązkowy blok w pliku strony. Strona musi mieć wtyczkę KAL-Med Mail w wersji 0.2.0 albo nowszej; jej adres stanu odpowiada samymi liczbami i godzinami (opis: `plugins/kalmed-mail/README.md`, „Kontrola połączenia i odczyt stanu”).

```json
"mail": { "tokenEnv": "KALMED_MONITOR_MAIL_TOKEN_APTEKA" }
```

- `tokenEnv`: nazwa zmiennej środowiskowej z tokenem odczytu stanu tej strony. Sam token jest sekretem maszyny, jak token Telegrama.
- Nieobowiązkowe: `statusPath` (domyślnie `/wp-json/kalmed-mail/v1/status`), `queueAlarmMinutes` (60), `checkStaleMinutes` (150), `unreadablePasses` (3), `reminderMinutes` (120).
- Nieobowiązkowe, od wersji 2.5.0: `wording` – własne zwroty dla strony, która nie jest WordPressem z wtyczką KAL-Med Mail, ale odpowiada w tym samym układzie (aplikacja EHR). Klucze: `off` i `incomplete` (co napisać, gdy wysyłka jest wyłączona albo niepełna), `where` (gdzie właściciel znajdzie powód odmowy Microsoftu), `lostWhere` (gdzie są szczegóły utraconej wiadomości). Bez tego bloku zwroty są takie jak dotąd.

Przy każdym przejściu monitor wysyła jedno zwykłe zapytanie (bez przeglądarki) równolegle z pracą przeglądarki, więc przejście nie trwa dłużej. Alarm na Telegram idzie, gdy:

| Co widzi monitor | Kiedy alarm |
|---|---|
| wiadomość przepadła (wtyczka nie wysłała jej mimo ponawiania albo ponawianie jest wyłączone) | od razu, raz na każdą nową stratę |
| wiadomości czekają w kolejce ponowień | gdy najstarsza czeka ponad 60 minut |
| wysyłka przez Microsoft 365 jest na stronie wyłączona albo niepełna | od razu |
| kontrola wtyczki „co godzinę”: Microsoft odmawia tokenu (400, 401, 403) | od razu |
| ta sama kontrola: brak odpowiedzi albo błąd serwera | po drugiej nieudanej kontroli z rzędu |
| kontrola nie wykonała się od 150 minut (WP-Cron strony stoi) | od razu |
| adresu stanu nie da się odczytać (404, 403, brak odpowiedzi, brak tokenu na maszynie) | po trzecim przejściu z rzędu |

Kłopot, który trwa, jest przypominany co 2 godziny; po ustąpieniu przychodzi „poczta znów działa”. Kłopot z pocztą daje kod wyjścia 1 i sygnał życia „awaria”, jak zepsuta strona. Gdy sama strona nie przechodzi sprawdzenia, poczta nie jest w tym przejściu oceniana. Raport poranny ma dla takiej strony osobny wiersz „Poczta”: kiedy ostatnio przyjęto wiadomość, ile czeka, ile utracono w 24 godzinach, wynik ostatniej kontroli i ostrzeżenie na 30 dni przed wygaśnięciem hasła aplikacji.

Czego ten odczyt nie pokaże: wiadomości, którą Microsoft przyjął, a która nie doszła do odbiorcy (spam, odrzucenie przez serwer odbiorcy). To widać tylko w Microsoft 365.

Sekrety nie leżą w repozytorium. Program czyta je ze zmiennych środowiskowych:

| Zmienna | Znaczenie |
|---|---|
| nazwa z `mail.tokenEnv` pliku strony, np. `KALMED_MONITOR_MAIL_TOKEN_APTEKA` | token odczytu stanu poczty tej strony; wysyłany tylko do niej, w nagłówku `X-Kalmed-Mail-Token` |
| `KALMED_MONITOR_TELEGRAM_TOKEN` | token bota Telegram |
| `KALMED_MONITOR_TELEGRAM_CHAT_ID` | identyfikator rozmowy, do której idą alarmy |
| `KALMED_MONITOR_HEARTBEAT_URL` | adres sygnału życia w healthchecks.io |
| `KALMED_MONITOR_HEADER_SECRET` | opcjonalnie: wartość nagłówka `X-Kalmed-Monitor`, po której zapora może przepuszczać monitor; wysyłana tylko do monitorowanej strony |

### Newsletter strony (blok `newsletter`, od wersji 2.6.0)

Nieobowiązkowy blok w pliku strony, która sama rozsyła newsletter. Po co: wysyłka całej listy trwa kilka dni i sama się wstrzymuje, gdy Microsoft 365 odmawia albo kilka wiadomości z rzędu nie wychodzi; poza panelem strony nikt tego nie widzi. Strona musi mieć adres stanu wysyłki, który odpowiada samymi liczbami i godzinami, bez żadnego adresu e-mail (na kalmed.co.uk: moduł `newsletter-status.php` własnej wtyczki strony).

```json
"newsletter": { "tokenEnv": "KALMED_MONITOR_NEWSLETTER_TOKEN_KALMED" }
```

- `tokenEnv`: nazwa zmiennej środowiskowej z tokenem odczytu stanu wysyłki tej strony. Token jest sekretem maszyny, jak token poczty; monitor wysyła go tylko do tej strony, w nagłówku `X-Kalmed-Newsletter-Token`.
- Nieobowiązkowe: `statusPath` (domyślnie `/wp-json/kalmed-newsletter/v1/status`), `standstillMinutes` (25), `unreadablePasses` (3), `reminderMinutes` (180).

Przy każdym przejściu monitor wysyła jedno zwykłe zapytanie (bez przeglądarki) równolegle z pracą przeglądarki, więc przejście nie trwa dłużej; czasy oczekiwania są te same co dla poczty (`mailRead` w ustawieniach). Na Telegram idzie:

| Co widzi monitor | Wiadomość |
|---|---|
| wysyłka jest wstrzymana | od razu, z powodem podanym przez stronę i liczbami |
| kolejka może wysyłać (trwają godziny wysyłki, limit dobowy nie jest wyczerpany, Microsoft nie prosił o przerwę, są czekające adresy), a przez 25 minut między przejściami nie zmieniła się żadna liczba | „kolejka stoi” |
| moduł newslettera nie jest wczytany na stronie | od razu |
| adresu stanu nie da się odczytać (404, 403, brak odpowiedzi, brak tokenu na maszynie) | po trzecim przejściu z rzędu |
| przybyło wiadomości nieudanych albo niepewnych | raz; gdy liczba rośnie dalej, najwyżej co 3 godziny |
| Microsoft 365 poprosił stronę o przerwę | raz (najwyżej co 3 godziny); wysyłka rusza dalej sama |
| wysyłka, którą monitor widział w toku, skończyła się albo została przerwana przed końcem | raz, z liczbami końcowymi |

Kłopot, który trwa (cztery pierwsze wiersze), jest przypominany co 3 godziny, ale tylko wtedy, gdy strona podaje, że trwają jej godziny wysyłki, czyli nie w nocy; po ustąpieniu przychodzi „kłopot minął”. **Kłopot z newsletterem nie zmienia kodu wyjścia ani sygnału życia**, inaczej niż kłopot z pocztą: wstrzymana wysyłka może z decyzji właściciela stać kilka dni, a sygnał „awaria” przez cały ten czas zasłoniłby martwy monitor. W dzienniku takie przejście ma słowo „KŁOPOT Z NEWSLETTEREM”. Gdy sama strona nie przechodzi sprawdzenia, newsletter nie jest w tym przejściu oceniany. Wiadomość, której Telegram nie przyjął, idzie przy następnym przejściu.

Raport poranny ma wiersz „Newsletter” tylko wtedy, gdy jest o czym pisać: wysyłka trwa albo jest wstrzymana, skończyła się od poprzedniego raportu, trwa kłopot albo stanu nie udało się odczytać.

Układ odpowiedzi adresu stanu (inna strona może odpowiadać tak samo pod własnym `statusPath`): `time` (czas serwera, ISO 8601 w UTC), `module` (prawda, gdy moduł wysyłki jest wczytany), `inside_send_hours`, `daily_cap`, `sent_last_24h` oraz `campaign` – `null`, gdy żadnej wysyłki nie było, albo: `issue`, `state` (`running`, `paused`, `finished`, `cancelled`), `reason`, czasy `started`, `finished`, `wait_until`, `last_sent` (albo `null`) i liczby `total`, `sent`, `waiting`, `failed`, `unknown`, `skipped`, `cancelled`. Odpowiedź w innym układzie liczy się jako nieodczytana.

Czego ten odczyt nie pokaże: wiadomości, którą Microsoft przyjął, a która nie doszła do odbiorcy (spam, odrzucenie przez serwer odbiorcy), ani liczby osób, które się wypisały. Powód wstrzymania pochodzi ze strony i może cytować odpowiedź Microsoftu; wszystko, co wygląda w nim na adres e-mail, strona i monitor zamieniają na „[adres]”.

### Wersja WordPressa (blok `wordpress`)

Nieobowiązkowy blok w pliku strony działającej na WordPressie. Po co: hosting (SiteGround) sam wgrywa nowe wydania WordPressa po ustawionej zwłoce, najwyżej 72 godziny po wydaniu, i nie da się tego wyłączyć. Monitor uprzedza o nowym wydaniu, żeby w tym oknie zdążyć je sprawdzić na kopii lokalnej, i mówi, kiedy wersja na stronie się zmieniła.

```json
"wordpress": { "autoUpdateHours": 72 }
```

- `autoUpdateHours` (nieobowiązkowe): po ilu godzinach od wydania hosting wgrywa je sam. Bez tej liczby wiadomości nie podają terminu.
- Ustawienia wspólne dla wszystkich stron: `wordpress` w `settings.json`, np. `{ "checkMinutes": 60 }` (domyślne wartości: `WORDPRESS_DEFAULTS` w `lib/wordpress.mjs`).

Skąd monitor to wie:

- **Wersja na stronie:** znacznik `<meta name="generator" content="WordPress x.y.z">` w stronach, które przeglądarka i tak otwiera (żadnego dodatkowego zapytania do strony). Strona z cache może podawać starszą wersję niż strona zbudowana przed chwilą, więc liczy się najwyższa wersja widziana w przejściu. Gdy znacznik jest wyłączony, monitor pisze, że wersji nie widać.
- **Najnowsza wersja:** `api.wordpress.org`, najwyżej raz na godzinę dla wszystkich stron razem, równolegle z pracą przeglądarki. Data wydania: nagłówek `Last-Modified` paczki wydania na `downloads.wordpress.org` (samo zapytanie o nagłówki, paczka nie jest pobierana). Te zapytania nie niosą niczego o monitorowanych stronach: ani adresu, ani wersji, ani własnej nazwy programu. Wynik leży w `<katalog stanu>/_wordpress.json`.

Co przychodzi na Telegram (to wiadomości, nie alarmy: nie zmieniają kodu wyjścia ani sygnału życia):

| Co widzi monitor | Wiadomość |
|---|---|
| wyszła wersja nowsza niż na stronie | raz: numer, rodzaj wydania (główne albo poprawkowe), data wydania i przybliżony termin, w którym hosting wgra je sam |
| wersja na stronie wzrosła | raz: „WordPress został zaktualizowany z … do …” |
| wersja na stronie spadła | raz: „WordPress cofnął się z … do …” (możliwe przywrócenie kopii zapasowej) |

Raport poranny ma dla takiej strony wiersz „WordPress”: `7.1.5, aktualny` (zielony), czekające wydanie z terminem, zmiana wersji od poprzedniego raportu, a na żółto także: termin hostingu minął i na stronie nadal stara wersja, wersji nie widać na stronie, najnowszej wersji nie udało się sprawdzić (nigdy albo od ponad 48 godzin). Wiadomość, której Telegram nie przyjął, idzie przy następnym przejściu.

Czego to nie robi: nie sprawdza wersji wtyczek ani motywów, nie wstrzymuje aktualizacji i nie testuje nowego wydania – test na kopii lokalnej robi sesja projektu strony. Termin hostingu jest przybliżony: liczony od daty paczki wydania, a hosting ma własny harmonogram.

## Uruchamianie

W katalogu `monitor/`:

```text
npm ci
npm run browser:install
node monitor.mjs --config-dir config/local --dry-run
npm test
```

- `npm ci` instaluje Playwright w wersji zapisanej w `package-lock.json`; `npm run browser:install` pobiera przeglądarkę (ok. 290 MB).
- `--dry-run`: niczego nie wysyła; wiadomość, która poszłaby na Telegram, jest wypisywana na ekran.
- `--headed`: pokazuje okno przeglądarki, żeby zobaczyć przejście na własne oczy.
- `--only <nazwa>`: tylko jedna strona.
- `--state-dir <katalog>`: gdzie program pamięta, czy trwa awaria, i gdzie zapisuje zrzuty ekranu (domyślnie `var/` w katalogu ustawień; nie jest śledzony przez Git).
- Kod wyjścia: 0 – wszystkie strony działają; 1 – awaria potwierdzona i zgłoszona; 2 – monitor nie mógł zrobić swojego (przeglądarka się nie uruchomiła, brak internetu, wiadomość niewysłana, zabrakło czasu na część sprawdzeń).

## Co sprawdzono 18.12.2026 (newsletter strony, wersja 2.6.0)

Sesja 69 projektu kalmed.co.uk, laptop właściciela, w dniu pierwszej prawdziwej wysyłki newslettera przychodni.

- 84 testy automatyczne przechodzą: 71 wcześniejszych bez zmian i 13 nowych, na atrapie adresu stanu wysyłki: wysyłka w toku (nic nie idzie na Telegram, token tylko w nagłówku, nowy adres w każdym przejściu); strona bez bloku i strona bez żadnej wysyłki; wstrzymanie (wiadomość z powodem, adres e-mail w powodzie zamieniony na „[adres]”, sygnał życia dobry, przypomnienie tylko w godzinach wysyłki, „kłopot minął”); wiadomości nieudane i niepewne (raz, potem nie częściej niż przypomnienie); kolejka, która stoi 25 minut, i cztery stany, w których nie stoi (poza godzinami, limit dobowy, przerwa na prośbę Microsoftu, pusta kolejka); prośba Microsoftu o przerwę; koniec wysyłki, wysyłka zastana jako zakończona, następna wysyłka, wysyłka przerwana przed końcem; stan nieodczytany (503, 404, 403, brak tokenu, zły układ) i moduł niewczytany; zepsuta strona; wiadomości, których Telegram nie przyjął; raport poranny; poczta i newsletter jednej strony w jednym przejściu; błędny blok.
- Kod poczty (`lib/mail.mjs`), scenariusze i pliki pozostałych stron są bez zmian.
- Przejścia próbne z laptopa (`--only kalmed --dry-run`, kopia pliku strony z blokiem `newsletter`, token odczytu projektu strony): kopia lokalna – „żadnej wysyłki”; produkcja o 09:33 UTC – „wysyłka trwa, wysłane 250 z 6432, czeka 6182, nieudane 0, niepewne 0, w 24 godz. 250 z 2000” i wiersz „Newsletter” w raporcie porannym (tryb próbny, nic nie wysłano).
- Maszyna docelowa (ten sam dzień, po słowach właściciela „wysyłaj monitor”): adres stanu czytany zwykłym `curl` z tokenem maszyny 200 w 0,35 s, bez tokenu 403; kod na maszynie od ok. 09:46 UTC (commit `82fa56a`); pierwsze przejście z zegara, 09:55 UTC: `OK`, 48 s, „newsletter Przychodnia KAL-Med: wysyłka trwa, wysłane 353 z 6432, czeka 6079, nieudane 0, niepewne 0, w 24 godz. 353 z 2000”.
- **Nie sprawdzono:** prawdziwej wiadomości o newsletterze na Telegramie; wiersza „Newsletter” w raporcie porannym (pierwszy 19.12.2026); wstrzymanej wysyłki, stojącej kolejki i prośby o przerwę na prawdziwej stronie (tylko na atrapie); zachowania po wyczerpaniu limitu dobowego na produkcji.

## Co sprawdzono 15.12.2026 (aplikacja EHR: rezerwacja online i poczta, wersja 2.5.0)

Sesja projektu EHR (`C:\Projects\kalmedpro.co.uk`), laptop właściciela (Windows, Node.js 24.22.3).

- 71 testów automatycznych przechodzi: 61 wcześniejszych (jeden rozszerzony) i 10 nowych. Rezerwacja (9, na atrapie strony rezerwacji): przejście do formularza bez wpisywania czegokolwiek i bez zapytania o kod; jedna wskazana przychodnia (inne nie są pytane, brak terminu w niej to alarm, przychodnia, której nie ma, to alarm); specjalista bez wolnego terminu (następny miesiąc, następny specjalista); brak wolnego terminu u wszystkich (alarm, wyłącznik `noFreeSlot`, powrót do normy); błąd listy przychodni i kalendarza, martwe skrypty strony; brak przychodni, specjalisty albo usługi; brak formularza i czynny przycisk kodu przy pustym formularzu (przycisk nie jest naciskany); rezerwacja i poczta jednej strony w raporcie porannym; błędny plik strony. Poczta (1 nowy i 1 rozszerzony): własne zwroty w czterech alarmach, błędny blok `wording`.
- Serwer deweloperski aplikacji EHR na laptopie (`--config-dir config/local --only ehr --dry-run`; pracuje na danych produkcyjnych, monitor tylko czyta): rezerwacja przychodni „Laboratory Tests” przechodzi do formularza w 3,9 s (przed ograniczeniem do jednej przychodni: 3,5 s u pierwszego specjalisty z listy), aplikacja dostała jedno pobranie kalendarza – specjalisty tej przychodni; zrzut ekranu ostatniego kroku pokazuje pusty formularz i nieczynny przycisk. Zapytania przeglądarki do aplikacji w tym przejściu: same `GET /api/public/schedule`. Zablokowane obce adresy: `challenges.cloudflare.com` (sprawdzenie „czy jesteś człowiekiem”) i `storage.googleapis.com` (zdjęcia).
- Adres stanu poczty na tym samym serwerze, z prawdziwym Microsoft 365: bez tokenu i ze złym tokenem 403, z dobrym 200 i `Cache-Control: no-store`; monitor odczytał „wysyłka włączona, w kolejce 0, utracone w 24 godz. 0, kontrola OK”.
- Produkcja aplikacji EHR po jej wdrożeniu (rewizja `kalmed-app-00559-lmt`, ok. 20:25 UTC): przejście próbne z laptopa `OK`, rezerwacja „Laboratory Tests” 5,2 s; z maszyny docelowej przejście próbne `OK` (rezerwacja 2,9 s), adres stanu poczty z tokenem 200 i bez tokenu 403; pierwsze przejście z zegara z trzema stronami (20:35 UTC) `OK`, 44 s, z wierszem „poczta EHR KAL-Med Pro: wysyłka włączona, w kolejce 0, utracone w 24 godz. 0, kontrola OK”.
- **Nie sprawdzono:** prawdziwego alarmu o EHR na Telegramie; wiersza o EHR w raporcie porannym (pierwszy 16.12.2026); zachowania przy prawdziwej awarii Microsoft 365. Plik strony nie ma bloku `style` (na stronie rezerwacji 205 reguł CSS; liczba zmienia się z wydaniami aplikacji).

## Co sprawdzono 09.12.2026 (kalmed.co.uk i strona bez cache, wersja 2.4.0)

Sesja projektu kalmed.co.uk, laptop właściciela (Windows, Node.js 24.22.3).

- 61 testów automatycznych przechodzi: 59 wcześniejszych bez zmian i 2 nowe (strona z `fresh` pytana pod nowym adresem w każdym podejściu – witryna zepsuta za swoim cache jest zgłaszana, a bez tej opcji zapamiętana kopia awarię zasłania; adres z dopiskiem zachowuje parametry i kotwicę). Błędna wartość `fresh` w pliku strony jest odrzucana.
- Kopia lokalna kalmed.co.uk (`--config-dir config/local --only kalmed --dry-run`): oba języki przechodzą, 4–5 s na język, najmniej 6404 reguły CSS na stronie.
- Produkcja kalmed.co.uk w trybie próbnym z laptopa, trzy przejścia: oba języki przechodzą, ok. 2 s na język, najmniej 6408 reguł CSS. Cloudflare i SiteGround nie zatrzymały przeglądarki monitora uruchomionej z laptopa.
- Zepsuty styl na kopii lokalnej, na prawdziwych plikach (po próbie plik przywrócony, suma kontrolna zgodna): pusty arkusz opcji motywu `uploads/gdlr-style-custom.css` → „strona wyświetla się bez stylu albo ze zepsutym stylem … `.infinite-container` … max-width = none”; ten sam plik usunięty → motyw podpina arkusz domyślny, a monitor zgłasza „strona niekompletna, brak: link[…gdlr-style-custom.css]”. Bez wpisu o tym linku w `expect` usunięty plik przechodził niezauważony (6248 reguł, wszystkie reguły stylu spełnione).
- Adres z nowym dopiskiem omija cache serwera: `curl` na `https://kalmed.co.uk/strona-glowna/?kalmon=<nowe>` dał `x-proxy-cache: MISS`, powtórzony `HIT`.
- **Maszyna docelowa, 09.12.2026:** kod 2.4.0 (commit `ccf3139`) od 12:55 UTC, `npm ci` wykonane. Przejście próbne samej kalmed.co.uk: oba języki poprawne, PL 10,2 s i EN 7,0 s – Cloudflare i SiteGround przepuszczają maszynę. Pierwsze przejście z zegara z obiema stronami, 13:05 UTC: poprawne, 42 s (sklep 22 s, kalmed.co.uk 17 s) przy limicie 175 s.
- **Nie sprawdzono:** prawdziwej awarii WordPressa za cache na produkcji (tylko atrapa w testach); prawdziwego alarmu o kalmed.co.uk na Telegramie; zachowania zapory przy ruchu co 10 minut przez dłuższy czas.
- Arkusz `fonts.googleapis.com` (czcionki Lato i Roboto, podpinany na stronach głównych) jest blokowany jak każdy obcy adres i wymieniany w dzienniku jako niesprawdzany; nie jest dopisany do `allowHosts`.

## Co sprawdzono 07.12.2026 (wersja WordPressa, wersja 2.3.0)

- 59 testów automatycznych przechodzi: 47 wcześniejszych bez zmian i 12 nowych (wersja aktualna i pytanie wordpress.org raz na godzinę, bez danych o stronie; nowe wydanie poprawkowe: jedna wiadomość z terminem, wiersz w raporcie porannym, potem wiadomość o aktualizacji; wydanie główne, plik strony bez liczby godzin i data wydania odczytana później; wiadomość odrzucona przez Telegram; termin hostingu, który minął; wordpress.org bez odpowiedzi, z odpowiedzią nie w tym formacie i w nieznanym układzie; strona bez znacznika wersji; strona bez bloku `wordpress`; strona z cache ze starszą wersją; wersja, która się cofnęła; zepsuty sklep i nowe wydanie naraz; błędny blok `wordpress`).
- Tryb próbny z prawdziwym wordpress.org, z laptopa: kopia lokalna sklepu (rdzeń 7.1.3) – „wyszedł WordPress 7.1.5 – wydanie poprawkowe (na stronie jest 7.1.3). Wydany: 18.11, 17:35”; produkcyjny sklep – „WordPress apteka.kalmed.co.uk – 7.1.5, aktualny” w dzienniku i w raporcie porannym. Oba przejścia poprawne w obu językach.
- **Maszyna docelowa, 07.12.2026:** kod 2.3.0 (commit `5001127`) od 11:37 UTC; pierwsze przejście, 11:45 UTC, poprawne – „WordPress Apteka KAL-Med: 7.1.5, aktualny”; `api.wordpress.org` i `downloads.wordpress.org` są z maszyny widoczne (najnowsza wersja i data wydania zapisane w `_wordpress.json`).
- **Nie sprawdzono:** prawdziwego nowego wydania WordPressa (od napisania kodu żadne nie wyszło), w tym zgodności podanego terminu z tym, kiedy SiteGround faktycznie wgra wydanie; wydania głównego i wersji próbnych (RC) – tych monitor nie zgłasza, bo wordpress.org podaje tylko wersje stabilne.

## Co sprawdzono 05.12.2026 (poczta, wersja 2.2.0)

- 47 testów automatycznych przechodzi: 34 wcześniejsze bez zmian i 13 nowych dotyczących poczty (poczta działa i nic nie jest wysyłane; strona bez bloku `mail` nie jest pytana; kolejka ponad godzinę: alarm, cisza, przypomnienie, powrót; utracona wiadomość zgłaszana raz; alarm i powrót odrzucone przez Telegram wysyłane przy następnym przejściu; wysyłka wyłączona albo niepełna; trzy przypadki kontroli „co godzinę”; nieczytelny adres stanu po trzecim przejściu; 404, zły token, brak tokenu i odpowiedź nie w tym formacie; zepsuty sklep nie daje alarmu o poczcie; wiersz „Poczta” w raporcie porannym w czterech stanach; błędny blok `mail`). Token nie trafia do dziennika.
- Kopia lokalna sklepu z prawdziwą wtyczką KAL-Med Mail 0.2.0 (tryb próbny): monitor odczytał adres stanu i zgłosił „wysyłka przez Microsoft 365 jest wyłączona”, zgodnie ze stanem kopii.
- **Sprawdzone 07.12.2026 na maszynie docelowej i produkcji sklepu:** plik `config/production/sites/apteka.json` ma blok `mail` (na maszynie od 10:47 UTC, commit `f587675`); pierwsze przejście, 10:55 UTC, odczytało stan poczty („wysyłka włączona, w kolejce 0, utracone w 24 godz. 0, kontrola OK”); zapora SiteGround i Cloudflare przepuszczają zapytanie spoza przeglądarki do `/wp-json/`, odpowiedź nie zostaje w cache serwera.
- **Nie sprawdzono:** prawdziwego alarmu o poczcie na Telegramie; wiersza „Poczta” w raporcie porannym na maszynie (pierwszy 08.12.2026).

## Co sprawdzono 04.12.2026

- 33 testy automatyczne przechodzą (17 poniżej, 9 dotyczących stylu, 3 dotyczące limitu czasu przejścia i 4 dotyczące raportu porannego: jeden raport dziennie od ustawionej godziny, raport po awarii zakończonej i w czasie trwającej, raport odrzucony przez Telegram wysyłany przy następnym przejściu, wiersz o przejściach bez wyniku), wszystkie z włączoną piaskownicą przeglądarki (Windows): sklep zdrowy; błąd krytyczny w mini-koszyku (alarm, cisza, przypomnienie, powrót); błąd serwera po kliknięciu „Dodaj do koszyka”; przycisk, który nie reaguje, choć strony odpowiadają 200; skrypty zamówienia, które się nie uruchomiły; błąd przy przeliczaniu zamówienia; zapora; produkt testowy niedostępny; dwie strony naraz z osobnym stanem; nagłówek dla zapory; Telegram odmawia; maszyna bez internetu; strona nieosiągalna; przeglądarka się nie uruchamia; błędny plik ustawień. Zapytanie do obcego adresu ani razu nie wyszło.
- Styl (9 testów): arkusz z odpowiedzią 404 (alarm, przypomnienie, powrót); strona HTML podana zamiast arkusza; strona bez żadnego arkusza; pusty arkusz; za mało reguł; element wyglądający inaczej; reguła dla elementu, którego nie ma; arkusz z listy `ignore`; błędny blok `style`.
- Limit czasu przejścia (3 testy): wolny sklep, na którego sprawdzenie zabrakło czasu (bez alarmu o stronie, sygnał życia „awaria” z opisem, kod 2); sklep w stanie awarii nie dostaje wiadomości „znów działa”, dopóki sprawdzenie nie przejdzie w całości; awaria bez czasu na powtórkę (alarm z dopiskiem „Sprawdzone raz”).
- Kopia lokalna sklepu: oba języki przechodzą, po ok. 10 s na język, razem ze sprawdzaniem stylu (najmniej 1995 reguł CSS na stronie przy progu 1000). Próba z celowo błędnym oczekiwaniem (kolor przycisku) dała alarm ze zrzutem ekranu.
- Odczyt dwóch publicznych stron sklepu na produkcji pomocnikiem `style-report` (bez koszyka): styl jest tam sklejony przez WP-Optimize w pliki `wp-content/cache/wpo-minify/…`, liczba reguł taka sama jak lokalnie (2184 i 2049), obie reguły z pliku strony spełnione.
- **Odtworzona awaria z 03.12** (kopia lokalna, WooCommerce Multilingual 5.9.2 przy WPML 5.2.0): w dzienniku sklepu ten sam błąd co na produkcji (`get_multi_currency() on null` w pasku darmowej dostawy Blocksy). Strona główna dalej zwracała 200, a monitor zgłosił awarię w obu językach na kroku „strona produktu”, ze zrzutem ekranu. Po przywróceniu wersji 5.7.0 wysłał wiadomość o powrocie do normy, a przy następnym przejściu milczał.
- Zużycie zasobów (pomiar próbny 04.12, laptop z Windows, jedna strona w dwóch językach): przeglądarka do 378 MB pamięci, Node.js 121 MB, cztery procesy przeglądarki.
- **Maszyna docelowa, 04.12.2026 ok. 23:30 UTC:** siedem przejść na produkcyjnym sklepie (sześć próbnych z `--dry-run` i jedno przez plik usługi, bez sekretów), wszystkie poprawne w obu językach, 23–25 s na przejście, z włączoną piaskownicą; Cloudflare i SiteGround nie zatrzymały monitora. Pomiar zasobów i szczegóły: `deploy/README.md`.
- **Próby odbioru na maszynie, 04.12.2026 ok. 23:53 UTC:** wymuszona awaria → alarm na Telegram i sygnał życia „awaria”; powrót → wiadomość „znów działa”; pierwsze przejście uruchomione przez zegar poprawne.
- **Nie sprawdzono:** alarmu z healthchecks.io po zatrzymaniu zegara, zachowania zapór przy ruchu co 10 minut przez dłuższy czas, zepsucia prawdziwych plików stylu na kopii lokalnej (wymagałoby uszkodzenia motywu; zrobione tylko na atrapie w testach), strony `kalmed.co.uk`.
