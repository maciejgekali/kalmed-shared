# KAL-Med Cache

Wtyczka WordPress: mówi serwerowi SiteGround, które zapamiętane strony są nieaktualne. Wspólna dla Apteki KAL-Med (WooCommerce + WPML) i kalmed.co.uk (Polylang).

## Po co

Gotowe strony trzyma serwer SiteGround (Dynamic Cache, do 12 godzin) i podaje je, zanim WordPress się uruchomi. Serwer sam nie wie, że zmieniła się cena, stan magazynowy albo treść. Bez czyszczenia odwiedzający widzi starą stronę.

Wtyczka niczego nie zapisuje do cache, nie wysyła nagłówków i nie zmienia odpowiedzi dla odwiedzających. Tylko zleca serwerowi usunięcie stron.

## Jak działa

1. W czasie jednego żądania wtyczka zbiera wszystko, co zmieniło się w sposób widoczny dla odwiedzających.
2. Na końcu żądania (`shutdown`, priorytet 9999) wysyła to raz, tą samą drogą co wtyczka SiteGround Speed Optimizer: jeden wiersz JSON do gniazda Site Tools serwera (`/chroot/tmp/site-tools.sock`).
3. Wynik trafia do dziennika (40 ostatnich czyszczeń) na ekranie wtyczki.

Poza serwerem SiteGround (kopia lokalna) gniazda nie ma i nic nie jest wysyłane; dziennik pokazuje wtedy „brak na tym serwerze”.

### Dwa zakresy

| Zakres | Co czyści | Kiedy |
|---|---|---|
| celowany | pojedyncze adresy razem z ich wariantami z parametrami (wpis we wszystkich wersjach językowych albo jeden adres) | zmiana widoczna tylko na jednej stronie |
| cała witryna | wszystko | zmiana widoczna na wielu stronach, więcej niż 40 adresów w jednym żądaniu, strona główna |

### Reguły rdzenia (każda witryna)

| Zdarzenie | Zakres |
|---|---|
| Zapis, publikacja, zdjęcie z publikacji lub usunięcie opublikowanej strony, wpisu albo innego typu z własną stroną | cała witryna |
| To samo dla treści wbudowanych w inne strony: pozycje menu, formularze Contact Form 7, bloki wielokrotnego użytku, szablony | cała witryna |
| Szkic przed i po zmianie | nic |
| Kategoria, tag, menu: nowe, zmienione, usunięte | cała witryna |
| Komentarz: zatwierdzony, cofnięty, edytowany, usunięty | strona wpisu |
| Menu, Customizer, widżety, ustawienia motywu, struktura adresów, zmiana motywu, włączenie lub wyłączenie wtyczki, aktualizacja | cała witryna |
| Wdrożenie plików przez FTP (zmieniona data albo rozmiar pliku PHP własnej wtyczki `kalmed-*`, tej wtyczki albo motywu potomnego) | cała witryna, przy pierwszym żądaniu po zmianie |
| Samo `update_post_meta()` albo zapis SQL | nic – wtyczka tego nie widzi; własny kod woła funkcje z części „Dla własnego kodu” |

### Witryny wielojęzyczne (integracje z WPML i Polylangiem)

| Zdarzenie | Zakres |
|---|---|
| Czyszczenie celowane wpisu (`purge_post()`, komentarz, stan produktu) | adresy wszystkich opublikowanych wersji językowych wpisu |
| Wpis jest stroną główną witryny albo wersji językowej | cała witryna |
| Tłumaczenie tekstu zapisane w panelu (WPML String Translation; Polylang: Języki → Tłumaczenia) | cała witryna |
| Adres katalogu języka (`/en/`) albo strony głównej języka razem z podstronami, podany w „Wyczyść ten adres” lub `purge_url()` | odrzucony – to cała wersja językowa, czyści ją „Wyczyść cały cache” |

Polylang z językiem branym z treści (kalmed.co.uk): strona główna języka jest zwykłą stroną, pod którą leżą wszystkie pozostałe strony tego języka (`/strona-glowna/`, `/home-page/`), więc jej adres z podstronami to cała wersja językowa. Integracja dopisuje te adresy do katalogów języków. Na witrynie z Polylangiem integracja z WPML jest zdejmowana: Polylang odpowiada na część filtrów WPML i bez tego obie integracje pracowałyby naraz.

### Reguły sklepu (integracja z WooCommerce)

