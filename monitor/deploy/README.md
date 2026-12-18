# Monitor na maszynie w OVHcloud – instalacja i obsługa

Monitor działa na maszynie właściciela, na której pracuje projekt Trade-AI (bot handlujący prawdziwymi pieniędzmi). Jest tam drugim lokatorem: ma własnego użytkownika `kalmedmon` bez uprawnień administratora i twarde limity. **Boty mają pierwszeństwo.** Ten plik opisuje warunki uzgodnione z sesją Trade-AI, instalację i codzienną obsługę.

**Stan na 04.12.2026 (ok. 23:40 UTC):** maszyna jest przygotowana przez sesję Trade-AI. W katalogu `kalmedmon` są zainstalowane Node.js 24.23.0, kod monitora i przeglądarka (kroki 1–4 poniżej). Przejścia próbne na produkcyjnym sklepie (`--dry-run`, bez wysyłania czegokolwiek) przechodzą w obu językach, z włączoną piaskownicą; zapora nie zatrzymała monitora. **Zegar jest włączony od 04.12.2026, 23:54 UTC: monitor pilnuje sklepu co 10 minut.** Sekrety wpisane (bot `@KALMedHealthCheckBot`, sprawdzenie w healthchecks.io). Próby odbioru z prawdziwymi sekretami, 23:52–23:53 UTC: wymuszona awaria (niemożliwa reguła stylu w kopii pliku strony) → alarm wysłany na Telegram i sygnał życia „awaria”; powrót do normy → wiadomość „znów działa” i zwykły sygnał życia. Pierwsze przejście uruchomione przez zegar (23:55:00 UTC): poprawne, 23 s, sygnał życia wysłany. **Trzecia próba odbioru, 05.12.2026:** zegar zatrzymany o 10:35:30 UTC (ostatni sygnał życia 10:35:25) → healthchecks.io powiadomił właściciela e-mailem o 10:50 (relacja właściciela), czyli po 15 minutach ciszy; to zgadza się z okresem 10 minut i zwłoką 5 minut. Zegar włączony o 10:53:09 UTC, przejście o 10:55 poprawne, sygnał życia wysłany. Powiadomienie o powrocie przyszło (potwierdzenie właściciela). Wszystkie trzy próby odbioru są zrobione. Ustawień sprawdzenia w healthchecks.io agent nie widzi.

**Strefa czasowa wiadomości (od 05.12.2026, decyzja właściciela):** godziny w alarmach podaje czas brytyjski (`timeZone` w `config/production/settings.json`), tak samo jak raport poranny. Na maszynie od commita `87dcf1b`.

**Raport poranny (od 05.12.2026, życzenie właściciela):** codziennie przy przejściu o 09:05 czasu brytyjskiego bot pisze, czy od poprzedniego raportu były błędy. Wysyła go zwykłe przejście z zegara; o pełnej godzinie nic się nie uruchamia (warunek Trade-AI). Godzina i strefa: `dailyReport` w `config/production/settings.json`. Dzień ostatniego raportu pamięta plik `~/kalmed-monitor/var/_monitor.json`.

## Pomiar z 04.12.2026 (maszyna docelowa, sklep produkcyjny, dwa języki)

| Co | Wynik |
|---|---|
| Czas przejścia | 24 s (siedem przejść: 23–25 s; ok. 11 s na język) |
| Pamięć Node.js, szczyt | 157 MB |
| Pamięć przeglądarki, szczyt | 156 MB (w tym 103 MB pamięci własnej procesów; reszta to pliki przeglądarki w pamięci podręcznej) |
| Razem naraz, szczyt | 313 MB (limit dławienia 1024 MB, limit twardy 1500 MB) |
| Czas procesora | ok. 17 s na przejście (przeglądarka 13,6 s, Node.js 3,5 s) |
| Procesy przeglądarki naraz | 7 |
| Dysk | 521 MB z 2,9 GB (Node.js 208 MB, przeglądarka 287 MB, kod z pakietami 19 MB) |
| Po przejściu | żaden proces nie zostaje; w `/tmp` nic od monitora |

