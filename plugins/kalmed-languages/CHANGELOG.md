# KAL-Med Languages: historia zmian

## 0.1.0 (2026-12-18)

Pierwsza wersja: szkielet do prób. Napisana w sesji projektu Apteki KAL-Med (sprawa B2, sesja 2). Sprawdzona tylko na kopii lokalnej sklepu z wyłączoną rodziną WPML; na żadnej produkcji nie działała i nie jest do tego gotowa.

- Język żądania z pierwszego katalogu adresu (`/en/`), ustawienia regionalne WordPressa według języka.
- Wersje językowe wpisów i kategorii czytane z tabeli `icl_translations` WPML; listy wpisów i kategorii tylko w języku żądania, z rezerwą języka domyślnego dla typów tak ustawionych.
- Adresy: katalog języka, tłumaczone początki adresów, bliźniacze reguły adresów, przekierowanie 301 z adresu w złym języku, strony z ustawień (strona główna, koszyk, zamówienie, konto) w wersji językowej.
- Menu w wersji językowej, pozycja zmiany języka w menu, lista języków w stopce, znaczniki `hreflang`.
- Teksty: tłumaczenia z `icl_strings` (opcje, nazwa strony, widżety blokowe) i pliki String Translation z `wp-content/languages/wpml/` jako drugie źródło po oficjalnych paczkach.
- Odpowiedzi na 14 filtrów `wpml_*` i akcję `wpml_switch_language`; bez stałej, klas, zmiennej globalnej i funkcji WPML.
- Integracje: WooCommerce (strona sklepu, koszyk, język zamówienia, atrybuty, metody płatności i dostawy), Blocksy (dostawca języków), All in One SEO (wersje językowe w mapie witryny).
- Ustawienia w opcji `kalmed_languages_settings`, składane z konfiguracji WPML: polecenia `wp kalmed-languages import-wpml` i `status`, przycisk na ekranie wtyczki.
- Testy: `tests/test-languages.php` (44 sprawdzenia).

Czego nie ma: zapisu wersji językowych, przenoszenia stanu i ceny między wersjami produktu, poczty w języku zamówienia, obsługi języków w panelu, tekstów JavaScript, odczytu danych Polylanga. Lista w `README.md`, część „Czego nie ma”.
