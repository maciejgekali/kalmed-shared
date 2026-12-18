# kalmed-shared

Wspólne wtyczki WordPress dla stron KAL-Med: [kalmed.co.uk](https://kalmed.co.uk) i sklepu Apteka KAL-Med. Repozytorium prywatne.

| Wtyczka | Katalog | Stan |
|---|---|---|
| KAL-Med Mail (poczta przez Microsoft 365) | `plugins/kalmed-mail/` | która wersja jest na której produkcji: [HANDOVER.md](HANDOVER.md), tabela na górze |
| KAL-Med Cache (czyszczenie cache stron serwera SiteGround) | `plugins/kalmed-cache/` | jak wyżej |
| KAL-Med Security (ochrona panelu: logowanie dwuetapowe, lista loginów, nagłówki) | `plugins/kalmed-security/` | jak wyżej; wymaga wtyczki „Two Factor” z wordpress.org, której tu nie ma |
| KAL-Med Languages (dwa języki strony bez WPML) | `plugins/kalmed-languages/` | **szkielet 0.1.0 do prób na kopii lokalnej sklepu; nie jest na żadnej produkcji i nie wolno jej tam włączać** |

Poza wtyczkami leży tu **monitor stron** (`monitor/`, od 2026-12-03): program Node.js, który w prawdziwej przeglądarce sprawdza z zewnątrz sklep (ścieżka zakupu), stronę przychodni (strony główne, cenniki, kontakt, styl) i, od 2026-12-15, aplikację EHR przychodni `kalmedpro.co.uk` (rezerwacja online, poczta aplikacji) i zgłasza awarię na Telegram. Działa na maszynie właściciela w OVHcloud. Opis: [monitor/README.md](monitor/README.md).

## Układ

```text
kalmed-shared/
  AI_CONTEXT.md     zasady dla sesji agenta, które zmieniają to repozytorium
  HANDOVER.md       stan: co jest gotowe, która wersja jest na której produkcji, co dalej
  docs/             instrukcje dla właściciela
  tools/            skrypty uruchamiane przez właściciela
  plugins/          każda wspólna wtyczka we własnym katalogu
  monitor/          monitor stron (nie jest wtyczką WordPress, nie idzie na serwer strony)
```

## Jak strona korzysta z wtyczki

Kod wtyczki istnieje na dysku raz, w tym katalogu. Projekt strony widzi go przez dowiązanie katalogu (PowerShell, jednorazowo w każdym projekcie):

```powershell
New-Item -ItemType Junction -Path "C:\Projects\kalmed.co.uk\wp-content\plugins\kalmed-mail" -Target "C:\Projects\kalmed-shared\plugins\kalmed-mail"
```

Repozytorium strony nie śledzi dowiązanej wtyczki; jej historia jest tylko tutaj. Na serwer wtyczka idzie przez FTP skryptem wdrożeniowym projektu strony, ze ścieżką `wp-content/plugins/kalmed-mail/…` (bez katalogu `tests/`). GitHub niczego na serwer nie wysyła.

Szczegóły i zasady: [AI_CONTEXT.md](AI_CONTEXT.md).
