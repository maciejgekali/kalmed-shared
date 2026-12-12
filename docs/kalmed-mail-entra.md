# KAL-Med Mail: rejestracja aplikacji w Microsoft Entra

Instrukcja dla właściciela. Robi się ją raz dla każdej strony (osobna aplikacja dla kalmed.co.uk, osobna dla sklepu), żeby każda strona miała własne hasło aplikacji i prawo wysyłania tylko ze swojej skrzynki.

Całość to dwie części: pięć kroków w przeglądarce i jedno polecenie w PowerShellu. Potrzebne jest konto administratora Microsoft 365.

Wartości dla kalmed.co.uk:

| Co | Wartość |
|---|---|
| Nazwa aplikacji | `KAL-Med Mail kalmed.co.uk` |
| Skrzynka nadawcza | `reception@kalmed.co.uk` |

Wartości dla sklepu (Apteka KAL-Med), gdy przyjdzie jego kolej: nazwa aplikacji `KAL-Med Mail apteka.kalmed.co.uk`, opis hasła `WordPress apteka.kalmed.co.uk`, skrzynka nadawcza `info@apteka.kalmed.co.uk`. W krokach niżej podstaw je w miejsce wartości kalmed.co.uk.

## Część A: przeglądarka (Microsoft Entra)

1. Otwórz <https://entra.microsoft.com/#view/Microsoft_AAD_RegisteredApps/ApplicationsListBlade> (lista „App registrations” / „Rejestracje aplikacji”) i kliknij **New registration**.
2. Wypełnij:
   - **Name:** `KAL-Med Mail kalmed.co.uk`
   - **Supported account types:** pierwsza opcja, „Accounts in this organizational directory only (Single tenant)”
   - **Redirect URI:** zostaw puste

   Kliknij **Register**.
3. Na stronie aplikacji (**Overview**) skopiuj do notatnika dwie wartości:
   - **Application (client) ID**
   - **Directory (tenant) ID**
4. W menu po lewej wybierz **Certificates & secrets** → zakładka **Client secrets** → **New client secret**.
   - **Description:** `WordPress kalmed.co.uk`
   - **Expires:** 24 months

   Kliknij **Add** i od razu skopiuj pole **Value** (nie „Secret ID”). Ta wartość jest hasłem aplikacji i pokazuje się tylko raz. Zapisz też datę z kolumny **Expires**.
5. Wróć do **Overview** i kliknij nazwę aplikacji przy napisie **Managed application in local directory**. Otworzy się strona „Enterprise application”. Skopiuj z niej **Object ID**.

   Uwaga: to inny numer niż „Object ID” na stronie z kroku 3. Potrzebny jest ten ze strony „Enterprise application”.

**Czego nie robić:** w zakładce **API permissions** nie dodawaj uprawnienia `Mail.Send`. Dodane tam pozwala wysyłać z każdej skrzynki w firmie. Prawo wysyłania tylko z jednej skrzynki nadaje część B.

Po części A masz cztery wartości: client ID, tenant ID, hasło aplikacji (Value) z datą ważności oraz Object ID aplikacji „Enterprise”.

## Część B: PowerShell (Exchange Online)

Skrypt `tools\authorize-mailbox.ps1` pozwala aplikacji wysyłać pocztę tylko ze wskazanej skrzynki. Sam doinstaluje moduł Exchange Online, otworzy okno logowania do Microsoft 365 i na końcu pokaże wynik sprawdzenia.

Otwórz **Windows PowerShell** (menu Start → wpisz „PowerShell”) i wklej jedno polecenie, podmieniając dwa numery:

```powershell
powershell -ExecutionPolicy Bypass -File C:\Projects\kalmed-shared\tools\authorize-mailbox.ps1 -AppId TU_CLIENT_ID -ObjectId TU_OBJECT_ID_ENTERPRISE -Mailbox reception@kalmed.co.uk -Label "KAL-Med Mail kalmed.co.uk" -OtherMailbox rejestracja@kalmed.co.uk
```

