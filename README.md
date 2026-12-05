# kalmed-shared

Wspólne wtyczki WordPress dla stron KAL-Med: [kalmed.co.uk](https://kalmed.co.uk) i sklepu Apteka KAL-Med. Repozytorium prywatne.

| Wtyczka | Katalog | Stan |
|---|---|---|
| KAL-Med Mail (poczta przez Microsoft 365) | `plugins/kalmed-mail/` | 0.1.0, działa na produkcji kalmed.co.uk od 2026-12-01; w sklepie jeszcze nie podpięta |
| KAL-Med Cache (czyszczenie cache stron serwera SiteGround) | `plugins/kalmed-cache/` | 1.0.0 z 2026-12-05, sprawdzona lokalnie w sklepie; na żadnej produkcji jeszcze nie ma |

Poza wtyczkami leży tu **monitor ścieżki zakupu sklepu** (`monitor/`, od 2026-12-03): mały program Node.js, który jako gość przechodzi drogę od produktu do strony zamówienia i zgłasza awarię na Telegram. Jeszcze nigdzie nie zainstalowany. Opis: [monitor/README.md](monitor/README.md).

## Układ

```text
kalmed-shared/
  AI_CONTEXT.md     zasady dla sesji agenta, które zmieniają to repozytorium
  HANDOVER.md       stan: co jest gotowe, która wersja jest na której produkcji, co dalej
  docs/             instrukcje dla właściciela
  tools/            skrypty uruchamiane przez właściciela
  plugins/          każda wspólna wtyczka we własnym katalogu
  monitor/          monitor ścieżki zakupu (nie jest wtyczką WordPress, nie idzie na serwer strony)
```

## Jak strona korzysta z wtyczki

Kod wtyczki istnieje na dysku raz, w tym katalogu. Projekt strony widzi go przez dowiązanie katalogu (PowerShell, jednorazowo w każdym projekcie):

```powershell
New-Item -ItemType Junction -Path "C:\Projects\kalmed.co.uk\wp-content\plugins\kalmed-mail" -Target "C:\Projects\kalmed-shared\plugins\kalmed-mail"
```

Repozytorium strony nie śledzi dowiązanej wtyczki; jej historia jest tylko tutaj. Na serwer wtyczka idzie przez FTP skryptem wdrożeniowym projektu strony, ze ścieżką `wp-content/plugins/kalmed-mail/…` (bez katalogu `tests/`). GitHub niczego na serwer nie wysyła.

Szczegóły i zasady: [AI_CONTEXT.md](AI_CONTEXT.md).
