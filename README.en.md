# Modo DeepL

[Polska wersja](README.md)

**Modo DeepL** is a Modo CMS 3.x plugin that translates pages and posts through
the official **DeepL API**. Instead of overwriting documents, it creates new
**drafts** in the same translation group (`translation_group`). It supports
editor translation, a missing-language overview, a job queue and a tokenised
cron endpoint.

Repository: [ModoCMS-Plugins/plugin-modo-deepl](https://github.com/ModoCMS-Plugins/plugin-modo-deepl)

☕ Support: [ko-fi.com/multicolorplugins](https://ko-fi.com/multicolorplugins)

---

## 1. Requirements

- PHP **8.0+** with the **cURL** extension,
- Modo CMS **3.0+**,
- a DeepL account and API key (free keys end with `:fx`),
- SQLite — the plugin uses the `settings` table and creates its own
  `modo_deepl_jobs` table.

An API key is **not required to install**. Translation starts working after you
add a key in Settings.

---

## 2. Installation

1. Download the repository (**Code → Download ZIP**) or clone it.
2. Copy the **contents** into `plugins/modo-deepl/` inside your Modo CMS
   installation:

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

3. Open **Plugins → Plugins** in the admin and enable **Modo DeepL**.
4. Open **Plugins → Modo DeepL**.
5. In **Settings**, paste your API key and choose target languages.
6. Purge the page cache (Dashboard → Cache) if caching is enabled.

---

## 3. Features

- translates **title, content, `meta_title` and `meta_description`**,
- always creates a **draft** (`status = draft`),
- keeps the `translation_group`,
- slug generated with `Core\PageSlug::slugify()` and `Core\PageSlug::unique()`,
- copies `featured_image`, `page_type_id` and `sort_order`,
- assigns `parent_id` only when a parent translation exists in the target
  language; otherwise `parent_id = 0`,
- the author is the current user (for cron jobs — the user who queued the job),
- **never overwrites** an existing translation — it shows an error and an edit
  link instead,
- editor panel for pages/posts: current language, translation group, existing
  versions, missing languages and a **Translate to draft** button,
- **Translate** tab: groups with missing languages, single translation and bulk
  queue,
- **Jobs** tab: status, character count, errors, retry, reset of jobs marked as
  running and history cleanup,
- tokenised cron endpoint for queue processing,
- audit trail (`modo_deepl.translate`) and page-cache purge after creating a
  document,
- PL/EN interface, no CDN and no Composer dependencies.

---

## 4. Settings

| Setting | Meaning |
| --- | --- |
| `api_key` | DeepL key. The UI field is always empty; the key is never printed in HTML/JS. |
| `plan` | `free` or `pro` — informational; the endpoint is chosen from the `:fx` suffix. |
| `source_lang` | `auto` or a language code. With `auto`, DeepL detects the language. |
| `target_langs` | Comma-separated target language codes, e.g. `en,de`. The list comes from `Core\I18n::getAvailableLanguages()`. |
| `formality` | `default`, `more`, `less`, `prefer_more`, `prefer_less`. Sent only for DeepL-supported languages. |
| `glossary_id` | Optional DeepL glossary identifier. |
| `auto_translate_on_save` | `0/1`. Queues missing target languages after saving. |
| `max_chars` | Maximum characters per request (1000–100000, default 50000). |
| `timeout` | cURL request timeout (5–120 s, default 20 s). |

Settings live in the `settings` table with the `mdl_` prefix and are read with a
single `key GLOB 'mdl_*'` query. Writes use
`INSERT ... ON CONFLICT(key) DO UPDATE`.

---

## 5. Translating from the editor

1. Open a page or post in `page-edit.php`.
2. In the **Modo DeepL** panel choose a target language.
3. Click **Translate to draft**.

The button first saves the current document (the normal Modo CMS save), then
calls DeepL and creates a new draft. This means the current content is
translated, not an older database version. If a translation already exists in
the group, the plugin **does not overwrite** it — it shows a notice and an edit
link.

---

## 6. Queue and cron

The **Translate** tab lets you:

- translate one document with a single click,
- select multiple pages and queue every missing language.

The **Jobs** tab shows history and lets you process the queue with the
**Process queue** button. Alternatively use the endpoint:

```text
https://your-domain.example/?modo_deepl_cron=TOKEN
```

The token is generated during installation and shown in the **Jobs** tab. The
endpoint runs on the `plugins_loaded` hook, does not require an admin session and
processes up to 10 jobs per call. Example cron entry:

```cron
*/5 * * * * curl -fsS "https://your-domain.example/?modo_deepl_cron=TOKEN" >/dev/null
```

The token is secret — do not publish it. If it leaks, rotate `mdl_cron_token` in
the database or delete the setting and let the plugin generate a new one.

---

## 7. How the DeepL API is used

- Free key (`:fx`) → `https://api-free.deepl.com/v2/translate`.
- Other keys → `https://api.deepl.com/v2/translate`.
- Request fields: `auth_key`, `text[]`, `target_lang`, optional `source_lang`,
  `tag_handling=html`, `preserve_formatting=1`,
  `ignore_tags=script,style,code`, optional `formality` and `glossary_id`.
- Long documents are split at HTML block boundaries. A batch is limited to
  50 texts and `max_chars` characters.
- **429/5xx** responses are retried with backoff (up to 3 attempts).
- Errors are logged without the API key (`Core\Logger` or `error_log`).

---

## 8. Database

The plugin creates:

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

The schema version is stored in `settings` as `mdl_schema_version`.

---

## 9. Security

- Every admin action requires a **CSRF** token.
- Settings and the API key require `manage_settings`.
- Translation, queue and retry require `manage_pages`.
- The API key never reaches HTML or JavaScript; it is not written to logs or the
  audit trail. It is stored in the `settings` table in plain text — protect the
  SQLite database file and backups.
- Requests use cURL only, with SSL certificate verification.
- All output is escaped (`htmlspecialchars`, `ENT_QUOTES`, UTF-8).
- `Core\PageCache::purge()` is called after creating a page.

---

## 10. Limitations

- Only **new drafts** are created; existing translations are never overwritten.
- Only `title`, `content`, `meta_title` and `meta_description` are translated.
  Custom fields (`page_meta`), tags, categories and menus are not copied.
- `parent_id` is assigned only when a parent translation exists.
- Very long single HTML blocks may be split at token boundaries; quality depends
  on DeepL.
- `formality` is sent only for DeepL-supported languages; it is omitted
  elsewhere.
- The cron endpoint processes a limited number of jobs per call — call it more
  often for large queues.
- The plugin does not manage DeepL quota/billing; 456 means the character quota
  was exceeded.

---

## Credits

- **i18n DeepL Page Translation** — **Astrid Hanssen**, [repo](https://github.com/GetSimpleCMS-CE-plugins/plugin-i18n_DeepL_Page_Translation). Functional inspiration only; the Modo CMS implementation was written independently and does not copy the original code.

## 11. License

MIT © 2026 [multicolor-rgb](https://ko-fi.com/multicolorplugins)