Cały użytkownik `kalmedmon` miał w czasie mierzonego przejścia najwyżej 914 MB, z czego ok. 600 MB to pliki w pamięci podręcznej pozostałe po instalacji (system zwalnia je sam, gdy zbliża się limit). Limit dławienia nie został ani razu osiągnięty (`memory.events`: `high 0`, `oom_kill 0`).

**Przeglądarka przenosi swoje procesy do osobnej grupy** `app-org.chromium.Chromium-<pid>.scope` (przez systemd użytkownika). Grupa leży nadal w `user-1002.slice`, więc limity Trade-AI ją obejmują, ale: liczby, które systemd podaje dla samej usługi, dotyczą tylko Node.js, a zatrzymanie usługi nie sięga procesów przeglądarki. Dlatego plik usługi ma wiersz `ExecStopPost`, który po każdym przejściu usuwa przeglądarkę, gdyby została. Sprawdzone: po ubiciu programu przez limit czasu przeglądarka kończy się sama w ciągu 2 s.

**Piaskownica działa:** procesy przeglądarki nie mają flagi `--no-sandbox`, a proces strony (renderer) jest potomkiem zagnieżdżonego procesu „zygote”, czyli działa w osobnych przestrzeniach nazw.

## Warunki uzgodnione z sesją Trade-AI (odpowiedź z 04.12.2026)

Źródło: `C:\Projects\Trade-AI\NOTE_FOR_APTEKA_SESSION_monitor-on-vps.md`; po stronie Trade-AI zapis jest w `deploy/README.md`, część „Second tenant”.

| Sprawa | Ustalenie |
|---|---|
| Logowanie | `ssh -i ~/.ssh/kalmed_monitor_vps kalmedmon@178.32.38.238`; tylko ten użytkownik, bez sudo, bez przekierowywania portów |
| Katalog domowy | `/home/kalmedmon`, **osobny system plików 3 GB** na wszystko: Node.js, pakiety, przeglądarka, dzienniki, zrzuty ekranu |
| Pamięć | dławienie powyżej 1 GB, ubicie przy 1500 MB, bez pamięci wymiany |
| Procesor | najwyżej jeden rdzeń, niski priorytet |
| Procesy | najwyżej 512 (procesy i wątki razem) |
| Minuty zegara | **5, 15, 25, 35, 45, 55**; przejście trwa najwyżej cztery minuty. Bot pracuje o pełnej godzinie |
| Ręczne przejścia | **nie uruchamiać między minutą 58 a 02** |
| Adres `localhost` | każde połączenie użytkownika `kalmedmon` z `127.0.0.0/8` i `::1` jest odrzucane (poza DNS). Żadnego lokalnego serwera, portu debugowania przeglądarki ani pośrednika. Testy z `tests/` na maszynie nie zadziałają i nie są tam uruchamiane |
| Pliki tymczasowe | tylko w katalogu domowym: `TMPDIR=/home/kalmedmon/tmp` (katalog `/tmp` jest wspólny z botami) |
| Biblioteki systemowe | zainstalowane przez sesję Trade-AI. **Nie uruchamiać `playwright install --with-deps` ani `install-deps`** (wołają sudo) |
| Piaskownica przeglądarki | **włączona** (decyzja właściciela z 04.12.2026). Zgodę na nią daje profil AppArmor, który obejmuje tylko pliki `chrome`, `headless_shell` i `chrome-headless-shell` w `/home/kalmedmon/.cache/ms-playwright/chromium*/`. Nie ustawiać `PLAYWRIGHT_BROWSERS_PATH`. Gdy przeglądarka nie startuje („No usable sandbox”), **nie** wyłączać piaskownicy: zgłosić przez właściciela pełną ścieżkę pliku przeglądarki i treść błędu |
| Node.js | na maszynie go nie ma; własna kopia w katalogu domowym |
| Pomiar | przed włączeniem zegara zmierzyć pierwsze przejścia (czas, szczyt pamięci, procesor) i podać właścicielowi |

Sesja Trade-AI może w każdej chwili zatrzymać wszystko, co należy do monitora: `sudo systemctl stop user@1002.service`; na stałe: `sudo loginctl disable-linger kalmedmon`. Maszyna bywa restartowana po aktualizacjach jądra; zegar wraca wtedy sam.

