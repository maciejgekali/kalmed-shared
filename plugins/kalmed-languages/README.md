# KAL-Med Languages

Wtyczka WordPress: dwa języki strony bez WPML. Wspólna dla Apteki KAL-Med (WooCommerce, dziś WPML) i kalmed.co.uk (dziś Polylang).

**Wersja 0.2.0 służy do prób na kopii lokalnej sklepu. Nie działa na żadnej produkcji i nie wolno jej tam włączać:** pokazuje stronę w dwóch językach, pilnuje języka nowych treści, wspólnego stanu i ceny wersji produktu oraz języka e-maili o zamówieniu, ale nie ma jeszcze ekranów w panelu ani przycisku tłumaczenia (część „Czego nie ma”).

## Po co

Sklep płaci za rodzinę WPML (WPML, String Translation, WooCommerce Multilingual), a korzysta z małej jej części: dwa języki, język w adresie, pary wersji językowych, tłumaczenia tekstów. Wtyczka ma dać to samo własnym kodem, bez zmiany danych: czyta te same tabele, które zapisał WPML, więc powrót do WPML to wyłączenie jednej wtyczki i włączenie trzech.

## Jak działa

| Rzecz | Jak |
|---|---|
| Język żądania | pierwszy katalog adresu (`/en/…` = angielski, bez katalogu = język domyślny); w panelu parametr `lang` (także `all`) albo język edytowanego wpisu; żądanie `admin-ajax.php` ze strony bierze język strony, z której przyszło; WP-CLI i cron = język domyślny |
| Wersje językowe | tabela `icl_translations` WPML, bez zmiany budowy (typ elementu, identyfikator, grupa `trid`, język); od 0.2.0 wtyczka dopisuje do niej wiersze nowych treści i usuwa wiersze usuniętych (część „Zapis”) |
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

- **WooCommerce:** adres strony sklepu na język, koszyk przeliczony na produkty w języku żądania, język zamówienia w metadanej `wpml_language`, nazwy atrybutów z metadanej `attr_label_translations`, nazwy i opisy metod płatności, nazwy metod dostawy; od 0.2.0 wspólny stan i pola wspólne wersji produktu (`ProductSync`) i e-maile w języku zamówienia (`OrderEmails`) – część „Zapis”.
- **Blocksy:** dostawca języków przez `blocksy:i18n:register-providers` (przełącznik języka w nagłówku motywu).
- **All in One SEO:** wersje językowe w mapie witryny (`xhtml:link`).

## Zapis (od 0.2.0)

### Język i grupa nowych treści (`Writer`, `Translations`)

| Rzecz | Jak |
|---|---|
| Nowy wpis, produkt, plik, kategoria | dostaje wiersz w `icl_translations`: język i własną grupę. Język: wymuszony przez `Writer::with_language()`, inaczej język wpisu nadrzędnego (wariant → produkt, strona podrzędna → strona, plik → wpis, do którego go dodano), inaczej język żądania. Wpis, który istniał wcześniej bez wiersza, dostaje język domyślny. Pozycja menu dostaje język swojego menu |
| Numer nowej grupy | `MAX(trid) + 1` pod nazwaną blokadą bazy (`GET_LOCK`), żeby dwa jednoczesne zapisy nie dostały tego samego numeru |
| Połączenie w parę | `Translations::link( $rodzaj, $id, $id_zrodla, $jezyk )` – osobny, świadomy krok; odmawia, gdy grupa ma już wersję w tym języku. Po połączeniu akcja `kalmed_languages_linked` |
| Tworzenie w innym języku niż język ekranu | `Writer::with_language( 'en', fn() => … )`: wszystko, co powstanie w środku, jest angielskie; język w mocy jest przełączony, a zapytania widzą tylko treści tego języka (bez „rezerwy” języka domyślnego) |
| Usunięcie | usunięty wpis albo kategoria traci wiersz |
| Kosz i usuwanie z wersjami | przy ustawieniu `sync_delete` (tak było w WPML): kosz, przywrócenie i trwałe usunięcie wpisu zabiera jego wersje. Nie dotyczy pozycji menu. Pliki biblioteki mediów: razem usuwane są tylko kopie tego samego pliku |
| Ta sama nazwa w adresie | dwa wpisy tego samego typu mogą mieć tę samą nazwę w adresie, gdy są w różnych językach (`/produkt/apap/` i `/en/product/apap/`); w jednym języku WordPress dopisuje „-2” jak zawsze |
| Nazwa kategorii w adresie | zostaje niepowtarzalna w taksonomii we wszystkich językach (jak w WPML): kategoria o tej samej nazwie w drugim języku dostaje dopisek kodu języka („uncategorized-en”) |
| Pytanie WordPressa „czy pojęcie o tym identyfikatorze istnieje” | widzi pojęcia wszystkich języków – inaczej kategorii wersji angielskiej nie dałoby się ustawić ani usunąć z polskiego ekranu |

