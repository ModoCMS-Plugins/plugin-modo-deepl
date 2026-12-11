# Changelog

## 1.0.0 – 2026-12-11

- First public release.
- DeepL API translation (free and pro endpoints, cURL only).
- New draft pages in the same `translation_group`; existing translations are never overwritten.
- Editor panel with target-language select and “Translate to draft”.
- Translate tab with missing-language overview and bulk queue.
- Jobs tab with status, character count, errors, retry, reset running and cleanup.
- Tokenised `?modo_deepl_cron=<token>` queue endpoint.
- Settings: API key (masked), plan, source language, target languages, formality, glossary, auto-queue, request limits and timeout.
- Audit log entry and page-cache purge after creating a translation.
- PL/EN interface, no CDN and no Composer dependencies.