**Ryzyko, którego limity nie usuwają** (z audytu Trade-AI): ucieczka z przeglądarki przez błąd jądra odsłoniłaby klucze trzymane na tej maszynie. Rada tamtej sesji dla właściciela: przenieść monitor na własny serwer najpóźniej przed pełnym uruchomieniem Trade-AI.

Właściciel wspomniał o trzech kolejnych projektach do pilnowania. Limity zostają: więcej stron wydłuża przejście, nie obciąża mocniej. Gdy jedno przejście przestanie się mieścić w czterech minutach, strony trzeba rozdzielić na kilka przejść (osobne katalogi ustawień i osobne zegary w minutach uzgodnionych z Trade-AI).

## Jak przejście mieści się w czterech minutach

- Plik usługi zatrzymuje przejście po 225 s i ubija je najpóźniej 10 s później. Zatrzymany w ten sposób program kończy się od razu kodem 2 i niczego nie zgłasza (inaczej zamknięcie przeglądarki pod trwającym sprawdzeniem wyglądałoby jak awaria strony); alarm podnosi wtedy healthchecks.io, bo sygnał życia nie przyszedł.
- Program sam kończy pracę przeglądarki po 175 s (`passBudgetSeconds` w `config/production/settings.json`); pozostałe sekundy są na wiadomość na Telegram i sygnał życia. Dzięki temu wolna strona kończy się zgłoszeniem, a nie ubitym programem.
- Sprawdzenie, na które zabrakło czasu, nie jest ani awarią, ani potwierdzeniem, że strona działa: stan strony się nie zmienia, przejście kończy się kodem 2, a sygnał życia idzie jako „awaria” z opisem „PRZEJŚCIE NIEPEŁNE”.
- Awaria, na której powtórne sprawdzenie zabrakło czasu, jest zgłaszana od razu, z dopiskiem „Sprawdzone raz”.
- Rachunek dla strony, która nie odpowiada wcale (sklep, dwa języki, krok czeka najwyżej 25 s): 25 + 25 + 60 s przerwy + 25 + 25 = 160 s.

## Układ na maszynie

| Ścieżka | Co to |
|---|---|
| `~/node/` | Node.js (własna kopia) |
| `~/kalmed-monitor/app/` | kod: zawartość katalogu `monitor/` z tego repozytorium; plik `COMMIT` mówi, z którego commita |
| `~/kalmed-monitor/var/` | stan (czy trwa awaria) i zrzuty ekranu z awarii (ostatnich 20) |
| `~/.config/kalmed-monitor/env` | sekrety, tryb 600, wpisuje właściciel |
| `~/.config/systemd/user/` | `kalmed-monitor.service` i `kalmed-monitor.timer` |
| `~/.cache/ms-playwright/` | przeglądarka (domyślne miejsce Playwrighta) |
| `~/tmp/` | pliki tymczasowe |

Dziennik przejść prowadzi systemd: `journalctl --user -u kalmed-monitor.service`.

## Wysyłka kodu na maszynę

Maszyna nie ma dostępu do GitHuba i nie trzyma klucza do repozytorium. Kod wysyła się z laptopa właściciela przez SSH (Git Bash, katalog repozytorium):

```text
monitor/deploy/push-to-server.sh kalmedmon@178.32.38.238
```

Skrypt wysyła tylko to, co jest zatwierdzone w Git (`HEAD`), podmienia cały katalog `~/kalmed-monitor/app`, nie rusza stanu ani sekretów i odmawia, gdy właśnie trwa przejście. Gdy zmienił się `package-lock.json`, wypisuje, że trzeba ponowić `npm ci` (i instalację przeglądarki, jeśli zmieniła się wersja Playwrighta).

**Uwaga (05.12.2026):** sama zmiana numeru wersji pakietu też zmienia `package-lock.json`. Katalog `node_modules` wtedy nie przechodzi do nowego kodu i następne przejście nie miałoby pakietów. Dlatego: wysyłać tuż po zakończonym przejściu i od razu wykonać na maszynie `export TMPDIR=$HOME/tmp PATH=$HOME/node/bin:$PATH; cd ~/kalmed-monitor/app/monitor && npm ci --omit=dev` (przy wersji 2.2.0 trwało to ok. 2 sekund; przeglądarka w `~/.cache/ms-playwright` zostaje, dopóki wersja Playwrighta jest ta sama).

