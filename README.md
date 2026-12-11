# Modo DeepL

[English version](README.en.md)

**Modo DeepL** to wtyczka do Modo CMS 3.x, która tłumaczy strony i wpisy przez
oficjalne **DeepL API**. Zamiast nadpisywać istniejące dokumenty, wtyczka tworzy
nowe **wersje robocze** w tej samej grupie tłumaczeń (`translation_group`).
Obsługuje tłumaczenie z edytora, listę brakujących języków, kolejkę zadań oraz
tokenizowany endpoint cron.

Repozytorium: [ModoCMS-Plugins/plugin-modo-deepl](https://github.com/ModoCMS-Plugins/plugin-modo-deepl)

☕ Wsparcie: [ko-fi.com/multicolorplugins](https://ko-fi.com/multicolorplugins)

---

## 1. Wymagania

- PHP **8.0+** z rozszerzeniem **cURL**,
- Modo CMS **3.0+**,
- konto DeepL i klucz API (darmowy klucz kończy się na `:fx`),
- SQLite — wtyczka korzysta z tabeli `settings` i tworzy własną tabelę
  `modo_deepl_jobs`.

Klucz API **nie jest wymagany do instalacji**. Tłumaczenie zacznie działać po
dodaniu klucza w ustawieniach.

---

## 2. Instalacja

1. Pobierz repozytorium (**Code → Download ZIP**) albo sklonuj je.
2. Skopiuj **zawartość** archiwum do katalogu `plugins/modo-deepl/` w instalacji
   Modo CMS:

   ```text
   plugins/
   └── modo-deepl/
       ├── modo-deepl.php
       ├── plugin.json
       ├── assets/
       │   ├── admin.css
       │   ├── admin.js
       │   └── lang/
       │       ├── pl.php
       │       └── en.php
       ├── README.md
       ├── README.en.md
       ├── CHANGELOG.md
       └── LICENSE
   ```

3. W panelu otwórz **Wtyczki → Wtyczki** i włącz **Modo DeepL**.
4. Otwórz **Wtyczki → Modo DeepL**.
5. W zakładce **Ustawienia** wklej klucz API i wybierz języki docelowe.
6. Wyczyść cache stron (Panel → Cache), jeśli jest włączony.

---

## 3. Funkcje

- tłumaczenie **tytułu, treści, `meta_title` i `meta_description`**,
- nowa strona zawsze jako **wersja robocza** (`status = draft`),
- zachowanie `translation_group` (tłumaczenie trafia do tej samej grupy),
- slug generowany przez `Core\PageSlug::slugify()` i `Core\PageSlug::unique()`,
- kopiowanie `featured_image`, `page_type_id` i `sort_order`,
- przypinanie `parent_id` tylko wtedy, gdy istnieje tłumaczenie rodzica w języku
  docelowym; w przeciwnym razie `parent_id = 0`,
- autor nowej wersji to aktualny użytkownik (w cronie — użytkownik, który
  dodał zadanie do kolejki),
- **nigdy nie nadpisuje** istniejącego tłumaczenia — pokazuje błąd i link do
  edycji,
- panel w edytorze strony/wpisu: bieżący język, grupa tłumaczeń, istniejące
  wersje, brakujące języki i przycisk **Przetłumacz do wersji roboczej**,
- zakładka **Tłumaczenia**: lista grup z brakującymi językami, tłumaczenie
  pojedyncze i kolejka zbiorcza,
- zakładka **Zadania**: status, liczba znaków, błędy, ponawianie, reset zadań
  oznaczonych jako uruchomione i czyszczenie historii,
- tokenizowany endpoint cron do przetwarzania kolejki,
- dziennik audytu (`modo_deepl.translate`), czyszczenie cache stron po utworzeniu
  dokumentu,
- interfejs PL/EN, zero CDN i zero Composera.

---

## 4. Ustawienia

| Ustawienie | Znaczenie |
| --- | --- |
| `api_key` | Klucz DeepL. W UI pole jest zawsze puste; klucz nigdy nie jest drukowany w HTML/JS. |
| `plan` | `free` lub `pro` — informacyjnie; endpoint wybiera się po sufiksie `:fx`. |
| `source_lang` | `auto` lub kod języka. Przy `auto` DeepL sam wykrywa język. |
| `target_langs` | Lista języków docelowych (kody rozdzielone przecinkami, np. `en,de`). Lista pochodzi z `Core\I18n::getAvailableLanguages()`. |
| `formality` | `default`, `more`, `less`, `prefer_more`, `prefer_less`. Wysyłane tylko dla języków obsługiwanych przez DeepL. |
| `glossary_id` | Opcjonalny identyfikator glosariusza DeepL. |
| `auto_translate_on_save` | `0/1`. Po zapisie dodaje do kolejki brakujące języki docelowe. |
| `max_chars` | Maksymalna liczba znaków w jednym żądaniu (1000–100000, domyślnie 50000). |
| `timeout` | Limit czasu żądania cURL (5–120 s, domyślnie 20 s). |

Ustawienia są przechowywane w tabeli `settings` z prefiksem `mdl_` i odczytywane
jednym zapytaniem `key GLOB 'mdl_*'`. Zapis używa
`INSERT ... ON CONFLICT(key) DO UPDATE`.

---

## 5. Tłumaczenie z edytora

1. Otwórz stronę lub wpis w `page-edit.php`.
2. W panelu **Modo DeepL** wybierz język docelowy.
3. Kliknij **Przetłumacz do wersji roboczej**.

Przycisk najpierw zapisuje bieżący dokument (standardowy zapis Modo CMS), a
następnie wywołuje DeepL i tworzy nową wersję roboczą. Dzięki temu tłumaczona
jest aktualna treść, a nie stara wersja z bazy. Jeśli w grupie istnieje już
tłumaczenie w wybranym języku, wtyczka **nie nadpisze** go — pokaże komunikat i
link do edycji.

---

## 6. Kolejka i cron

Zakładka **Tłumaczenia** pozwala:

- przetłumaczyć jeden dokument jednym kliknięciem,
- zaznaczyć wiele stron i dodać do kolejki wszystkie brakujące języki.

Zakładka **Zadania** pokazuje historię i pozwala przetworzyć kolejkę przyciskiem
**Przetwórz kolejkę**. Alternatywnie użyj endpointu:

```text
https://twoja-domena.pl/?modo_deepl_cron=TOKEN
```

Token jest generowany przy instalacji i widoczny w zakładce **Zadania**.
Endpoint działa na hooku `plugins_loaded`, nie wymaga sesji administratora i
przetwarza maksymalnie 10 zadań na wywołanie. Przykład crona:

```cron
*/5 * * * * curl -fsS "https://twoja-domena.pl/?modo_deepl_cron=TOKEN" >/dev/null
```

Token jest tajny — nie publikuj go. W razie wycieku wygeneruj nowy token w bazie
(`mdl_cron_token`) lub usuń stary wpis i pozwól wtyczce utworzyć nowy.

---

## 7. Jak działa DeepL API

- Darmowy klucz (`:fx`) → `https://api-free.deepl.com/v2/translate`.
- Pozostałe klucze → `https://api.deepl.com/v2/translate`.
- Żądanie zawiera: `auth_key`, `text[]`, `target_lang`, opcjonalnie
  `source_lang`, `tag_handling=html`, `preserve_formatting=1`,
  `ignore_tags=script,style,code`, opcjonalnie `formality` i `glossary_id`.
- Długie dokumenty są dzielone na granicach bloków HTML. Limit partii to
  50 tekstów i `max_chars` znaków.
- Odpowiedzi **429/5xx** są ponawiane z backoffem (maksymalnie 3 próby).
- Błędy są logowane bez klucza API (`Core\Logger` lub `error_log`).

---

## 8. Baza danych

Wtyczka tworzy tabelę:

```sql
CREATE TABLE modo_deepl_jobs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    source_page_id INTEGER NOT NULL,
    target_page_id INTEGER,
    source_lang TEXT NOT NULL DEFAULT '',
    target_lang TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'queued',
    chars INTEGER NOT NULL DEFAULT 0,
    error TEXT,
    created_by INTEGER,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    finished_at DATETIME
);
```

Wersja schematu jest zapisana w `settings` jako `mdl_schema_version`.

---

## 9. Bezpieczeństwo

- Wszystkie akcje administracyjne wymagają tokenu **CSRF**.
- Ustawienia i klucz API — uprawnienie `manage_settings`.
- Tłumaczenie, kolejka i ponawianie — uprawnienie `manage_pages`.
- Klucz API nigdy nie trafia do HTML ani JavaScript; nie jest też zapisywany w
  logach ani w dzienniku audytu. Jest przechowywany w tabeli `settings` w postaci
  jawnej — chroń plik bazy SQLite i kopie zapasowe.
- Żądania są wykonywane wyłącznie przez cURL z weryfikacją certyfikatu SSL.
- Wyjście jest escaped (`htmlspecialchars`, `ENT_QUOTES`, UTF-8).
- Po utworzeniu strony wywoływane jest `Core\PageCache::purge()`.

---

## 10. Ograniczenia

- Tworzone są wyłącznie **nowe wersje robocze**; istniejące tłumaczenia nie są
  nadpisywane.
- Tłumaczone są tylko `title`, `content`, `meta_title` i `meta_description`.
  Pola niestandardowe (`page_meta`), tagi, kategorie i menu nie są kopiowane.
- `parent_id` jest ustawiany tylko przy istniejącym tłumaczeniu rodzica.
- Bardzo długie pojedyncze bloki HTML mogą zostać podzielone na granicach
  tokenów; jakość zależy od DeepL.
- `formality` jest wysyłane tylko dla języków obsługiwanych przez DeepL; dla
  pozostałych jest pomijane.
- Endpoint cron przetwarza ograniczoną liczbę zadań na wywołanie — przy dużych
  kolejkach należy wywoływać go częściej.
- Wtyczka nie zarządza limitami/kwotami konta DeepL; 456 oznacza przekroczenie
  limitu znaków.

---

## Inspiracja

- **i18n DeepL Page Translation** — **Astrid Hanssen**, [repo](https://github.com/GetSimpleCMS-CE-plugins/plugin-i18n_DeepL_Page_Translation). Inspiracja funkcjonalna; implementacja dla Modo CMS została napisana od zera i nie kopiuje kodu oryginału.

## 11. Licencja

MIT © 2026 [multicolor-rgb](https://ko-fi.com/multicolorplugins)
