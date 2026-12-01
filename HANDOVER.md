# HANDOVER – stan wspólnego repozytorium kalmed-shared

Czytaj w całości na początku pracy nad wspólną wtyczką, zaraz po `AI_CONTEXT.md`. Aktualizuj po każdym zakończonym etapie.

## Która wersja jest gdzie

| Wtyczka | Wersja w repozytorium | kalmed.co.uk lokalnie | kalmed.co.uk produkcja | Apteka |
|---|---|---|---|---|
| KAL-Med Mail | 0.1.0 | dowiązana i włączona, bez ustawień (poczta idzie do Mailpita) | wgrana 2026-12-01 (osiem plików, bez `tests/`), **nieaktywna** – włącza właściciel | nie podpięta (WP Mail SMTP Pro zostaje do czasu sprawdzenia tutaj) |
| KAL-Med Cache | nie istnieje | – | – | – |

## Stan (2026-12-01)

Repozytorium założone 2026-12-01 w sesji 21 projektu kalmed.co.uk (wyjątek właściciela: „tak, ta sesja pisze”). GitHub: `maciejgekali/kalmed-shared`, prywatne, gałąź `main`.

**KAL-Med Mail 0.1.0 – co jest:** wysyłka całej poczty `wp_mail()` przez Microsoft Graph z jednej skrzynki, ekran ustawień z wiadomością próbną i dziennikiem, hasło aplikacji zaszyfrowane i ustawienia przypisane do adresu strony. Opis: `plugins/kalmed-mail/README.md`.

**Sprawdzone lokalnie (WordPress 7.1.3, PHP 8.4, atrapa usług Microsoftu `tests/mock-microsoft.js`):**

- 49 sprawdzeń w 13 scenariuszach (`tests/scenarios.php`): treść tekstowa i HTML, polskie znaki, DW, UDW, „odpowiedz do”, załączniki 300 KB i 5 MB z sumą kontrolną, wygasły token, 429, 500, 403, złe hasło, nieznany katalog, brak połączenia, wysyłka wyłączona, szyfrowanie i kopia bazy, dziennik bez danych osobowych.
- Ekran w panelu: zapis z błędem i poprawny, hasło nie wraca do strony, wiadomość próbna przy wyłączonej wysyłce, przypomnienie o wygasającym haśle, odmowa bez tokenu formularza i bez logowania, wiersz na ekranie KAL-Med → Przegląd, brak ostrzeżeń PHP.
- Prawdziwa ścieżka przez Contact Form 7 (reCAPTCHA obejściem tylko lokalnym): formularz kontaktowy EN, formularz pacjenta ze skanem 4 MB, komunikat „There was a problem sending your message” po odmowie.

**Nie sprawdzone (wymaga prawdziwego Microsoft 365):**

1. Czy token aplikacji bez uprawnień nadanych w Entra, z rolą `Application Mail.Send` nadaną w Exchange (RBAC for Applications), jest przyjmowany przez `sendMail`. Tak opisuje to dokumentacja; nie uruchamiane.
2. `tools/authorize-mailbox.ps1`: składnia poleceń pochodzi z dokumentacji Microsoftu, skrypt nie był uruchamiany. Wiersz z `New-ManagementRoleAssignment … -Role "Application Mail.Send"` jest złożony według wzoru z dokumentacji (tam przykład dotyczy innej roli). 2026-12-01: pierwsze uruchomienie przez właściciela zatrzymało się na instalacji modułu (`CommandAlreadyAvailable`: stary PowerShellGet 1.0.0.1 odmawia instalacji zależności PackageManagement), przed logowaniem, więc w Exchange nic się nie zmieniło. Poprawka: `Install-Module … -AllowClobber`; krok instalacji uruchomiony przez agenta na komputerze właściciela, moduł ExchangeOnlineManagement 3.11.1 jest zainstalowany dla użytkownika i się ładuje. Drugie uruchomienie (okno „jako administrator” na koncie `LocalAdmin`, innym niż zalogowane do Windows) zatrzymało się na logowaniu: `0x80070520 A specified logon session does not exist` – zawiódł pośrednik kont Windows (WAM), nie Entra; w Exchange nadal nic się nie zmieniło. Poprawka: `Connect-ExchangeOnline -DisableWAM` (przełącznik istnieje w 3.11.1; samo logowanie nie było sprawdzane przez agenta). Trzecie uruchomienie (17:51 UTC): logowanie przeszło, skrzynka `reception@kalmed.co.uk` jest skrzynką współdzieloną (SharedMailbox) i adres jest jej adresem głównym, **wskaźnik aplikacji w Exchange został utworzony** (`New-ServicePrincipal` działa). `New-ManagementScope` odmówił: organizacja nie ma włączonego dostosowywania (`Enable-OrganizationCustomization`, jednorazowa zmiana dla całej organizacji; dokumentacja Microsoftu nie podaje sposobu cofnięcia). Skrypt sprawdza teraz `IsDehydrated` i włącza dostosowywanie tylko z przełącznikiem `-EnableCustomization` (zgoda właściciela), potem ponawia tworzenie zakresu do 5 razy co 30 s. Czwarte uruchomienie (17:59 UTC, z `-EnableCustomization`, za zgodą właściciela): **dostosowywanie organizacji włączone** (`Enable-OrganizationCustomization` przeszło), ale `New-ManagementScope` przez 2,5 minuty nadal odmawiał tym samym komunikatem – Exchange jeszcze nie rozprowadził zmiany. Skrypt przy kolejnym uruchomieniu kończy się wtedy czytelnym „POCZEKAJ” zamiast surowego błędu. Do zrobienia: ponowić to samo polecenie po około godzinie. Nie uruchamiane: zakres, przypisanie roli, sprawdzenie końcowe. Sklep jest w tej samej organizacji, więc drugi raz ten krok nie będzie potrzebny.
3. Załączniki powyżej 3 MB: dokumentacja `sendMail` opisuje tylko załączniki do 3 MB. Formularz pacjenta kalmed.co.uk (nr 12980) przyjmuje skan do 10 MB. Sprawdzić wysyłkę 5 MB i 10 MB; jeśli Microsoft odmówi, potrzebna będzie wersja z roboczą wiadomością i sesją wysyłania (wymaga dodatkowej roli `Application Mail.ReadWrite`, czyli prawa czytania skrzynki – decyzja właściciela) albo niższy limit w formularzu. **Nie blokuje uruchomienia na kalmed.co.uk:** spis z 2026-12-01 (218 stron, lokalnie i na produkcji) pokazał, że formularz nr 12980 nie jest osadzony na żadnej stronie, a działające formularze nie wysyłają załączników. Od wieczora 2026-12-01 na kalmed.co.uk istnieją tylko dwa formularze kontaktowe (nr 5047 PL do `rejestracja@`, nr 5292 EN do `reception@`); oba formularze pacjenta (nr 10653 i 10657, dane medyczne) i cztery nieużywane, w tym nr 12980 z załącznikiem, właściciel kazał usunąć – są usunięte na stałe. Na kalmed.co.uk pytanie o załączniki powyżej 3 MB jest więc bezprzedmiotowe; zostaje otwarte dla sklepu.
4. Czy nazwa nadawcy z formularza („KAL-Med”) jest zachowana, czy Microsoft 365 wstawia nazwę skrzynki.
5. Czy wiadomość z UDW dociera do ukrytego odbiorcy.
6. Jak wiadomość wygląda u odbiorcy zewnętrznego (SPF, DKIM, DMARC). Domena kalmed.co.uk nie ma rekordów DKIM Microsoft 365; wiadomość powinna przejść DMARC przez SPF, ale warto włączyć DKIM w Microsoft 365 (dwa rekordy CNAME) – do zaproponowania właścicielowi.

