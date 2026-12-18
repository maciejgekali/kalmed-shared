# KAL-Med Languages

Wtyczka WordPress: dwa języki strony bez WPML. Wspólna dla Apteki KAL-Med (WooCommerce, dziś WPML) i kalmed.co.uk (dziś Polylang).

**Wersja 0.1.0 to szkielet do prób na kopii lokalnej sklepu. Nie działa na żadnej produkcji i nie wolno jej tam włączać:** pokazuje stronę w dwóch językach, ale nie umie jeszcze zapisywać (część „Czego nie ma”).

## Po co

Sklep płaci za rodzinę WPML (WPML, String Translation, WooCommerce Multilingual), a korzysta z małej jej części: dwa języki, język w adresie, pary wersji językowych, tłumaczenia tekstów. Wtyczka ma dać to samo własnym kodem, bez zmiany danych: czyta te same tabele, które zapisał WPML, więc powrót do WPML to wyłączenie jednej wtyczki i włączenie trzech.

## Jak działa

| Rzecz | Jak |
|---|---|
| Język żądania | pierwszy katalog adresu (`/en/…` = angielski, bez katalogu = język domyślny); w panelu parametr `lang` (także `all`) albo język edytowanego wpisu; żądanie `admin-ajax.php` ze strony bierze język strony, z której przyszło; WP-CLI i cron = język domyślny |
| Wersje językowe | tabela `icl_translations` WPML, bez zmian (typ elementu, identyfikator, grupa `trid`, język); wtyczka tylko czyta |
| Listy wpisów i kategorii | każde zapytanie WordPressa dostaje warunek języka (`posts_join`, `posts_where`, `terms_clauses`); typ w trybie „z rezerwą” pokazuje w drugim języku wpis języka domyślnego, gdy wersji brak |
| Adresy | wpis i kategoria mają zawsze adres we własnym języku; początki adresów mają wariant na język (`/produkt/` i `/en/product/`, `/kategoria-produktu/` i `/en/product-category/`); reguły adresów dostają bliźniaka dla każdego wariantu |
| Zły język w adresie | 301 na adres w języku żądania (`/en/produkt/x/` → `/en/product/y/`, `/en/koszyk/` → `/en/cart/`) |
| Strony z ustawień | strona główna, koszyk, zamówienie, konto, regulamin: identyfikator z opcji zamieniany na wersję w języku żądania |
| Menu | menu przypisane do miejsca w motywie zamieniane na swoją wersję językową; pozycja zmiany języka w wybranych menu |
| `hreflang` | w nagłówku strony dla każdej wersji i `x-default` (język domyślny); nie na dalszych stronach list i nie tam, gdzie jest tylko jedna wersja |
| Teksty z bazy | tabele `icl_strings` i `icl_string_translations` WPML (nazwa i opis strony, teksty z opcji, widżety blokowe, nazwy metod płatności i dostawy) |
| Teksty wtyczek i motywu | oficjalne paczki językowe; pliki, które String Translation zapisał w `wp-content/languages/wpml/`, są drugim źródłem i tylko wypełniają braki |
| Lista języków | w stopce (gdy tak było w WPML) i jako dostawca języków dla motywu Blocksy |
| Zgodność | wtyczka odpowiada na udokumentowane filtry WPML: `wpml_current_language`, `wpml_default_language`, `wpml_active_languages`, `wpml_object_id`, `wpml_element_trid`, `wpml_get_element_translations`, `wpml_element_language_code`, `wpml_element_language_details`, `wpml_post_language_details`, `wpml_is_translated_post_type`, `wpml_is_translated_taxonomy`, `wpml_permalink`, `wpml_home_url`, `wpml_translate_single_string` i akcję `wpml_switch_language` |

Wtyczka **nie udaje WPML**: nie definiuje stałej `ICL_SITEPRESS_VERSION`, klas `SitePress` i `woocommerce_wpml`, zmiennej `$sitepress` ani funkcji `icl_*()`. Cudza wtyczka, która wykrywa WPML po nich, zaczęłaby wołać setki metod, których tu nie ma. Kod, który ma działać z obiema wtyczkami, pyta `has_filter( 'wpml_object_id' )` i używa filtrów z tabeli.

### Integracje