| Zdarzenie | Zakres |
|---|---|
| Stan magazynowy bez zmiany dostępności (zamówienie, zwrot, anulowanie, przyjęcie dostawy) | strona produktu |
| Zapis produktu bez zmian widocznych na listach (opis, SKU, pola dodatkowe) | strona produktu |
| Stan albo dostępność jednego wariantu | strona produktu nadrzędnego |
| Cena, nazwa, adres, status, widoczność w katalogu, zdjęcie główne, kategoria, tag, marka | cała witryna |
| Produkt przestaje albo zaczyna być dostępny (wyprzedanie, powrót na stan) | cała witryna |
| Cena albo status wariantu (zmienia zakres cen produktu) | cała witryna |
| Nowy opublikowany produkt, publikacja szkicu, kosz, usunięcie | cała witryna |
| Zapis ustawień WooCommerce | cała witryna |
| Zamówienie nieopłacone, zmiana statusu zamówienia bez ruchu na stanie, szkic produktu | nic |

Cała witryna przy zmianie ceny czy dostępności: te dane są także na listach, w „podobnych produktach” na innych stronach i w wynikach wyszukiwania, a sortowanie i filtry sklepu to ten sam adres z parametrami.

## Pliki

| Plik | Co zawiera |
|---|---|
| `kalmed-cache.php` | nagłówek, wersja, wczytanie plików |
| `includes/class-cache.php` | rdzeń: kolejka, reguły WordPressa, wykrywanie wdrożenia, wysyłka do Site Tools, dziennik |
| `includes/class-admin.php` | ekran w panelu: stan, „Wyczyść cały cache”, „Wyczyść ten adres”, dziennik |
| `includes/integrations/class-woocommerce.php` | reguły dla produktów, wariantów i stanów magazynowych |
| `includes/integrations/class-wpml.php` | adresy wszystkich wersji językowych wpisu, katalogi języków, tłumaczenia tekstów |
| `includes/integrations/class-polylang.php` | to samo dla Polylanga, do tego strony główne języków; od 1.1.0 |
| `includes/integrations/class-wp-optimize.php` | okres przejściowy: czyści także cache stron WP-Optimize, dopóki ten istnieje na witrynie |
| `uninstall.php` | usuwa dziennik i zapisany odcisk plików przy usunięciu wtyczki |
| `tests/` | atrapa Site Tools i scenariusze; nie trafia na serwer |

Integracje dopinają się tylko do akcji i filtrów wtyczki, której dotyczą. Bez tej wtyczki na witrynie nic się nie uruchamia, więc nie ma czego włączać ani wyłączać osobno dla każdej witryny.

Kolejna integracja wielojęzyczna: wzór to `class-wpml.php` i `class-polylang.php` (filtry `kalmed_cache_post_urls` i `kalmed_cache_root_paths`).

## Dla własnego kodu witryny

Kod, który zmienia widoczne dane za plecami WordPressa (samo `update_post_meta()`, SQL), woła:

```php
\Kalmed\Cache\Cache::purge_post( $post_id, 'powód' ); // strona wpisu we wszystkich językach
\Kalmed\Cache\Cache::purge_url( $url, 'powód' );      // jeden adres razem z podstronami
\Kalmed\Cache\Cache::flush_all( 'powód' );            // cała witryna
\Kalmed\Cache\Cache::status();                        // stan dla kafelka na pulpicie
```

Powód jest pokazywany w dzienniku, więc piszemy go po polsku. Wywołanie zawsze przez `class_exists( '\Kalmed\Cache\Cache' )`, żeby witryna działała także bez wtyczki.

Filtry:

| Filtr | Do czego |
|---|---|
| `kalmed_cache_admin_parent` | pod którym menu jest ekran (domyślnie stała `KALMED_CF_MENU_SLUG` witryny, a bez niej „Narzędzia”) |
| `kalmed_cache_capability` | uprawnienie do ekranu i ręcznego czyszczenia (domyślnie `manage_options`, w sklepie `manage_woocommerce`) |
| `kalmed_cache_code_plugins`, `kalmed_cache_code_files` | które wtyczki i pliki liczą się jako wdrożenie |
| `kalmed_cache_claimed_post_types`, `kalmed_cache_embedded_post_types`, `kalmed_cache_site_taxonomies` | które typy wpisów i taksonomie mają własne reguły albo są częścią innych stron |
| `kalmed_cache_post_urls`, `kalmed_cache_root_paths`, `kalmed_cache_purge_post_id` | integracje wielojęzyczne i sklepowe |
| `kalmed_cache_other_caches`, `kalmed_cache_status_rows` | inny cache stron na witrynie (czyszczony przed cache serwera) |
| `kalmed_cache_targeted` | wyłącznik awaryjny: `__return_false` zamienia każde czyszczenie celowane na całą witrynę |
| `kalmed_cache_finish_request` | `__return_true` oddaje odpowiedź przeglądarce przed czyszczeniem (PHP-FPM); domyślnie wyłączone |
| `kalmed_cache_socket` | tylko do testów: adres atrapy Site Tools |