**Wersja 2.3.0 (07.12.2026, wersja WordPressa; na maszynie od 07.12.2026, 11:37 UTC, commit `5001127`, `npm ci` wykonane, pierwsze przejście 11:45 UTC poprawne):** numer wersji w `package-lock.json` się zmienił, więc po wysyłce trzeba wykonać `npm ci` jak wyżej. Od tej wersji monitor, dla stron z blokiem `wordpress`, pyta najwyżej raz na godzinę `api.wordpress.org` i (tylko o nagłówki) `downloads.wordpress.org` – zwykłe zapytania HTTPS wychodzące z maszyny, bez przeglądarki; z `localhost` nadal nic się nie łączy, minuty zegara i czas przejścia bez zmian. Wynik leży w `~/kalmed-monitor/var/_wordpress.json`.

**Wersja 2.4.0 (09.12.2026, plik strony kalmed.co.uk i strona pytana z pominięciem cache; na maszynie od 09.12.2026, 12:55 UTC, commit `ccf3139`, `npm ci` wykonane, przejście próbne kalmed.co.uk 19 s, pierwsze przejście z zegara z obiema stronami 13:05 UTC poprawne, 42 s):** numer wersji w `package-lock.json` się zmienił, więc po wysyłce trzeba wykonać `npm ci` jak wyżej. Dochodzi druga strona, `config/production/sites/kalmed.json`: osiem wejść na `https://kalmed.co.uk` w każdym przejściu, bez nowych adresów wychodzących poza tę stronę. Minuty zegara, limit czasu i sekrety bez zmian. Po wysyłce: jedno przejście próbne z pomiarem (krok 4 niżej, osobny katalog stanu) i zapis czasu całego przejścia w `HANDOVER.md`; z laptopa sama strona kalmed.co.uk zajmowała ok. 5 s. Gdy zapora kalmed.co.uk zatrzyma ruch z maszyny, monitor zgłosi „monitor zablokowany” – wyjątek dodaje właściciel. Stan wysyłki: `HANDOVER.md` repozytorium.

**Wersja 2.5.0 (15.12.2026, aplikacja EHR przychodni `kalmedpro.co.uk`: rezerwacja online i poczta; na maszynie od 15.12.2026, 20:27 UTC, commit `8ed542a`, `npm ci` wykonane, przejście próbne EHR 4,7 s, pierwsze przejście z zegara z trzema stronami 20:35 UTC poprawne, 44 s):** numer wersji w `package-lock.json` się zmienił, więc po wysyłce trzeba wykonać `npm ci` jak wyżej (Playwright ten sam, przeglądarka zostaje). Dochodzi trzecia strona, `config/production/sites/ehr.json`: w każdym przejściu jedno wejście na `https://kalmedpro.co.uk/booking`, dwa albo trzy odczyty `/api/public/schedule` (monitor przechodzi tylko przychodnię „Laboratory Tests” – decyzja właściciela z 15.12.2026) i jeden odczyt stanu poczty; bez nowych adresów wychodzących poza tę stronę. Strony idą w kolejności nazw plików: `apteka`, `ehr`, `kalmed`. Minuty zegara i limit czasu bez zmian. Nowa wartość w pliku sekretów: `KALMED_MONITOR_MAIL_TOKEN_EHR`.

**Kolejność przy włączaniu, której nie wolno odwrócić** (wykonana 15.12.2026; zostaje jako wzór dla następnej strony tego rodzaju; inaczej monitor zgłosi awarię rezerwacji, której nie ma, i po trzech przejściach „monitor nie może odczytać stanu poczty”):

1. Token na maszynie (część „Token odczytu stanu poczty”, droga A, zmienna `KALMED_MONITOR_MAIL_TOKEN_EHR`); z maszyny wychodzi tylko skrót.
2. Skrót do `lib/monitoring/status-token.ts` w projekcie EHR i wdrożenie aplikacji na produkcję (robi sesja projektu EHR po zgodzie właściciela). Razem z nim na produkcję trafiają znaczniki `data-testid="booking-…"`, po których scenariusz znajduje elementy strony.
3. Dopiero potem plik `config/production/sites/ehr.json` do repozytorium (commit) i wysyłka kodu na maszynę, `npm ci`, przejście próbne z pomiarem (`--only ehr --dry-run`, osobny katalog stanu, krok 4 niżej) i zapis czasu całego przejścia w `HANDOVER.md`.