Dla sklepu to samo polecenie z jego wartościami: `-Mailbox info@apteka.kalmed.co.uk -Label "KAL-Med Mail apteka.kalmed.co.uk"` oraz `-OtherMailbox` z dowolną inną skrzynką firmy (np. `reception@kalmed.co.uk`), żeby zobaczyć, że dla niej wynik to `False`.

Oczekiwany koniec wyniku:

- dla skrzynki nadawczej (`reception@kalmed.co.uk`) wiersz `Application Mail.Send` z `InScope` = `True`,
- dla drugiej skrzynki (`rejestracja@kalmed.co.uk`) `InScope` = `False`.

Jeśli skrypt zatrzyma się z komunikatem, skopiuj go agentowi w całości. Skrypt można uruchomić ponownie: to, co już istnieje, pomija.

**Druga skrzynka dla tej samej aplikacji** (np. newsletter kalmed.co.uk z `rejestracja@kalmed.co.uk`): to samo polecenie z drugą skrzynką w `-Mailbox` i **nową nazwą** w `-Label` (nazwa zakresu musi być inna niż przy pierwszej skrzynce). Wynik sprawdzenia ma wtedy dwa wiersze – po jednym na zakres – i skrzynka jest dozwolona, gdy `InScope` = `True` stoi w wierszu jej zakresu. Gdy podany Object ID nie jest tym, pod którym Exchange zna aplikację (łatwo skopiować numer ze strony „App registration” zamiast „Enterprise application”), skrypt od 2026-12-12 sam znajduje aplikację po client ID, wypisuje oba numery i używa właściwego.

Zmiana uprawnień zaczyna działać po 30 minutach do 2 godzin (tak podaje Microsoft). Na kalmed.co.uk wiadomość próbna przeszła niedługo po zakończeniu skryptu.

**Jak to przebiegło na kalmed.co.uk (2026-12-01):** organizacja nie miała włączonego dostosowywania Exchange (`Enable-OrganizationCustomization`), więc skrypt trzeba było raz uruchomić z dodatkowym przełącznikiem `-EnableCustomization`, a potem odczekać około dwóch godzin, zanim Exchange pozwolił utworzyć zakres (w tym czasie skrypt pisał „POCZEKAJ” i niczego nie zmieniał). Dostosowywanie jest ustawieniem całej organizacji i jest już włączone, więc przy sklepie ten krok i to czekanie nie będą potrzebne.

## Część C: wpisanie danych w WordPressie

Hasła aplikacji nie wklejaj do rozmowy z agentem ani do żadnego pliku w repozytorium. Wpisujesz je sam w panelu WordPressa:

1. Panel → **KAL-Med → Poczta** (na stronie bez menu KAL-Med: **Ustawienia → KAL-Med Mail**).
2. Wklej tenant ID, client ID, hasło aplikacji, datę ważności hasła i adres skrzynki nadawczej.
3. Zapisz, zostawiając „Wysyłaj pocztę przez Microsoft 365” **niezaznaczone**.
4. Wyślij wiadomość próbną z tego samego ekranu (działa także przy wyłączonej wysyłce). Gdy Microsoft odmówi, uprawnienia z części B jeszcze się nie rozeszły: spróbuj ponownie za 30 minut.
5. Dopiero gdy wiadomość próbna dojdzie: zaznacz „Wysyłaj pocztę przez Microsoft 365” i zapisz. Wtyczka nie ma drogi zapasowej, więc zaznaczenie wysyłki przed działającymi uprawnieniami zatrzymuje całą pocztę strony.

Hasło jest zapisywane w bazie w postaci zaszyfrowanej kluczem z `wp-config.php` danej strony, a ustawienia są przypisane do adresu strony. Kopia bazy przeniesiona na inny komputer (np. import na localhost) nie wysyła więc poczty przez Microsoft 365.

## DKIM: podpis poczty domeny (raz na domenę)

DKIM to podpis, którym Microsoft 365 oznacza pocztę wychodzącą z domeny. Nie jest częścią wtyczki, ale domena `kalmed.co.uk` ma politykę DMARC `p=reject` (poddomeny ją dziedziczą), więc bez DKIM wiadomość przechodzi weryfikację tylko przez SPF, a SPF zawodzi, gdy odbiorca przekierowuje pocztę dalej. Każda domena i poddomena wysyłająca pocztę potrzebuje własnej konfiguracji.