## Gdy czyszczenie się nie uda

- Błąd czyszczenia celowanego: jedna próba wyczyszczenia całej witryny. Udana nie jest zgłaszana jako problem.
- Brak połączenia z Site Tools: wtyczka przez 2 minuty nie próbuje ponownie (żeby nie spowalniać każdego zapisu), dziennik i kafelek pokazują „NIE wyczyszczony”. Wtedy cache czyści się ręcznie: Site Tools → Speed → Caching → Flush Cache.
- Błąd innego cache (WP-Optimize) nie zatrzymuje zapisu produktu ani zamówienia; jest pokazany w dzienniku.

## Testy lokalne

```bash
# 1. atrapa Site Tools (wypisuje każde zlecenie czyszczenia)
php wp-content/plugins/kalmed-cache/tests/fake-site-tools.php
# 2. skierowanie wtyczki na atrapę: skopiować na czas testów i potem usunąć
cp wp-content/plugins/kalmed-cache/tests/local-kalmed-cache-test.php wp-content/mu-plugins/
# 3. scenariusze
wp eval-file wp-content/plugins/kalmed-cache/tests/scenarios-core.php
wp eval-file wp-content/plugins/kalmed-cache/tests/scenarios-woocommerce.php
wp eval-file wp-content/plugins/kalmed-cache/tests/scenarios-polylang.php
```

- `scenarios-core.php`: strony, komentarze, kategorie, menu, funkcje publiczne, integracja z WP-Optimize na atrapie. Działa na każdej witrynie.
- `scenarios-woocommerce.php`: zapis produktu, stany, zamówienia, warianty, REST, szkice, kategorie, opinie. Produkty testowe ustawia się zmiennymi `KC_SIMPLE` i `KC_VARIABLE` (domyślne numery są ze sklepu).
- `scenarios-polylang.php`: dwie strony testowe będące swoimi tłumaczeniami (jedna i obie opublikowane), strony główne i katalogi języków, tłumaczenia tekstów, zdjęcie integracji z WPML. Wymaga Polylanga z co najmniej dwoma językami; strony testowe usuwa na końcu.
- Atrapa z drugim argumentem `fail` odrzuca wszystko, z `fail-path` tylko czyszczenie celowane; port dla jednego procesu ustawia zmienna `KALMED_CACHE_TEST_PORT`.

Scenariusze działają tylko na kopii lokalnej (adres `localhost`), przywracają dane produktów i zostawiają w koszu jedną stronę i jeden produkt testowy, które usuwa następne uruchomienie albo `KC_CLEANUP=1`.

## Ograniczenia wersji 1.1.0

- Na prawdziwym serwerze SiteGround (sklep, od 2026-12-05) potwierdzone jest czyszczenie całej witryny. Nie sprawdzone: czyszczenie pojedynczej ścieżki przez gniazdo i czas jednego zlecenia. Wtyczka SiteGround wysyła tą drogą tylko całą witrynę i pojedyncze adresy; dlatego jest wyłącznik `kalmed_cache_targeted`.
- Zmian zapisanych samym `update_post_meta()` albo SQL wtyczka nie widzi.
- Zapis więcej niż 40 adresów w jednym żądaniu (na witrynie w dwóch językach to ponad 20 produktów) kończy się czyszczeniem całej witryny (celowo).
- Integracja z WP-Optimize sprawdzona tylko na atrapie; nazwy jego funkcji odczytane z kodu WP-Optimize 4.7.1.
- Integracja z Polylangiem sprawdzona na Polylangu 3.9.3 z językiem branym z treści (kalmed.co.uk, kopia lokalna). Nie sprawdzona: z językiem w katalogu adresu (`/en/…`), w subdomenie ani w osobnej domenie.
- Ustawień motywu zapisywanych poza `theme_mods_*` (np. opcje `gdlr_*` motywów GoodLayers) wtyczka nie zna: witryna zgłasza je sama przez `flush_all()`.