Do czasu kroku 3 plik `config/production/sites/ehr.json` celowo nie był w repozytorium, żeby wysyłka kodu przez inną sesję nie włączyła sprawdzania EHR przed wdrożeniem aplikacji; jest w nim od commita `8ed542a`.

Rachunek czasu (z laptopa, serwer deweloperski EHR): rezerwacja 3,9 s. Monitor przechodzi jedną przychodnię („Laboratory Tests”, jeden specjalista), więc najgorszy zwykły przypadek – brak terminu w dwóch miesiącach – to jedno otwarcie strony i dwa odczyty kalendarza (na produkcji odczyt kalendarza trwał 0,4–1,6 s, pomiar z 15.12.2026), czyli kilka sekund więcej. Gdy aplikacja nie odpowiada wcale, krok czeka najwyżej `stepTimeoutSeconds` (25 s) i scenariusz kończy się na pierwszym kroku; limit przejścia (175 s) działa jak dla pozostałych stron. Pomiar na maszynie (15.12.2026): przejście próbne samego EHR 4,7 s (rezerwacja 2,9 s, Node.js 1,8 s procesora); w przejściu z zegara rezerwacja EHR 2,6 s, całe przejście z trzema stronami 44 s (przed dodaniem EHR: 42 s).

**Wersja 2.6.0 (18.12.2026, newsletter strony; na maszynie od 18.12.2026, ok. 09:46 UTC, commit `82fa56a`, `npm ci` wykonane, pierwsze przejście z zegara 09:55 UTC poprawne, 48 s, z wierszem „newsletter Przychodnia KAL-Med: wysyłka trwa…”):** numer wersji w `package-lock.json` się zmienił, więc po wysyłce trzeba wykonać `npm ci` jak wyżej (Playwright ten sam, przeglądarka zostaje). Dla strony z blokiem `newsletter` w pliku dochodzi jedno zwykłe zapytanie HTTPS na przejście do tej samej strony (`/wp-json/kalmed-newsletter/v1/status`), równolegle z pracą przeglądarki; bez nowych adresów wychodzących, minuty zegara i limit czasu bez zmian. Strona bez bloku jest sprawdzana jak w 2.5.0; blok ma od 18.12.2026 plik `config/production/sites/kalmed.json`. Nowa wartość w pliku sekretów (siódma): `KALMED_MONITOR_NEWSLETTER_TOKEN_KALMED` (część „Token odczytu stanu wysyłki newslettera” niżej). Kolejność, której nie wolno odwrócić: token na maszynie, jego skrót w kodzie strony i wdrożenie, dopiero potem blok w `config/production/sites/kalmed.json` i wysyłka kodu. Stan: `HANDOVER.md` repozytorium.

## Pierwsza instalacja (wszystkie kroki wykonane 04.12.2026)

Wszystko jako `kalmedmon`, poza minutami 58–02. W każdej sesji najpierw: `export TMPDIR=$HOME/tmp PATH=$HOME/node/bin:$PATH; mkdir -p $TMPDIR`.

1. **Node.js** (wydanie LTS, to samo główne wydanie co na laptopie; `<wersja>` np. `v24.x.y`):

   ```text
   cd ~ && curl -fsSLO https://nodejs.org/dist/<wersja>/node-<wersja>-linux-x64.tar.xz
   curl -fsSL https://nodejs.org/dist/<wersja>/SHASUMS256.txt | grep " node-<wersja>-linux-x64.tar.xz$" | sha256sum -c -
   mkdir -p ~/node && tar -xJf node-<wersja>-linux-x64.tar.xz -C ~/node --strip-components=1 && rm node-<wersja>-linux-x64.tar.xz
   ```

2. **Kod:** z laptopa `monitor/deploy/push-to-server.sh kalmedmon@178.32.38.238`.
3. **Pakiety i przeglądarka** (sama przeglądarka bez okna, ok. 290 MB, bez `--with-deps`):

   ```text
   cd ~/kalmed-monitor/app/monitor && npm ci --omit=dev && npm run browser:install
   ```

