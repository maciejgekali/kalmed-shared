# KAL-Med Languages: historia zmian

## 0.2.0 (2026-12-21)

Strona zapisu, część 1. Napisana w sesji projektu Apteki KAL-Med (sprawa B2, sesja 3). Sprawdzona tylko na kopii lokalnej sklepu z wyłączoną rodziną WPML; na żadnej produkcji nie działała i nie jest do tego gotowa.

- **Język i grupa nowych treści** (`Writer`): nowy wpis, produkt, wariant, plik i kategoria dostają wiersz w `icl_translations`; usunięte go tracą. Numer grupy nadawany pod blokadą bazy. `Translations::assign()`, `link()`, `remove()`; `Writer::with_language()` do tworzenia treści w innym języku niż język ekranu; akcja `kalmed_languages_linked`.
- **Kosz, przywracanie i usuwanie razem z wersjami** (ustawienie `sync_delete`, odczytywane z WPML).
- **Nazwy w adresie:** wpisy w różnych językach mogą mieć tę samą nazwę; nazwa kategorii zostaje niepowtarzalna we wszystkich językach (dopisek kodu języka).
- **Wersje produktu** (`ProductSync`): stan zmieniany jednym zapytaniem dla wszystkich wersji; pola wspólne (ceny, SKU, GTIN, podatek, waga, zdjęcia, kategorie, tagi, klasa wysyłki, produkty powiązane, data, kolejność, widoczność) należą do wersji w języku domyślnym; produkt połączony w parę bierze je ze źródła; ten sam SKU i GTIN dozwolony w obrębie grupy; pola z listy `copied_meta` kopiowane w postaci zapisanej.
- **Raport różnic** bez zapisu: `wp kalmed-languages check-products`, `ProductSync::differences()`.
- **E-maile w języku zamówienia** (`OrderEmails`): klient – język zamówienia, sklep – język domyślny, także gdy status zmienia się w panelu.
- **Ustawienia:** nowe klucze `copied_meta` i `sync_delete`. Listę pól kopiowanych daje się odczytać tylko przy włączonym WPML (WPML składa ją w trakcie pracy); odczyt przy wyłączonym WPML zostawia listę zapisaną wcześniej.
- **Zapytania:** pytanie WordPressa o istnienie pojęcia po identyfikatorze widzi wszystkie języki; `Queries::force_options()` (tłumaczone opcje także na ekranie panelu, na czas e-maila) i `Queries::strict()` (bez „rezerwy” języka domyślnego, na czas tworzenia treści).
- Testy: `tests/test-write.php` (72 sprawdzenia, zapisuje w bazie, tylko adres lokalny); `tests/test-languages.php` bez zmian, 44 z 44.

Czego nadal nie ma: ekranów w panelu, przycisku tłumaczenia, wersji nowych wariantów, powielania mediów, synchronizacji menu, tekstów JavaScript, odczytu danych Polylanga. Lista w `README.md`, część „Czego nie ma”.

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