**`kalmed.co.uk`: zrobione 2026-12-01.** Wiadomość z `reception@kalmed.co.uk` na adres Gmail pokazała SPF PASS, DKIM PASS z domeną `kalmed.co.uk` i DMARC PASS (relacja właściciela).

**`apteka.kalmed.co.uk`: do zrobienia** przed przełączeniem poczty sklepu. Kroki (tak przebiegły dla `kalmed.co.uk`):

1. Otwórz <https://security.microsoft.com/authentication?viewid=DKIM> i w wierszu domeny przesuń przełącznik na „Enabled”.
2. Pojawi się błąd „CNAME record does not exist for this config”. To oczekiwane: w jego treści są dwa rekordy („Host Name” i „Points to address or value”). Skopiuj je. Wartości są inne dla każdej domeny, nie przepisuj ich z przykładu niżej.
3. W Cloudflare (DNS domeny `kalmed.co.uk`; tam są też rekordy poddomen) dodaj oba rekordy: typ `CNAME`, „Proxy status” ustawiony na **DNS only** (szara chmurka), TTL „Auto”. W polu „Name” wpisz nazwę bez `.kalmed.co.uk` na końcu; dla poddomeny sklepu będzie to według wzoru `selector1._domainkey.apteka` i `selector2._domainkey.apteka` (nazwę potwierdź z komunikatem Microsoftu).
4. Poproś agenta o sprawdzenie rekordów z zewnątrz, potem ponownie przesuń przełącznik na „Enabled”. Gdy błąd wróci, odczekaj kwadrans; na `kalmed.co.uk` włączenie przeszło kilka minut po dodaniu rekordów.
5. Gotowe, gdy status pokazuje „Signing DKIM signatures for this domain”.
6. Sprawdzenie: wyślij wiadomość z tej domeny na adres Gmail, otwórz „Pokaż oryginał” i odczytaj trzy wiersze: SPF, DKIM (ma być PASS z właściwą domeną), DMARC.

Rekordy `kalmed.co.uk` w Cloudflare (dla porównania wyglądu):

| Name | Target |
|---|---|
| `selector1._domainkey` | `selector1-kalmed-co-uk._domainkey.kalmedconsulting.p-v1.dkim.mail.microsoft` |
| `selector2._domainkey` | `selector2-kalmed-co-uk._domainkey.kalmedconsulting.p-v1.dkim.mail.microsoft` |

Rekordów `brevo1._domainkey` i `brevo2._domainkey` w Cloudflare nie ruszaj: to DKIM innej usługi wysyłkowej (Brevo).

## Za dwa lata: nowe hasło aplikacji

Hasło aplikacji wygasa najpóźniej po 24 miesiącach. Wtyczka przypomina o tym w panelu na 30 dni przed datą, którą wpisałeś. Wtedy: krok 4 z części A (nowe hasło) i wklejenie go w panelu. Części B nie trzeba powtarzać.

## Jak to cofnąć

- Wyłączenie wysyłki: odznacz „Wysyłaj pocztę przez Microsoft 365” w panelu. Poczta wraca na dotychczasową drogę.
- Odebranie dostępu: w Entra usuń hasło aplikacji albo całą aplikację. Usunięcie aplikacji usuwa też jej przypisanie w Exchange.

## Skąd te kroki

- Ograniczenie aplikacji do jednej skrzynki: [Role Based Access Control for Applications in Exchange Online](https://learn.microsoft.com/en-us/exchange/permissions-exo/application-rbac) (Microsoft podaje, że ten mechanizm zastępuje Application Access Policies oraz że uprawnienia nadane w Entra i w Exchange się sumują, stąd zakaz dodawania `Mail.Send` w Entra).
- Wysyłka: [user: sendMail](https://learn.microsoft.com/en-us/graph/api/user-sendmail?view=graph-rest-1.0).
- Logowanie aplikacji: [OAuth 2.0 client credentials flow](https://learn.microsoft.com/en-us/entra/identity-platform/v2-oauth2-client-creds-grant-flow).