4. **Przejście próbne z pomiarem**, bez sekretów i bez wysyłania czegokolwiek (`--dry-run`):

   ```text
   cd ~/kalmed-monitor/app/monitor && systemd-run --user --wait --collect -p MemoryAccounting=yes \
     --setenv=TMPDIR=$HOME/tmp --working-directory=$PWD \
     $HOME/node/bin/node monitor.mjs --config-dir config/production --state-dir $HOME/kalmed-monitor/var-proba --dry-run
   ```

   Liczby, które `systemd-run` wypisze na końcu, dotyczą tylko Node.js (przeglądarka jest w osobnej grupie, patrz „Pomiar”). Wynik (czas, szczyt pamięci, czas procesora) trafia do właściciela przed włączeniem zegara. Gdy zapora sklepu odeśle monitor do testu „czy jesteś człowiekiem”, program zgłosi „monitor zablokowany”; wyjątek w Cloudflare albo SiteGround dodaje właściciel.
5. **Sekrety** (wpisuje właściciel; plik `~/.config/kalmed-monitor/env`, tryb 600). Pusty plik z trzema nazwami już leży na maszynie (04.12.2026); wartość wpisuje się zaraz po znaku `=`, bez spacji i cudzysłowów:

   ```text
   KALMED_MONITOR_TELEGRAM_TOKEN=
   KALMED_MONITOR_TELEGRAM_CHAT_ID=
   KALMED_MONITOR_HEARTBEAT_URL=
   ```

   Skąd wziąć wartości i jak je wpisać: część „Kroki właściciela” niżej.
6. **Zegar.** Pliki usługi i zegara są już skopiowane do `~/.config/systemd/user/` (04.12.2026), a usługa uruchomiona raz ręcznie przeszła poprawnie. Zostało włączenie zegara, po wpisaniu sekretów i próbach odbioru (etap M4):

   ```text
   systemctl --user enable --now kalmed-monitor.timer
   ```

   Po zmianie plików w repozytorium: `cp ~/kalmed-monitor/app/monitor/deploy/kalmed-monitor.{service,timer} ~/.config/systemd/user/ && systemctl --user daemon-reload`.

## Kroki właściciela: bot na Telegramie, healthchecks.io, plik sekretów

Token bota i adres sygnału życia zna tylko właściciel i maszyna. Nie trafiają do repozytorium, do rozmowy z agentem ani do dzienników.

**A. Bot na Telegramie** (alarmy przychodzą jako wiadomości od bota):

1. W Telegramie otwórz rozmowę z `@BotFather` (oficjalny bot Telegrama do zakładania botów) i wyślij `/newbot`.
2. Podaj nazwę, np. `KAL-Med Monitor`, i nazwę użytkownika kończącą się na `bot`. BotFather odpowie **tokenem** (długi ciąg z dwukropkiem). To jest pierwsza wartość.
3. Otwórz rozmowę z nowym botem i naciśnij „Start” (bot może pisać tylko do osoby, która zaczęła z nim rozmowę).
4. W przeglądarce otwórz adres `https://api.telegram.org/bot<TOKEN>/getUpdates` (w miejsce `<TOKEN>` wklej token). W odpowiedzi znajdź `"chat":{"id":` – liczba za nim to **identyfikator rozmowy**, druga wartość.

**B. Sprawdzenie w healthchecks.io** (podnosi alarm, gdy monitor zamilknie albo sam zgłosi kłopot):

1. Zaloguj się, wybierz „Add Check”, nazwij je np. `KAL-Med monitor stron`.
2. Harmonogram prosty: okres (Period) 10 minut, zwłoka (Grace Time) 5 minut.
3. Sprawdź, że do sprawdzenia jest przypięty kanał powiadomień, z którego korzystasz.
4. Skopiuj adres sygnału („ping URL”, zaczyna się od `https://hc-ping.com/`). To trzecia wartość.

Nazwy pól w healthchecks.io są podane z pamięci agenta i mogły się zmienić.

**C. Wpisanie wartości na maszynie.** Polecenie otwiera na maszynie prosty edytor tekstu `nano` z plikiem sekretów (PowerShell na laptopie):

