# Monitor ścieżki zakupu

Sprawdza z zewnątrz, czy w sklepie da się kupić: jako gość otwiera stronę produktu, dodaje go do koszyka, pobiera mini-koszyk, otwiera koszyk i stronę zamówienia, po polsku i po angielsku. **Nigdy nie składa zamówienia** i nie loguje się. Gdy ścieżka nie działa, wysyła wiadomość na Telegram.

Powstał po awarii sklepu z 03.12.2026: strony otwierały się poprawnie, a błąd krytyczny pojawiał się dopiero z produktem w koszyku, więc zwykły monitor „czy strona odpowiada” by go nie zauważył.

Stan: **etap M0 (skrypt i test lokalny) zakończony 03.12.2026. Monitor nie jest jeszcze nigdzie zainstalowany.** Plan etapów M1–M5: plik przekazania projektu sklepu (`AGENT_HANDOVER.md`, sekcja 7).

**Zmiana założeń – decyzja właściciela z 04.12.2026 (jeszcze niezrobione):** monitor ma używać prawdziwej przeglądarki (Playwright, Chromium bez okna) i pilnować dwóch stron, `apteka.kalmed.co.uk` i `kalmed.co.uk`, z możliwością dopisania kolejnych. Opis poniżej dotyczy obecnego programu bez przeglądarki, który zostaje w repozytorium do czasu przebudowy. Wymagania wobec maszyny i pomiar zużycia zasobów przez przeglądarkę: `NOTE_FOR_TRADE_AI_SESSION.md`. Scenariusz dla `kalmed.co.uk` nie jest jeszcze ustalony.

## Jak działa

- Jeden plik, `monitor.mjs`, Node.js 20 lub nowszy, bez dodatkowych pakietów i **bez przeglądarki**: wysyła te same zapytania HTTP, które wysyła przeglądarka klienta. Wykrywa błędy po stronie serwera (błąd krytyczny PHP, HTTP 500, pusta albo niekompletna strona). Nie wykrywa błędów, które istnieją tylko w skryptach przeglądarki (np. przycisk, który przestał reagować na kliknięcie).
- Jedno uruchomienie = jedno przejście obu języków. Uruchamia go zegar systemowy (docelowo co 10 minut).
- Nieudane przejście jest powtarzane po 60 s. Alarm idzie dopiero, gdy powtórka też się nie uda.
- W czasie awarii: jedna wiadomość na początku, przypomnienie co 30 minut, wiadomość o powrocie do normy.
- Zapora, która pokaże monitorowi test „czy jesteś człowiekiem” (Cloudflare, SiteGround), jest zgłaszana osobno jako „monitor zablokowany”, a nie jako awaria sklepu.
- Produkt testowy: lista kilku identyfikatorów na język. Gdy pierwszy zniknie ze sklepu albo skończy się na stanie, monitor bierze następny.
- Sygnał życia (healthchecks.io): po każdym przejściu. Gdy sklep nie działa albo wiadomości nie udało się wysłać, sygnał idzie jako „awaria”, więc healthchecks.io jest drugą, niezależną drogą powiadomienia. Gdy maszyna z monitorem nie ma internetu, sygnał nie idzie wcale i alarm podnosi healthchecks.io.

## Ślad w sklepie

Każde przejście zostawia w sklepie jedną sesję gościa z koszykiem na język (WooCommerce usuwa je sam po 48 godzinach). Przy uruchamianiu co 10 minut to około 290 sesji na dobę. Monitor nie uruchamia skryptów analitycznych, więc nie pojawia się w statystykach Google. Stanu magazynu nie zmienia.

## Pliki

| Plik | Co to |
|---|---|
| `monitor.mjs` | program |
| `config.apteka.json` | ustawienia dla produkcji sklepu |
| `config.apteka-local.json` | ustawienia dla kopii lokalnej (`http://localhost:8080`) |
| `tests/monitor.test.mjs` | testy z atrapą sklepu, Telegrama i healthchecks.io |

Sekrety nie leżą w repozytorium. Program czyta je ze zmiennych środowiskowych:

| Zmienna | Znaczenie |
|---|---|
| `KALMED_MONITOR_TELEGRAM_TOKEN` | token bota Telegram |
| `KALMED_MONITOR_TELEGRAM_CHAT_ID` | identyfikator rozmowy, do której idą alarmy |
| `KALMED_MONITOR_HEARTBEAT_URL` | adres sygnału życia w healthchecks.io |
| `KALMED_MONITOR_HEADER_SECRET` | opcjonalnie: wartość nagłówka `X-Kalmed-Monitor`, po której zapora może przepuszczać monitor |

## Uruchamianie

```text
node monitor/monitor.mjs --config monitor/config.apteka-local.json --dry-run
node --test monitor/tests/monitor.test.mjs
```

- `--dry-run`: niczego nie wysyła; wiadomość, która poszłaby na Telegram, jest wypisywana na ekran.
- `--state <plik>`: gdzie program pamięta, czy trwa awaria (domyślnie `var/state.json` obok pliku ustawień; katalog `var/` nie jest śledzony przez Git).
- Kod wyjścia: 0 – sklep działa; 1 – awaria potwierdzona i zgłoszona; 2 – monitor nie mógł zrobić swojego (brak internetu, wiadomość niewysłana, zły plik ustawień).

## Co sprawdzono 03.12.2026

- 9 testów automatycznych przechodzi (sklep zdrowy; błąd krytyczny w mini-koszyku: alarm, cisza, przypomnienie, powrót; zapora; produkt testowy niedostępny; Telegram odmawia; maszyna bez internetu; sklep nieosiągalny).
- Kopia lokalna sklepu: oba języki przechodzą w ok. 9 s. Po wstrzyknięciu błędu krytycznego w mini-koszyk (strony bez koszyka dalej zwracają 200) monitor zgłasza awarię na kroku „mini-koszyk”, a po usunięciu błędu – powrót do normy.
- **Nie odtworzono dokładnie błędu z 03.12** (Blocksy Companion, pasek darmowej dostawy): kopia lokalna nie uruchamia funkcji Blocksy Pro, bo licencja nie jest tam aktywna. Tamten błąd na produkcji występował w tym samym zapytaniu o mini-koszyk, które wysyła monitor, więc powinien zostać wykryty; to wniosek z dziennika błędów, a nie wynik próby.
- **Nie sprawdzono:** działania z maszyny docelowej, zachowania Cloudflare i SiteGround wobec ruchu z tej maszyny, prawdziwej wysyłki na Telegram i do healthchecks.io.