### Wersje produktu (`ProductSync`)

Trzy reguły, te same, których trzymał się WooCommerce Multilingual (zmierzone na danych sklepu 2026-12-21: we wszystkich 342 grupach produktów oryginałem jest wersja w języku domyślnym; kategorie, tagi, klasa wysyłki, zdjęcia, galeria, produkty powiązane, data i kolejność są równe w 325 z 325 par):

1. **Stan należy do całej grupy.** Zamówienie zmienia stan jednym zapytaniem („stan = stan − 2”); to samo zapytanie obejmuje wszystkie wersje produktu (filtr `woocommerce_update_product_stock_query`), więc wersje nie mogą się rozjechać nawet przy dwóch zamówieniach naraz. Przed zmianą względną stan wersji jest wyrównywany do stanu kupowanej. Stan i dostępność ustawione w panelu na jednej wersji przechodzą na pozostałe. Liczba sprzedaży też.
2. **Pozostałe pola wspólne należą do oryginału** (wersji w języku domyślnym): ceny i daty promocji, SKU, GTIN, zarządzanie stanem, zamówienia oczekujące, próg niskiego stanu, waga i wymiary, podatek, wirtualny / do pobrania, kolejność, data, zdjęcie główne i galeria, klasa wysyłki, kategorie, tagi, marki, produkty powiązane, widoczność w katalogu, wyróżnienie; dla wariantu także włączony / wyłączony. Zapis oryginału przenosi je na wersje; zapis wersji przywraca je z oryginału (wersja ma własne tylko teksty). Identyfikatory zdjęć, pojęć i produktów są zamieniane na ich wersje w języku produktu docelowego; produkt powiązany bez wersji jest pomijany, kategorie bez wersji nie kasują kategorii produktu docelowego.
3. **Produkt połączony w parę** bierze wszystko powyższe (i stan) z produktu, z którym go połączono.

Do tego: wersje jednego produktu mogą mieć ten sam SKU i GTIN (WooCommerce odmawia tylko, gdy wartość ma produkt spoza grupy); pola z listy „kopiowane” w ustawieniach, których nie obejmują pola produktu (własne pola sklepu i innych wtyczek), są kopiowane w postaci zapisanej. Teksty nie są kopiowane nigdy: nazwa, opisy, nazwa w adresie, wartości atrybutów, pola SEO.

Raport bez zapisu – które wersje różnią się dziś od oryginału i w których polach (czyli co zmieni najbliższy zapis produktu): `wp kalmed-languages check-products`; w kodzie `ProductSync::differences( $id )`.

### E-maile w języku zamówienia (`OrderEmails`)