```text
ssh -t -i $HOME\.ssh\kalmed_monitor_vps kalmedmon@178.32.38.238 "nano ~/.config/kalmed-monitor/env"
```

Wklej każdą wartość zaraz po znaku `=` w jej wierszu. Zapis: `Ctrl+O`, `Enter`. Wyjście: `Ctrl+X`. Potem agent wysyła wiadomość próbną i robi próby odbioru (etap M4); zawartości pliku nie wypisuje.

Doświadczenie z 04.12.2026: edytor przerwany bez zapisu zostawia wpisy w pliku `env.save` obok. Identyfikatora rozmowy nie trzeba szukać ręcznie: gdy token jest już w pliku, a właściciel napisał do bota, agent odczytuje identyfikator na maszynie zapytaniem `getUpdates` i wpisuje go sam (token nie opuszcza maszyny).

## Token odczytu stanu poczty (od wersji 2.2.0; dla sklepu wykonane 07.12.2026)

**Sklep, 07.12.2026:** token utworzony drogą A ok. 09:40 UTC, skrót w kodzie sklepu od 09:51 UTC, wysyłka we wtyczce włączona ok. 10:20 UTC, blok `mail` na maszynie od 10:47 UTC (commit `f587675`), pierwsze przejście z odczytem poczty 10:55 UTC `OK`. Plik sekretów ma teraz cztery wiersze.

**kalmed.co.uk, 09.12.2026:** token utworzony drogą A ok. 15:29 UTC (zmienna `KALMED_MONITOR_MAIL_TOKEN_KALMED`), skrót w kodzie strony (moduł `mail-monitor.php` jej własnej wtyczki) od 15:29 UTC, blok `mail` na maszynie od ok. 16:06 UTC (commit `ae71256`), pierwsze przejście z odczytem poczty 16:15 UTC `OK`. Plik sekretów ma teraz pięć wartości (i wiersz komentarza). Przed wysyłką bloku sprawdzono odczytem stanu z maszyny, że kontrola godzinna wtyczki jest zaplanowana (`check.next` z liczbą); bez tego monitor po 150 minutach zgłasza „kontrola połączenia co godzinę nie wykonała się ani razu”.

**Aplikacja EHR (`kalmedpro.co.uk`), 15.12.2026:** token utworzony drogą A ok. 20:16 UTC (zmienna `KALMED_MONITOR_MAIL_TOKEN_EHR`), skrót w kodzie aplikacji na produkcji od ok. 20:25 UTC (commit `b0011a8` projektu EHR), plik strony z blokiem `mail` na maszynie od 20:27 UTC (commit `8ed542a`), pierwsze przejście z odczytem poczty 20:35 UTC `OK`. Plik sekretów ma teraz sześć wartości. Skrót nie idzie do wtyczki ani filtra, tylko do stałej `TOKEN_HASHES` w pliku `lib/monitoring/status-token.ts` projektu EHR i wymaga wdrożenia aplikacji. Adres stanu: `/api/public/monitor/mail-status`; bez skrótu w aplikacji odpowiada 404, bez tokenu albo ze złym tokenem 403. Kolejność kroków: „Wersja 2.5.0” w części „Wysyłka kodu na maszynę”.

**Uwaga do kolejności:** blok `mail` dodaje się dopiero po włączeniu wysyłki we wtyczce strony. Monitor zgłasza „wysyłka przez Microsoft 365 jest wyłączona” już przy pierwszym przejściu.

Strona z blokiem `mail` w swoim pliku potrzebuje na maszynie czwartej wartości w pliku sekretów: tokenu, po którym wtyczka KAL-Med Mail tej strony wpuszcza monitor. Dwie drogi:

**A. Token powstaje na maszynie i jej nie opuszcza (zalecane).** Polecenie tworzy losowy token, dopisuje go do pliku sekretów i wypisuje tylko jego skrót SHA-256. Skrót nie jest sekretem: nie da się z niego odtworzyć tokenu.

```text
ssh -i ~/.ssh/kalmed_monitor_vps kalmedmon@178.32.38.238 "T=\$(openssl rand -hex 32) && printf 'KALMED_MONITOR_MAIL_TOKEN_APTEKA=%s\n' \"\$T\" >> ~/.config/kalmed-monitor/env && printf '%s' \"\$T\" | sha256sum | cut -d' ' -f1"
```

