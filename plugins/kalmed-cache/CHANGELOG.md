# KAL-Med Cache: historia zmian

## 1.1.0 (2026-12-09)

Napisana w sesji projektu kalmed.co.uk, przed wdrożeniem wtyczki na tej stronie. Sprawdzona lokalnie na kopii kalmed.co.uk (WordPress 7.2, Polylang 3.9.3, bez WooCommerce i WPML) na atrapie gniazda Site Tools; w sklepie jeszcze nie.

- Nowa integracja z Polylangiem (`includes/integrations/class-polylang.php`): czyszczenie celowane wpisu obejmuje wszystkie opublikowane wersje językowe; katalog języka i strona główna każdego języka liczą się jako cała wersja językowa (czyści je tylko pełne czyszczenie); tłumaczenie tekstu zapisane w panelu czyści całą witrynę.
- Poprawka dla witryn z Polylangiem: w 1.0.0 `purge_post()` dla strony głównej języka (`/strona-glowna/`) czyściło ten adres z podstronami, czyli jedną wersję językową zamiast całej witryny (scenariusz F1 rdzenia nie przechodził na kalmed.co.uk).
- Na witrynie z Polylangiem integracja z WPML jest zdejmowana (Polylang odpowiada na część filtrów WPML). Plik `class-wpml.php` jest bez zmian; na witrynie z prawdziwym WPML nic się nie zmienia.
- Nowe scenariusze `tests/scenarios-polylang.php`.
- Bez zmian: rdzeń (`class-cache.php`), ekran w panelu, integracje z WooCommerce, WPML i WP-Optimize. Zmienione pliki na serwerze: `kalmed-cache.php` (numer wersji, wczytanie nowej klasy) i nowy `includes/integrations/class-polylang.php`.

## 1.0.0 (2026-12-05)

Pierwsza wersja. Napisana w sesji projektu Apteki KAL-Med z modułu „Cache stron” przygotowanego w projekcie kalmed.co.uk (`handoff/apteka-site-cache`). Sprawdzona tylko lokalnie na atrapie gniazda Site Tools; na prawdziwym serwerze SiteGround jeszcze nie działała.

- Rdzeń: kolejka zmian wysyłana raz na końcu żądania do Dynamic Cache serwera SiteGround; czyszczenie celowane (adres z podstronami) albo całej witryny; wykrywanie wdrożenia przez FTP po dacie i rozmiarze plików; dziennik 40 ostatnich czyszczeń i liczniki dnia.
- Reguły WordPressa: strony, wpisy, treści wbudowane, kategorie, tagi, menu, komentarze, widżety, ustawienia motywu, wtyczki, aktualizacje.
- Integracja z WooCommerce: stan magazynowy i zapis bez zmian widocznych na listach czyszczą stronę produktu; cena, nazwa, dostępność, status i kategoria – całą witrynę.
- Integracja z WPML: czyszczenie celowane obejmuje wszystkie wersje językowe wpisu. Adres każdej wersji jest czytany po przełączeniu WPML na jej język, bo w żądaniu ze strony i z panelu `get_permalink()` zwraca adres w języku bieżącego żądania.
- Integracja z WP-Optimize (okres przejściowy): jego cache stron jest czyszczony razem z cache serwera i przed nim.
- Ekran w panelu: stan, „Wyczyść cały cache”, „Wyczyść ten adres”, dziennik. Funkcje dla własnego kodu witryny: `purge_post()`, `purge_url()`, `flush_all()`, `status()`.
- Różnice wobec modułu źródłowego: reguły sklepu, WPML i WP-Optimize w osobnych plikach integracji; lista obserwowanych plików liczona z aktywnych wtyczek `kalmed-*` zamiast wpisana na stałe; `purge_post()` dla strony głównej czyści całą witrynę (wcześniej nie robiło nic); nazwy opcji i filtrów `kalmed_cache_*`.
