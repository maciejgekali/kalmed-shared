# Monitor stron KAL-Med

Sprawdza z zewnątrz, w **prawdziwej przeglądarce**, czy strony działają tak, jak widzi je klient. W sklepie przechodzi ścieżkę zakupu jako gość: otwiera stronę produktu, klika „Dodaj do koszyka”, pobiera mini-koszyk, otwiera koszyk i stronę zamówienia, po polsku i po angielsku. **Nigdy nie składa zamówienia** i nie loguje się. Gdy coś nie działa, wysyła wiadomość na Telegram.

Powstał po awarii sklepu z 03.12.2026: strona główna otwierała się poprawnie, a błąd krytyczny pojawiał się na stronie produktu i w koszyku, więc zwykły monitor „czy strona odpowiada” by go nie zauważył.

**Stan na 04.12.2026:** wersja 2 (przeglądarka, wiele stron) jest napisana i sprawdzona na kopii lokalnej sklepu, łącznie z odtworzoną awarią z 03.12. **Monitor nie jest jeszcze nigdzie zainstalowany.** Skonfigurowana jest jedna strona: sklep `apteka.kalmed.co.uk`. Strona `kalmed.co.uk` czeka na decyzję właściciela, co ma być na niej sprawdzane. Plan etapów i otwarte sprawy: plik przekazania projektu sklepu (`AGENT_HANDOVER.md`, sekcje 0 i 7).

## Jak działa

- Program `monitor.mjs` (Node.js 20 lub nowszy) steruje przeglądarką Chromium bez okna przez bibliotekę Playwright. Jedno uruchomienie = jedno przejście wszystkich stron po kolei, jedna przeglądarka naraz, potem program się kończy. Uruchamia go zegar systemowy (docelowo co 10 minut).
- Przeglądarka ładuje **tylko monitorowaną stronę**. Zapytania do innych adresów (statystyki, reklamy, czcionki, osadzone treści) są blokowane, więc monitor nie pojawia się w statystykach Google, a na maszynie nie działają cudze skrypty.
- Nieudane przejście jest powtarzane po 60 s. Alarm idzie dopiero, gdy powtórka też się nie uda.
- W czasie awarii: jedna wiadomość na początku, przypomnienie co 30 minut, wiadomość o powrocie do normy. Każda strona ma własny stan, więc awaria jednej nie zagłusza drugiej.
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

## Ślad na stronie

Każde przejście zostawia w sklepie jedną sesję gościa z koszykiem na język (WooCommerce usuwa je sam po 48 godzinach). Przy uruchamianiu co 10 minut to około 290 sesji na dobę. Stanu magazynu monitor nie zmienia.

## Pliki

| Plik | Co to |
|---|---|
| `monitor.mjs` | program: kolejność stron, powtórka, alarmy, sygnał życia |
| `scenarios/woocommerce-purchase.mjs` | ścieżka zakupu w sklepie WooCommerce |
| `scenarios/pages.mjs` | sprawdzenie stron witryny bez sklepu (otwiera strony, szuka wymaganych elementów, niczego nie klika) |
| `lib/common.mjs` | rozpoznawanie strony błędu i zapory |
| `config/production/` | ustawienia dla produkcji: `settings.json` i jeden plik na stronę w `sites/` |
| `config/local/` | to samo dla kopii lokalnej sklepu (`http://localhost:8080`) |
| `tests/monitor.test.mjs` | testy w prawdziwej przeglądarce z atrapą sklepu, Telegrama i healthchecks.io |
| `NOTE_FOR_TRADE_AI_SESSION.md` | wymagania wobec maszyny, na której monitor ma działać |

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

- `allowHosts`: dodatkowe adresy, z których strona ładuje własne pliki (np. osobny adres na obrazki). Wszystko inne jest blokowane.
- `expect`: selektory CSS elementów, które muszą być na stronie.
- Nowy rodzaj sprawdzenia (np. formularz rezerwacji) to nowy plik w `scenarios/` i jeden wpis w `SCENARIOS` na początku `monitor.mjs`.

Sekrety nie leżą w repozytorium. Program czyta je ze zmiennych środowiskowych:

| Zmienna | Znaczenie |
|---|---|
| `KALMED_MONITOR_TELEGRAM_TOKEN` | token bota Telegram |
| `KALMED_MONITOR_TELEGRAM_CHAT_ID` | identyfikator rozmowy, do której idą alarmy |
| `KALMED_MONITOR_HEARTBEAT_URL` | adres sygnału życia w healthchecks.io |
| `KALMED_MONITOR_HEADER_SECRET` | opcjonalnie: wartość nagłówka `X-Kalmed-Monitor`, po której zapora może przepuszczać monitor; wysyłana tylko do monitorowanej strony |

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
- Kod wyjścia: 0 – wszystkie strony działają; 1 – awaria potwierdzona i zgłoszona; 2 – monitor nie mógł zrobić swojego (przeglądarka się nie uruchomiła, brak internetu, wiadomość niewysłana).

## Co sprawdzono 04.12.2026

- 17 testów automatycznych przechodzi: sklep zdrowy; błąd krytyczny w mini-koszyku (alarm, cisza, przypomnienie, powrót); błąd serwera po kliknięciu „Dodaj do koszyka”; przycisk, który nie reaguje, choć strony odpowiadają 200; skrypty zamówienia, które się nie uruchomiły; błąd przy przeliczaniu zamówienia; zapora; produkt testowy niedostępny; dwie strony naraz z osobnym stanem; nagłówek dla zapory; Telegram odmawia; maszyna bez internetu; strona nieosiągalna; przeglądarka się nie uruchamia; błędny plik ustawień. Zapytanie do obcego adresu ani razu nie wyszło.
- Kopia lokalna sklepu: oba języki przechodzą, po ok. 11 s na język.
- **Odtworzona awaria z 03.12** (kopia lokalna, WooCommerce Multilingual 5.9.2 przy WPML 5.2.0): w dzienniku sklepu ten sam błąd co na produkcji (`get_multi_currency() on null` w pasku darmowej dostawy Blocksy). Strona główna dalej zwracała 200, a monitor zgłosił awarię w obu językach na kroku „strona produktu”, ze zrzutem ekranu. Po przywróceniu wersji 5.7.0 wysłał wiadomość o powrocie do normy, a przy następnym przejściu milczał.
- Zużycie zasobów (pomiar próbny 04.12, laptop z Windows, jedna strona w dwóch językach): przeglądarka do 378 MB pamięci, Node.js 121 MB, cztery procesy przeglądarki.
- **Nie sprawdzono:** działania na Linuksie i na maszynie docelowej, zachowania Cloudflare i SiteGround wobec ruchu z tej maszyny, prawdziwej wysyłki na Telegram i do healthchecks.io, przejścia na produkcji sklepu, strony `kalmed.co.uk`.