Skrót trafia do kodu strony przez filtr wtyczki (w sklepie: własna wtyczka `kalmed-custom-features`):

```php
add_filter( 'kalmed_mail_status_token_hashes', static fn( array $hashes ): array => array_merge( $hashes, [ '<skrót>' ] ) );
```

**B. Token powstaje w panelu strony.** KAL-Med → Poczta → „Utwórz token”; token jest pokazywany raz i właściciel wkleja go do pliku sekretów (`nano`, jak w części C wyżej) w wierszu `KALMED_MONITOR_MAIL_TOKEN_APTEKA=`.

Kolejność przy pierwszym włączeniu: najpierw wtyczka 0.2.0 i token po stronie sklepu, potem wartość na maszynie, na końcu blok `mail` w `config/production/sites/apteka.json` i wysyłka kodu. Blok dodany wcześniej da po trzech przejściach alarm „monitor nie może odczytać stanu poczty”.

## Token odczytu stanu wysyłki newslettera (od wersji 2.6.0)

**kalmed.co.uk, 18.12.2026:** token utworzony ok. 09:40 UTC poleceniem niżej (zmienna `KALMED_MONITOR_NEWSLETTER_TOKEN_KALMED`), skrót w kodzie strony (własna wtyczka 0.131.0) od ok. 09:40 UTC, z maszyny 200 z tokenem i 403 bez, blok `newsletter` na maszynie od ok. 09:46 UTC (commit `82fa56a`), pierwsze przejście z odczytem stanu wysyłki 09:55 UTC `OK`. Plik sekretów ma teraz siedem wartości.

Strona z blokiem `newsletter` w swoim pliku potrzebuje na maszynie tokenu, po którym jej adres stanu wysyłki wpuszcza monitor. To osobny token, inny niż token poczty tej strony. Powstaje na maszynie i jej nie opuszcza; polecenie dopisuje go do pliku sekretów i wypisuje tylko skrót SHA-256, który nie jest sekretem:

```text
ssh -i ~/.ssh/kalmed_monitor_vps kalmedmon@178.32.38.238 "T=\$(openssl rand -hex 32) && printf 'KALMED_MONITOR_NEWSLETTER_TOKEN_KALMED=%s\n' \"\$T\" >> ~/.config/kalmed-monitor/env && printf '%s' \"\$T\" | sha256sum | cut -d' ' -f1"
```

Na kalmed.co.uk skrót trafia do stałej `TOKEN_HASHES` w pliku `includes/newsletter-status.php` własnej wtyczki strony (lista: obok skrótu tokenu, którym stan czyta projekt strony) i wymaga wdrożenia tego pliku. Bez tokenu albo ze złym tokenem adres odpowiada 403. Kolejność: token, skrót na stronie, potem blok w pliku strony i wysyłka kodu; blok dodany wcześniej da po trzech przejściach wiadomość „monitor nie może odczytać stanu wysyłki”.

## Obsługa

| Potrzeba | Polecenie (jako `kalmedmon`) |
|---|---|
| Kiedy następne przejście | `systemctl --user list-timers kalmed-monitor.timer` |
| Wynik ostatnich przejść | `journalctl --user -u kalmed-monitor.service -n 20 --no-pager` |
| Przejście teraz (poza minutami 58–02) | `systemctl --user start kalmed-monitor.service` |
| Wstrzymać monitor | `systemctl --user disable --now kalmed-monitor.timer` |
| Zajętość dysku | `df -h ~ && du -sh ~/node ~/kalmed-monitor ~/.cache/ms-playwright ~/tmp` |
| Która wersja kodu | `cat ~/kalmed-monitor/app/COMMIT` |

Wynik usługi: kod 0 – wszystko działa; kod 1 – awaria strony, właściciel powiadomiony (systemd pokazuje usługę jako poprawnie zakończoną); kod 2 – monitor nie mógł zrobić swojego (usługa „failed”).

Zmiana plików `kalmed-monitor.service` albo `kalmed-monitor.timer`: po wysyłce kodu skopiować je ponownie (krok 6) i wykonać `systemctl --user daemon-reload`. Minut zegara nie zmienia się bez zgody strony Trade-AI.