- E-mail do klienta: język zamówienia (metadana `wpml_language`; zamówienie bez niej liczy się jako złożone w języku domyślnym). E-mail do sklepu (nowe zamówienie, anulowane, nieudane): język domyślny. E-mail bez zamówienia (nowe konto, hasło): zostawiony WooCommerce.
- Niezależnie od tego, kto i gdzie go wywołał: klient w angielskiej kasie, właściciel zmieniający status w polskim panelu, bramka płatności.
- Jak: zamówienie jest odczytywane na początku akcji `…_notification` WooCommerce; w filtrze `woocommerce_allow_switching_email_locale` wtyczka przełącza teksty (locale), język w mocy (adresy, strony, tłumaczone opcje – także na ekranie panelu) i każe WooCommerce nic nie przełączać; `woocommerce_allow_restoring_email_locale` przywraca. Ustawienia e-maila są czytane na nowo dla każdej wiadomości: WooCommerce zapamiętuje temat i nagłówek z pierwszej wiadomości w żądaniu.

## Ustawienia

Wtyczka ma własną opcję `kalmed_languages_settings` i bez niej nic nie robi. Ustawienia powstają raz, z konfiguracji WPML w bazie:

```powershell
.\wp.bat kalmed-languages import-wpml --dry-run   # pokazuje, nic nie zapisuje
.\wp.bat kalmed-languages import-wpml
.\wp.bat kalmed-languages status
.\wp.bat kalmed-languages check-products         # od 0.2.0: różnice między wersjami produktów, bez zapisu
```

To samo robi przycisk „Odczytaj ustawienia z WPML” na ekranie wtyczki (menu własnej wtyczki strony → „Języki”, a bez niej Narzędzia → „KAL-Med Languages”). Odczyt można powtarzać; danych WPML nie zmienia.

**Lista pól kopiowanych między wersjami (`copied_meta`, od 0.2.0) daje się odczytać tylko przy włączonym WPML:** WPML nie trzyma jej w bazie, tylko składa w trakcie pracy z plików konfiguracyjnych wtyczek. Odczyt przy wyłączonym WPML zostawia listę zapisaną wcześniej i mówi o tym. W projekcie sklepu: `scripts/b2/import-settings-with-wpml.php`. Pola WooCommerce (cena, stan, SKU…) są przenoszone niezależnie od tej listy.

Dwie blokady: bez ustawień wtyczka jest bezczynna, a z ustawieniami jest bezczynna, dopóki WPML jest wśród aktywnych wtyczek (ekran i panel mówią o tym wprost). Dwie wtyczki językowe naraz nie pracują.

Odinstalowanie usuwa tylko opcję `kalmed_languages_settings`. Tabel `icl_*` wtyczka nigdy nie usuwa; ich budowy nie zmienia.

## Filtry

| Filtr | Do czego |
|---|---|
| `kalmed_languages_slug_groups` | dodatkowe początki adresów z wariantem na język |
| `kalmed_languages_page_options` | dodatkowe opcje z identyfikatorem strony, zamieniane na wersję językową |
| `kalmed_languages_archive_page` | strona, która jest archiwum typu wpisu (sklep) |
| `kalmed_languages_flag_url` | adres obrazka flagi |
| `kalmed_languages_own_translations_dir` | katalog z plikami tłumaczeń String Translation |
| `kalmed_languages_admin_parent` | menu, pod którym jest ekran wtyczki |
| `kalmed_languages_product_shared_fields` | pola, które wersja produktu bierze z oryginału (od 0.2.0) |
| `kalmed_languages_product_copied_meta` | pola własne kopiowane w postaci zapisanej z oryginału na wersje (od 0.2.0) |

Akcja `kalmed_languages_linked` (rodzaj, identyfikator, identyfikator źródła, język): element został właśnie wersją innego.

## Czego nie ma (0.2.0)

Dopóki tych rzeczy nie ma, wtyczka nie zastąpi WPML na działającej stronie:

1. **Panel:** nie ma ekranu „dodaj wersję językową”, przełącznika języka, kolumny języka na listach ani blokady pól wspólnych w wersji (zmiana ceny wpisana w wersji angielskiej wraca przy zapisie do ceny oryginału, bez komunikatu). Listy pokazują język domyślny albo `?lang=en`, `?lang=all`, z licznikami dla obu języków naraz.
2. **Przycisk tłumaczenia** (Claude API) i prompt edytowany w panelu.
3. **Warianty:** nowy wariant oryginału nie dostaje automatycznie wersji; budowa atrybutów produktu nie jest przenoszona między wersjami.
4. **Kategorie:** usunięcie kategorii nie usuwa jej wersji; domyślna kategoria produktu (`default_product_cat`) nie jest zamieniana na wersję językową.
5. **Media:** nowy plik ma jeden język i nie jest powielany na drugi (wersja produktu dostaje wtedy to samo zdjęcie); teksty alternatywne nie są tłumaczone.
6. **Pola wspólne wpisów innych niż produkt** (szablon strony, zdjęcie wyróżniające wpisu) nie są przenoszone.
7. **Synchronizacja menu** między językami.
8. **Teksty JavaScript** (pliki `.json` tłumaczeń) i edycja tłumaczeń tekstów: tłumaczenia z `icl_strings` można czytać, nie ma ekranu, który je zmienia.
9. **Polylang:** odczytu danych Polylanga (kalmed.co.uk) nie ma.
10. Żądanie REST tworzące produkt z SKU już zajętym przez własną wersję: WooCommerce blokuje SKU osobnym zapytaniem przy tworzeniu przez REST (`wc_product_pre_lock_on_sku`); nową wersję tworzy się bez SKU, a SKU dostaje przy połączeniu w parę.

## Jak sprawdzano

Tylko na kopii lokalnej sklepu (WordPress 7.2, WooCommerce 11.4.1, PHP 8.4). Oba zestawy wymagają wtyczki włączonej zamiast WPML; uruchomienie w projekcie sklepu: `.\wp.bat eval-file wp-content/plugins/kalmed-languages/tests/<plik>`.

- `tests/test-languages.php` – 44 sprawdzenia, nic nie zapisuje (brak imitacji WPML, adresy, para produktu przez filtry `wpml_*`, przełączanie języka, strony przez HTTP, przekierowania, kategorie). 2026-12-18 i ponownie 2026-12-21 na kodzie 0.2.0: 44 z 44.
- `tests/test-write.php` (od 0.2.0) – 72 sprawdzenia; **zapisuje w bazie** (tworzy i usuwa produkty, warianty, strony, kategorie i zamówienia o nazwie „KL test …”), e-maili nie wysyła (przechwytuje je przed wysyłką), działa tylko na adresie lokalnym. Język i grupa nowych treści, łączenie w parę, nazwy w adresie, pola wspólne przy połączeniu i przy zapisie w obie strony, stan przez ścieżkę zamówienia (jedno zapytanie na obie wersje, wyprzedanie, zwrot, naprawa rozjechanego stanu), liczba sprzedaży, SKU, warianty, raport różnic, kosz i usuwanie, e-maile klienta i sklepu dla zamówienia PL i EN. 2026-12-21: 72 z 72, dwa razy z rzędu; liczba wierszy `icl_translations` po teście taka sama jak przed.
- Porównanie 66 adresów sklepu (PL i EN, koszyk i zamówienie gościa, mapy witryny, wyszukiwanie, adresy w złym języku) z tym samym sklepem pod WPML: narzędzie `scripts/b2/snapshot.mjs` w projekcie sklepu, 2026-12-18, kod 0.1.0. Wynik i lista świadomych różnic: `HANDOVER.md` w katalogu głównym repozytorium.

Czego nie sprawdzono w 0.2.0: zapisu produktu i zmiany statusu zamówienia klikanych w panelu (testy idą przez WP-CLI i te same funkcje WooCommerce), prawdziwego zamówienia przez kasę z płatnością, wysyłki e-maili odkładanej w tle, pracy z trwałą pamięcią podręczną obiektów, wydajności.

Katalog `tests/` nie idzie na serwer.