## Ustalenia właściciela (2026-12-01)

- Poczta z formularzy ma iść przez Microsoft 365 własną wtyczką, wspólną dla kalmed.co.uk i sklepu, w prywatnym repozytorium; w sklepie ma docelowo zastąpić WP Mail SMTP Pro.
- Nadawca w kalmed.co.uk: `reception@kalmed.co.uk` (wszystkie formularze; odbiorcy bez zmian – interpretacja agenta, właściciel nie zaprzeczył). Nadawca w sklepie: `info@apteka.kalmed.co.uk`.
- Właściciel ma pełny dostęp administratora do Microsoft Entra.
- Repozytorium i nazwy: „nazwa ok” dla `kalmed-shared` i `kalmed-mail`.

**Decyzje agenta, o których właściciel jeszcze nie wie albo ich nie potwierdził:**

- Osobna aplikacja Entra dla każdej strony (własne hasło, prawo do jednej skrzynki).
- Ograniczenie do jednej skrzynki przez RBAC for Applications w Exchange Online, bez uprawnienia `Mail.Send` w Entra.
- Kopia w „Elementach wysłanych” domyślnie wyłączona (formularze pacjenta niosą dane medyczne i skan dokumentu; kopia dublowałaby je w skrzynce nadawczej).
- Nieudana wiadomość nie idzie zapasową drogą przez `mail()` serwera: formularz pokazuje błąd.
- Dane połączenia wpisywane w panelu (hasło zaszyfrowane w bazie), bo produkcyjnego `wp-config.php` agent nie zmienia.

## Co dalej

1. **Właściciel:** części A i B instrukcji `docs/kalmed-mail-entra.md` dla kalmed.co.uk.
2. **Wdrożenie na kalmed.co.uk:** pliki wysłane 2026-12-01 przez `scripts/deploy.js` projektu strony (wysyłka przez dowiązanie katalogu działa; pliki wywołane wprost oddają pustą odpowiedź, `tests/` na serwerze nie ma). Dalej: właściciel włącza wtyczkę w panelu, wpisuje dane (część C), wysyła wiadomość próbną przy wyłączonej wysyłce, potem włącza wysyłkę.
3. **Sprawdzenia na prawdziwej skrzynce:** punkty 1–6 z listy „Nie sprawdzone”; próbne wysłanie każdego formularza przez właściciela (reCAPTCHA).
4. **Druga notatka dla sesji apteki** (obiecana na polecenie właściciela): po uruchomieniu na kalmed.co.uk zostawić w projekcie apteki adres repozytorium, sposób instalacji, ustawienia dla sklepu i listę sprawdzeń przed wyłączeniem WP Mail SMTP Pro. Dla sklepu sprawdzić wersję PHP (wtyczka wymaga 8.1) i to, czy WooCommerce nie wysyła załączników ponad limit.
5. **Zasada „kto zmienia repozytorium”:** właściciel nie rozstrzygnął, czy po pierwszej wersji zostaje „tylko sesja we własnym repozytorium”, czy „sesja projektu, który jest otwarty” (`AI_CONTEXT.md`, punkt 1).
6. **KAL-Med Cache:** plan jest w `C:\Projects\kalmed.co.uk\handoff\SHARED-PLUGIN-PLAN.md` (pisany przed założeniem tego repozytorium; miejsce `scratch\kalmed-shared` z planu zastępuje `C:\Projects\kalmed-shared`).