- **WooCommerce:** adres strony sklepu na język, koszyk przeliczony na produkty w języku żądania, język zamówienia w metadanej `wpml_language`, nazwy atrybutów z metadanej `attr_label_translations`, nazwy i opisy metod płatności, nazwy metod dostawy.
- **Blocksy:** dostawca języków przez `blocksy:i18n:register-providers` (przełącznik języka w nagłówku motywu).
- **All in One SEO:** wersje językowe w mapie witryny (`xhtml:link`).

## Ustawienia

Wtyczka ma własną opcję `kalmed_languages_settings` i bez niej nic nie robi. Ustawienia powstają raz, z konfiguracji WPML w bazie (WPML nie musi być włączony):

```powershell
.\wp.bat kalmed-languages import-wpml --dry-run   # pokazuje, nic nie zapisuje
.\wp.bat kalmed-languages import-wpml
.\wp.bat kalmed-languages status
```

To samo robi przycisk „Odczytaj ustawienia z WPML” na ekranie wtyczki (menu własnej wtyczki strony → „Języki”, a bez niej Narzędzia → „KAL-Med Languages”). Odczyt można powtarzać; danych WPML nie zmienia.

Dwie blokady: bez ustawień wtyczka jest bezczynna, a z ustawieniami jest bezczynna, dopóki WPML jest wśród aktywnych wtyczek (ekran i panel mówią o tym wprost). Dwie wtyczki językowe naraz nie pracują.

Odinstalowanie usuwa tylko opcję `kalmed_languages_settings`. Tabel `icl_*` wtyczka nigdy nie usuwa ani nie zmienia.

## Filtry

| Filtr | Do czego |
|---|---|
| `kalmed_languages_slug_groups` | dodatkowe początki adresów z wariantem na język |
| `kalmed_languages_page_options` | dodatkowe opcje z identyfikatorem strony, zamieniane na wersję językową |
| `kalmed_languages_archive_page` | strona, która jest archiwum typu wpisu (sklep) |
| `kalmed_languages_flag_url` | adres obrazka flagi |
| `kalmed_languages_own_translations_dir` | katalog z plikami tłumaczeń String Translation |
| `kalmed_languages_admin_parent` | menu, pod którym jest ekran wtyczki |

## Czego nie ma (0.1.0)

Wtyczka tylko czyta. Dopóki tych rzeczy nie ma, nie zastąpi WPML na działającej stronie:

1. **Zapis:** nowy wpis, produkt ani kategoria nie dostają języka ani pary; nie ma ekranu „dodaj wersję językową”; nie ma pilnowania, żeby dwa wpisy w różnych językach mogły mieć ten sam adres.
2. **Sklep:** stan magazynowy, cena, zdjęcia i inne pola wspólne nie są przenoszone między wersjami produktu (to robi dziś WooCommerce Multilingual). Sprzedaż wersji angielskiej nie zmniejszyłaby stanu wersji polskiej.
3. **Poczta:** wiadomości o zamówieniu nie są wysyłane w języku zamówienia.
4. **Panel:** listy pokazują tylko język domyślny (albo `?lang=en`, `?lang=all`), ale bez przełącznika języka, bez kolumny języka i z licznikami dla obu języków naraz.
5. **Teksty JavaScript** (pliki `.json` tłumaczeń) i edycja tłumaczeń tekstów: tłumaczenia z `icl_strings` można czytać, nie ma ekranu, który je zmienia.
6. **Polylang:** odczytu danych Polylanga (kalmed.co.uk) nie ma.

## Jak sprawdzano

Tylko na kopii lokalnej sklepu (WordPress 7.2, WooCommerce 11.4.1, PHP 8.4), 2026-12-18:

- `tests/test-languages.php` – 44 sprawdzenia (brak imitacji WPML, adresy, para produktu przez filtry `wpml_*`, przełączanie języka, strony przez HTTP, przekierowania, kategorie). Uruchomienie w projekcie sklepu: `.\wp.bat eval-file wp-content/plugins/kalmed-languages/tests/test-languages.php`. Wymaga wtyczki włączonej zamiast WPML.
- Porównanie 66 adresów sklepu (PL i EN, koszyk i zamówienie gościa, mapy witryny, wyszukiwanie, adresy w złym języku) z tym samym sklepem pod WPML: narzędzie `scripts/b2/snapshot.mjs` w projekcie sklepu. Wynik i lista świadomych różnic: `HANDOVER.md` w katalogu głównym repozytorium, część „KAL-Med Languages 0.1.0”.

Katalog `tests/` nie idzie na serwer.
