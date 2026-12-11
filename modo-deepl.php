<?php
/**
 * Plugin Name: Modo DeepL
 * Description: Tłumaczenia stron i wpisów przez DeepL API — nowe wersje robocze, kolejka zadań i bezpieczne zarządzanie kluczem.
 * Version: 1.0.0
 * Author: multicolor-rgb
 * Author URI: https://ko-fi.com/multicolorplugins
 * Plugin URI: https://github.com/ModoCMS-Plugins/plugin-modo-deepl
 * Text Domain: modo-deepl
 * Credits: i18n DeepL Page Translation by Astrid Hanssen (functional inspiration).
 *
 * @package ModoDeepL
 */
declare(strict_types=1);

// Modo 3.2 checks for a global "Hooks" class before firing admin-edit-form.
// Alias Core\Hooks so the editor panel works without patching the core.
if (!class_exists('Hooks') && class_exists('\Core\Hooks')) {
    class_alias('\Core\Hooks', 'Hooks');
}

if (!class_exists('ModoDeepL')) {
    final class ModoDeepL
    {
        public const ID             = 'modo-deepl';
        public const VERSION        = '1.0.0';
        public const PREFIX         = 'mdl_';
        public const SCHEMA_VERSION = '1';
        public const JOBS_TABLE     = 'modo_deepl_jobs';
        public const REPO_URL       = 'https://github.com/ModoCMS-Plugins/plugin-modo-deepl';
        public const DONATE_URL     = 'https://ko-fi.com/multicolorplugins';

        private static bool $booted = false;

        /** @var array<string,string>|null */
        private static ?array $settingsCache = null;

        /** @var array<string,string>|null */
        private static ?array $dictionary = null;

        private static string $language = 'pl';

        public static function init(): void
        {
            if (self::$booted) {
                return;
            }
            self::$booted = true;

            self::loadLanguage();

            // Frontend requests only need the database for the tokenised queue
            // endpoint. The admin area always prepares the schema and settings.
            $needsData = (defined('IN_ADMIN') && IN_ADMIN === true) || isset($_GET['modo_deepl_cron']);
            if ($needsData) {
                ModoDeepL_Repo::ensureTables();
                self::ensureDefaults();
            }

            self::register();

            if (defined('IN_ADMIN') && IN_ADMIN === true) {
                ModoDeepL_Admin::init();
            }

            if (class_exists('\Core\Hooks')) {
                \Core\Hooks::addAction('plugins_loaded', [self::class, 'onPluginsLoaded']);
            }
        }

        private static function register(): void
        {
            if (function_exists('register_plugin')) {
                register_plugin(
                    self::ID,
                    self::t('plugin_name'),
                    self::VERSION,
                    'multicolor-rgb',
                    self::DONATE_URL,
                    self::t('plugin_desc'),
                    'settings',
                    'ModoDeepL::renderAdmin'
                );
            }

            if (defined('IN_ADMIN') && IN_ADMIN === true
                && function_exists('createSideMenu')
                && class_exists('\Core\Auth')
                && \Core\Auth::can('manage_settings')) {
                createSideMenu(
                    self::ID,
                    self::t('menu'),
                    self::ID,
                    '<svg class="nav-icon" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M3 5h12M9 3v2m1.048 9.5A18.022 18.022 0 016.412 15c-1.89 0-3.391-.504-4.412-1.5m11 3.5l.5-1m-4.5 4l.5-1m4 1l-.5-1m-3.5-4h7M15 3l3 9 3-9"/></svg>'
                );
            }
        }

        /** Entry point registered through register_plugin(). */
        public static function renderAdmin(): void
        {
            ModoDeepL_Admin::render();
        }

        // ---------------------------------------------------------------------
        // Settings (single cached query for all mdl_* keys)
        // ---------------------------------------------------------------------

        /** @return array<string,string> */
        private static function defaultSettings(): array
        {
            return [
                'api_key'                => '',
                'plan'                   => 'free',
                'source_lang'            => 'auto',
                'target_langs'           => implode(',', self::defaultTargetLanguages()),
                'formality'              => 'default',
                'glossary_id'            => '',
                'auto_translate_on_save' => '0',
                'max_chars'              => '50000',
                'timeout'                => '20',
                'schema_version'         => '',
                'cron_token'             => '',
            ];
        }

        /** @return array<string,string> */
        public static function settings(): array
        {
            if (self::$settingsCache !== null) {
                return self::$settingsCache;
            }

            $settings = self::defaultSettings();
            try {
                $db = \Core\Database::getConnection();
                $rows = $db->query("SELECT key, value FROM settings WHERE key GLOB 'mdl_*'")->fetchAll() ?: [];
                foreach ($rows as $row) {
                    $key = (string)($row['key'] ?? '');
                    if (str_starts_with($key, self::PREFIX)) {
                        $name = substr($key, strlen(self::PREFIX));
                        if ($name !== '') {
                            $settings[$name] = (string)($row['value'] ?? '');
                        }
                    }
                }
            } catch (\Throwable $e) {
                self::log('Settings read failed', ['exception' => $e->getMessage()]);
            }

            self::$settingsCache = $settings;
            return $settings;
        }

        public static function clearSettingsCache(): void
        {
            self::$settingsCache = null;
        }

        public static function opt(string $key, ?string $default = null): string
        {
            $settings = self::settings();
            if (array_key_exists($key, $settings)) {
                return (string)$settings[$key];
            }
            return (string)($default ?? self::defaultSettings()[$key] ?? '');
        }

        public static function bool(string $key, ?bool $default = null): bool
        {
            $fallback = $default !== null ? ($default ? '1' : '0') : (self::defaultSettings()[$key] ?? '0');
            return self::opt($key, $fallback) === '1';
        }

        public static function int(string $key, ?int $default = null): int
        {
            $fallback = $default !== null ? (string)$default : (self::defaultSettings()[$key] ?? '0');
            return (int)self::opt($key, $fallback);
        }

        public static function setOption(string $key, string $value): void
        {
            try {
                $db = \Core\Database::getConnection();
                $stmt = $db->prepare("
                    INSERT INTO settings (key, value) VALUES (:key, :value)
                    ON CONFLICT(key) DO UPDATE SET value = :value2
                ");
                $stmt->execute([
                    ':key'    => self::PREFIX . $key,
                    ':value'  => $value,
                    ':value2' => $value,
                ]);
                if (self::$settingsCache !== null) {
                    self::$settingsCache[$key] = $value;
                }
            } catch (\Throwable $e) {
                self::log('Settings write failed', ['key' => $key, 'exception' => $e->getMessage()]);
            }
        }

        private static function ensureDefaults(): void
        {
            $needsSchema = self::opt('schema_version') !== self::SCHEMA_VERSION;
            $needsToken  = self::opt('cron_token') === '';
            if (!$needsSchema && !$needsToken) {
                return;
            }

            try {
                $db = \Core\Database::getConnection();
                $defaults = self::defaultSettings();
                $existingToken = self::opt('cron_token');
                $defaults['cron_token'] = $existingToken !== '' ? $existingToken : self::generateToken();

                $insert = $db->prepare("
                    INSERT INTO settings (key, value) VALUES (:key, :value)
                    ON CONFLICT(key) DO NOTHING
                ");
                foreach ($defaults as $key => $value) {
                    if ($key === 'schema_version') {
                        continue;
                    }
                    $insert->execute([
                        ':key'   => self::PREFIX . $key,
                        ':value' => $value,
                    ]);
                }

                // The cron token must never be rotated by a schema upgrade, but an
                // explicitly empty value is repaired so the endpoint can work.
                if ($existingToken === '') {
                    $db->prepare("UPDATE settings SET value = :value WHERE key = :key")
                        ->execute([
                            ':value' => $defaults['cron_token'],
                            ':key'   => self::PREFIX . 'cron_token',
                        ]);
                }

                $insert->execute([
                    ':key'   => self::PREFIX . 'schema_version',
                    ':value' => self::SCHEMA_VERSION,
                ]);
                $db->prepare("UPDATE settings SET value = :value WHERE key = :key")
                    ->execute([
                        ':value' => self::SCHEMA_VERSION,
                        ':key'   => self::PREFIX . 'schema_version',
                    ]);

                self::clearSettingsCache();
            } catch (\Throwable $e) {
                self::log('Settings seeding failed', ['exception' => $e->getMessage()]);
            }
        }

        private static function generateToken(): string
        {
            try {
                return bin2hex(random_bytes(24));
            } catch (\Throwable $e) {
                return hash('sha256', microtime(true) . '|' . mt_rand() . '|' . self::ID);
            }
        }

        public static function cronToken(): string
        {
            return self::opt('cron_token');
        }

        public static function cronUrl(): string
        {
            return self::absoluteUrl('?' . http_build_query(['modo_deepl_cron' => self::cronToken()]));
        }

        // ---------------------------------------------------------------------
        // Languages
        // ---------------------------------------------------------------------

        /** @return array<string,string> */
        public static function availableLanguages(): array
        {
            if (class_exists('\Core\I18n')) {
                $languages = \Core\I18n::getAvailableLanguages();
                if (is_array($languages) && $languages !== []) {
                    return $languages;
                }
            }
            return ['en' => 'English', 'pl' => 'Polski'];
        }

        /** @return string[] */
        private static function defaultTargetLanguages(): array
        {
            // All configured site languages are valid targets by default. The
            // source language itself is skipped automatically when translating.
            return array_keys(self::availableLanguages());
        }

        /** @return string[] */
        public static function targetLanguages(): array
        {
            $raw = self::opt('target_langs');
            if ($raw === '') {
                return [];
            }

            $available = self::availableLanguages();
            $out = [];
            foreach (explode(',', $raw) as $code) {
                $code = trim((string)$code);
                if ($code !== '' && isset($available[$code]) && !in_array($code, $out, true)) {
                    $out[] = $code;
                }
            }
            return $out;
        }

        public static function languageName(string $code): string
        {
            $available = self::availableLanguages();
            return (string)($available[$code] ?? strtoupper($code));
        }

        public static function isAvailableLanguage(string $code): bool
        {
            return array_key_exists($code, self::availableLanguages());
        }

        // ---------------------------------------------------------------------
        // Job queue
        // ---------------------------------------------------------------------

        /**
         * Adds a missing translation to the queue.
         *
         * @return array{ok:bool,status:string,job_id:int,existing_id:int}
         */
        public static function queueJob(int $sourcePageId, string $targetLang, int $createdBy = 0): array
        {
            $page = ModoDeepL_Repo::findPage($sourcePageId);
            if (!$page) {
                return ['ok' => false, 'status' => 'not_found', 'job_id' => 0, 'existing_id' => 0];
            }

            $sourceLang = (string)($page['lang'] ?? '');
            if ($targetLang === '' || !self::isAvailableLanguage($targetLang)
                || !in_array($targetLang, self::targetLanguages(), true)
                || $targetLang === $sourceLang) {
                return ['ok' => false, 'status' => 'invalid_target', 'job_id' => 0, 'existing_id' => 0];
            }

            $group = (string)($page['translation_group'] ?? '');
            $existing = ModoDeepL_Repo::findTranslation($group, $targetLang);
            if ($existing) {
                return ['ok' => false, 'status' => 'exists', 'job_id' => 0, 'existing_id' => (int)$existing['id']];
            }

            if (self::opt('api_key') === '') {
                return ['ok' => false, 'status' => 'no_key', 'job_id' => 0, 'existing_id' => 0];
            }

            if (ModoDeepL_Repo::pendingJobExists($sourcePageId, $targetLang)) {
                return ['ok' => false, 'status' => 'pending', 'job_id' => 0, 'existing_id' => 0];
            }

            $jobId = ModoDeepL_Repo::createJob($sourcePageId, $targetLang, $sourceLang, 'queued', $createdBy);
            if ($jobId <= 0) {
                return ['ok' => false, 'status' => 'db_error', 'job_id' => 0, 'existing_id' => 0];
            }

            if (class_exists('\Core\Audit')) {
                \Core\Audit::log('modo_deepl.queue', 'page:' . $sourcePageId, [
                    'target_lang' => $targetLang,
                    'job_id'      => $jobId,
                ]);
            }

            return ['ok' => true, 'status' => 'queued', 'job_id' => $jobId, 'existing_id' => 0];
        }

        /**
         * Runs queued jobs. Returns processed/done/error counters.
         *
         * @return array{processed:int,done:int,error:int}
         */
        public static function processQueue(int $limit = 5): array
        {
            $limit = max(1, min(50, $limit));
            $result = ['processed' => 0, 'done' => 0, 'error' => 0];

            if (!ModoDeepL_Client::configured()) {
                return $result;
            }

            @set_time_limit(300);

            $jobs = ModoDeepL_Repo::queuedJobs($limit);

            foreach ($jobs as $job) {
                $jobId = (int)($job['id'] ?? 0);
                if ($jobId <= 0 || !ModoDeepL_Repo::claimJob($jobId)) {
                    continue;
                }
                $result['processed']++;

                $fresh = ModoDeepL_Repo::findJob($jobId);
                if (!$fresh) {
                    ModoDeepL_Repo::finishJob($jobId, false, 0, 0, self::t('err_unexpected'));
                    $result['error']++;
                    continue;
                }

                try {
                    $translation = self::translatePage(
                        (int)$fresh['source_page_id'],
                        (string)$fresh['target_lang'],
                        (int)($fresh['created_by'] ?? 0)
                    );
                } catch (\Throwable $e) {
                    $translation = [
                        'ok'      => false,
                        'error'   => self::t('err_unexpected'),
                        'page_id' => 0,
                        'chars'   => 0,
                        'existing_id' => 0,
                    ];
                    self::log('Queue job crashed', ['job_id' => $jobId, 'exception' => $e->getMessage()]);
                }

                self::finishJob($jobId, $translation);
                if (!empty($translation['ok'])) {
                    $result['done']++;
                } else {
                    $result['error']++;
                }
            }

            return $result;
        }

        /** @param array{ok:bool,error?:string,page_id?:int,chars?:int,existing_id?:int} $translation */
        public static function finishJob(int $jobId, array $translation): void
        {
            $ok = !empty($translation['ok']);
            $targetId = (int)($translation['page_id'] ?? 0);
            $chars = max(0, (int)($translation['chars'] ?? 0));
            $error = $ok ? '' : (string)($translation['error'] ?? self::t('err_unexpected'));
            ModoDeepL_Repo::finishJob($jobId, $ok, $targetId, $chars, $error);
        }

        // ---------------------------------------------------------------------
        // Translation
        // ---------------------------------------------------------------------

        /**
         * Translates one page and creates a new draft in the target language.
         *
         * @return array{ok:bool,error:string,page_id:int,chars:int,existing_id:int}
         */
        public static function translatePage(int $sourcePageId, string $targetLang, int $authorId = 0): array
        {
            $source = ModoDeepL_Repo::findPage($sourcePageId);
            if (!$source) {
                return ['ok' => false, 'error' => self::t('err_source_missing'), 'page_id' => 0, 'chars' => 0, 'existing_id' => 0];
            }

            $sourceLang = (string)($source['lang'] ?? '');
            if ($targetLang === '' || !self::isAvailableLanguage($targetLang)
                || !in_array($targetLang, self::targetLanguages(), true)) {
                return ['ok' => false, 'error' => self::t('err_target_invalid'), 'page_id' => 0, 'chars' => 0, 'existing_id' => 0];
            }
            if ($targetLang === $sourceLang) {
                return ['ok' => false, 'error' => self::t('err_same_language'), 'page_id' => 0, 'chars' => 0, 'existing_id' => 0];
            }

            $group = (string)($source['translation_group'] ?? '');
            $existing = ModoDeepL_Repo::findTranslation($group, $targetLang);
            if ($existing) {
                return [
                    'ok'          => false,
                    'error'       => self::t('err_existing'),
                    'page_id'     => 0,
                    'chars'       => 0,
                    'existing_id' => (int)$existing['id'],
                ];
            }

            $fields = [
                'title'            => (string)($source['title'] ?? ''),
                'content'          => (string)($source['content'] ?? ''),
                'meta_title'       => (string)($source['meta_title'] ?? ''),
                'meta_description' => (string)($source['meta_description'] ?? ''),
            ];

            $sourceSetting = self::opt('source_lang', 'auto');
            $apiSource = ($sourceSetting === '' || $sourceSetting === 'auto') ? null : $sourceSetting;

            $translated = ModoDeepL_Client::translateFields($fields, $targetLang, $apiSource);
            if (empty($translated['ok'])) {
                $error = (string)($translated['error'] ?? self::t('err_unexpected'));
                self::log('DeepL translation failed', [
                    'source_page_id' => $sourcePageId,
                    'target_lang'    => $targetLang,
                    'error'          => $error,
                ]);
                return ['ok' => false, 'error' => $error, 'page_id' => 0, 'chars' => (int)($translated['chars'] ?? 0), 'existing_id' => 0];
            }

            $translatedFields = is_array($translated['fields'] ?? null) ? $translated['fields'] : [];
            $title = trim((string)($translatedFields['title'] ?? ''));
            if ($title === '') {
                $title = (string)($source['title'] ?? '');
            }
            $content = (string)($translatedFields['content'] ?? '');
            $metaTitle = trim((string)($translatedFields['meta_title'] ?? ''));
            $metaDescription = trim((string)($translatedFields['meta_description'] ?? ''));

            // The API call may take a while; re-check the group before inserting.
            $existingAfter = ModoDeepL_Repo::findTranslation($group, $targetLang);
            if ($existingAfter) {
                return [
                    'ok'          => false,
                    'error'       => self::t('err_existing'),
                    'page_id'     => 0,
                    'chars'       => (int)($translated['chars'] ?? 0),
                    'existing_id' => (int)$existingAfter['id'],
                ];
            }

            $slugBase = self::slugify($title !== '' ? $title : (string)($source['slug'] ?? ''));
            try {
                $slug = class_exists('\Core\PageSlug')
                    ? \Core\PageSlug::unique($slugBase, $targetLang)
                    : self::uniqueSlugFallback($slugBase, $targetLang);
                $parentId = ModoDeepL_Repo::parentTranslation((int)($source['parent_id'] ?? 0), $targetLang);
            } catch (\Throwable $e) {
                self::log('Slug or parent lookup failed', [
                    'source_page_id' => $sourcePageId,
                    'target_lang'    => $targetLang,
                    'exception'      => $e->getMessage(),
                ]);
                return ['ok' => false, 'error' => self::t('err_db'), 'page_id' => 0, 'chars' => (int)($translated['chars'] ?? 0), 'existing_id' => 0];
            }

            if ($authorId <= 0 && class_exists('\Core\Auth')) {
                $authorId = (int)\Core\Auth::id();
            }
            if ($authorId <= 0) {
                $authorId = (int)($source['author_id'] ?? 0);
            }

            $pageTypeId = (int)($source['page_type_id'] ?? 0);

            try {
                $newId = ModoDeepL_Repo::createPage([
                    'parent_id'         => $parentId,
                    'slug'              => $slug,
                    'title'             => $title,
                    'content'           => $content,
                    'type'              => (string)($source['type'] ?? 'page'),
                    'page_type_id'      => $pageTypeId > 0 ? $pageTypeId : null,
                    'status'            => 'draft',
                    'lang'              => $targetLang,
                    'translation_group' => $group !== '' ? $group : bin2hex(random_bytes(8)),
                    'sort_order'        => (int)($source['sort_order'] ?? 0),
                    'featured_image'    => (string)($source['featured_image'] ?? ''),
                    'meta_title'        => $metaTitle !== '' ? $metaTitle : null,
                    'meta_description'  => $metaDescription !== '' ? $metaDescription : null,
                    'author_id'         => $authorId > 0 ? $authorId : null,
                    'published_at'      => null,
                ]);
            } catch (\Throwable $e) {
                self::log('Draft page creation failed', [
                    'source_page_id' => $sourcePageId,
                    'target_lang'    => $targetLang,
                    'exception'      => $e->getMessage(),
                ]);
                return ['ok' => false, 'error' => self::t('err_db'), 'page_id' => 0, 'chars' => (int)($translated['chars'] ?? 0), 'existing_id' => 0];
            }

            $chars = (int)($translated['chars'] ?? 0);

            if (class_exists('\Core\Audit')) {
                \Core\Audit::log('modo_deepl.translate', 'page:' . $newId, [
                    'source_page_id' => $sourcePageId,
                    'target_lang'    => $targetLang,
                    'chars'          => $chars,
                ]);
            }

            self::purgeCache();

            return ['ok' => true, 'error' => '', 'page_id' => $newId, 'chars' => $chars, 'existing_id' => 0];
        }

        private static function slugify(string $value): string
        {
            if (class_exists('\Core\PageSlug')) {
                return \Core\PageSlug::slugify($value);
            }

            $value = function_exists('iconv') ? (string)@iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value) : $value;
            $value = strtolower((string)$value);
            $value = (string)preg_replace('/[^a-z0-9]+/', '-', $value);
            $value = trim($value, '-');
            return $value !== '' ? $value : 'page';
        }

        private static function uniqueSlugFallback(string $slug, string $lang): string
        {
            try {
                $db = \Core\Database::getConnection();
                $base = $slug !== '' ? $slug : 'page';
                $candidate = $base;
                $i = 1;
                while (true) {
                    $stmt = $db->prepare("SELECT 1 FROM pages WHERE slug = :slug AND lang = :lang LIMIT 1");
                    $stmt->execute([':slug' => $candidate, ':lang' => $lang]);
                    if ($stmt->fetchColumn() === false) {
                        return $candidate;
                    }
                    $candidate = $base . '-' . $i;
                    $i++;
                }
            } catch (\Throwable $e) {
                return $slug;
            }
        }

        // ---------------------------------------------------------------------
        // Public endpoint & helpers
        // ---------------------------------------------------------------------

        /** Tokenised queue endpoint: ?modo_deepl_cron=<token> */
        public static function onPluginsLoaded(): void
        {
            self::handleCron();
        }

        private static function handleCron(): void
        {
            if (!isset($_GET['modo_deepl_cron'])) {
                return;
            }

            $token = is_string($_GET['modo_deepl_cron']) ? $_GET['modo_deepl_cron'] : '';
            $expected = self::cronToken();

            if ($token === '' || $expected === '' || !hash_equals($expected, $token)) {
                http_response_code(403);
                header('Content-Type: text/plain; charset=utf-8');
                echo 'Forbidden';
                exit;
            }

            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }

            @set_time_limit(300);
            $result = self::processQueue(10);

            header('Content-Type: text/plain; charset=utf-8');
            header('Cache-Control: no-store, max-age=0');
            echo 'Modo DeepL queue: processed=' . (int)$result['processed']
                . ' done=' . (int)$result['done']
                . ' error=' . (int)$result['error'] . PHP_EOL;
            exit;
        }

        public static function purgeCache(): void
        {
            if (class_exists('\Core\PageCache')) {
                try {
                    \Core\PageCache::purge();
                } catch (\Throwable $e) {
                    // Cache purging is best effort.
                }
            }
        }

        public static function log(string $message, array $context = []): void
        {
            $safe = [];
            foreach ($context as $key => $value) {
                if ($key === 'api_key' || $key === 'auth_key') {
                    continue;
                }
                $safe[$key] = is_scalar($value) ? (string)$value : $value;
            }

            if (class_exists('\Core\Logger')) {
                \Core\Logger::error('Modo DeepL: ' . $message, $safe);
                return;
            }

            @error_log('[ModoDeepL] ' . $message . ' ' . json_encode($safe, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }

        // ---------------------------------------------------------------------
        // URL helpers (follow Modo CMS plugin conventions)
        // ---------------------------------------------------------------------

        public static function assetUrl(string $file): string
        {
            $base = class_exists('\Core\Router') ? rtrim(\Core\Router::getBaseSubdirectory(), '/') : '';
            return $base . '/plugins/' . self::ID . '/assets/' . ltrim($file, '/')
                . '?v=' . rawurlencode(self::VERSION);
        }

        public static function adminUrl(string $path = ''): string
        {
            $base = class_exists('\Core\Router') ? rtrim(\Core\Router::getBaseSubdirectory(), '/') : '';
            $path = ltrim($path, '/');
            return $base . '/admin' . ($path !== '' ? '/' . $path : '');
        }

        public static function absoluteUrl(string $path): string
        {
            if (preg_match('#^https?://#i', $path) === 1) {
                return $path;
            }
            $base = class_exists('\Core\Router') ? rtrim((string)\Core\Router::getSiteUrl(), '/') : '';
            return $base . '/' . ltrim($path, '/');
        }

        public static function pluginUrl(string $tab = 'settings', array $extra = []): string
        {
            $params = array_merge(['id' => self::ID, 'mdl_tab' => $tab], $extra);
            return 'plugins.php?' . http_build_query($params);
        }

        // ---------------------------------------------------------------------
        // i18n
        // ---------------------------------------------------------------------

        private static function loadLanguage(): void
        {
            $locale = 'pl';
            if (class_exists('\Core\I18n')) {
                $locale = defined('IN_ADMIN') && IN_ADMIN === true
                    ? \Core\I18n::getAdminLocale()
                    : \Core\I18n::getLocale();
            }
            $locale = substr(strtolower((string)$locale), 0, 2);
            self::$language = in_array($locale, ['pl', 'en'], true) ? $locale : 'pl';

            $file = __DIR__ . '/assets/lang/' . self::$language . '.php';
            if (is_file($file)) {
                $dict = include $file;
                self::$dictionary = is_array($dict) ? $dict : [];
            } else {
                self::$dictionary = [];
            }
        }

        public static function t(string $key): string
        {
            if (self::$dictionary === null) {
                self::loadLanguage();
            }
            return (string)(self::$dictionary[$key] ?? $key);
        }

        public static function e(string $value): string
        {
            return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
        }
    }
}

if (!class_exists('ModoDeepL_Repo')) {
    final class ModoDeepL_Repo
    {
        private static bool $schemaChecked = false;

        private static bool $schemaOk = false;

        public static function db(): ?\PDO
        {
            try {
                return \Core\Database::getConnection();
            } catch (\Throwable $e) {
                ModoDeepL::log('Database connection failed', ['exception' => $e->getMessage()]);
                return null;
            }
        }

        public static function ensureTables(): bool
        {
            if (self::$schemaChecked) {
                return self::$schemaOk;
            }
            self::$schemaChecked = true;

            $db = self::db();
            if (!$db) {
                return false;
            }

            try {
                $db->exec("
                    CREATE TABLE IF NOT EXISTS modo_deepl_jobs (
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
                    CREATE INDEX IF NOT EXISTS idx_mdl_jobs_status ON modo_deepl_jobs(status, id);
                    CREATE INDEX IF NOT EXISTS idx_mdl_jobs_source ON modo_deepl_jobs(source_page_id, target_lang);
                ");
                self::$schemaOk = true;
            } catch (\Throwable $e) {
                self::$schemaOk = false;
                ModoDeepL::log('Schema creation failed', ['exception' => $e->getMessage()]);
            }

            return self::$schemaOk;
        }

        /** @return array<string,mixed>|null */
        public static function findPage(int $id): ?array
        {
            if ($id <= 0) {
                return null;
            }
            $db = self::db();
            if (!$db) {
                return null;
            }

            try {
                $stmt = $db->prepare("SELECT * FROM pages WHERE id = :id AND deleted_at IS NULL LIMIT 1");
                $stmt->execute([':id' => $id]);
                $row = $stmt->fetch();
                return $row ?: null;
            } catch (\Throwable $e) {
                ModoDeepL::log('Page lookup failed', ['page_id' => $id, 'exception' => $e->getMessage()]);
                return null;
            }
        }

        /** @return array<string,mixed>|null */
        public static function findTranslation(string $group, string $lang, int $excludeId = 0): ?array
        {
            if ($group === '' || $lang === '') {
                return null;
            }
            $db = self::db();
            if (!$db) {
                return null;
            }

            try {
                $sql = "SELECT * FROM pages
                        WHERE translation_group = :group AND lang = :lang AND deleted_at IS NULL";
                $params = [':group' => $group, ':lang' => $lang];
                if ($excludeId > 0) {
                    $sql .= " AND id <> :exclude";
                    $params[':exclude'] = $excludeId;
                }
                $sql .= " LIMIT 1";
                $stmt = $db->prepare($sql);
                $stmt->execute($params);
                $row = $stmt->fetch();
                return $row ?: null;
            } catch (\Throwable $e) {
                ModoDeepL::log('Translation lookup failed', ['group' => $group, 'lang' => $lang, 'exception' => $e->getMessage()]);
                return null;
            }
        }

        /** @return array<string,array<string,mixed>> */
        public static function translationsInGroup(string $group): array
        {
            if ($group === '') {
                return [];
            }
            $db = self::db();
            if (!$db) {
                return [];
            }

            try {
                $stmt = $db->prepare("
                    SELECT id, title, slug, lang, status, translation_group, updated_at
                    FROM pages
                    WHERE translation_group = :group AND deleted_at IS NULL
                    ORDER BY lang ASC, id ASC
                ");
                $stmt->execute([':group' => $group]);
                $out = [];
                foreach ($stmt->fetchAll() ?: [] as $row) {
                    $lang = (string)($row['lang'] ?? '');
                    if ($lang !== '' && !isset($out[$lang])) {
                        $out[$lang] = $row;
                    }
                }
                return $out;
            } catch (\Throwable $e) {
                ModoDeepL::log('Group lookup failed', ['group' => $group, 'exception' => $e->getMessage()]);
                return [];
            }
        }

        /** Returns the matching parent translation id or 0. */
        public static function parentTranslation(int $parentId, string $targetLang): int
        {
            if ($parentId <= 0) {
                return 0;
            }
            $db = self::db();
            if (!$db) {
                return 0;
            }

            try {
                $stmt = $db->prepare("SELECT id, translation_group FROM pages WHERE id = :id AND deleted_at IS NULL LIMIT 1");
                $stmt->execute([':id' => $parentId]);
                $parent = $stmt->fetch();
                if (!$parent) {
                    return 0;
                }

                $group = (string)($parent['translation_group'] ?? '');
                if ($group === '') {
                    return 0;
                }

                $match = self::findTranslation($group, $targetLang);
                return $match ? (int)$match['id'] : 0;
            } catch (\Throwable $e) {
                ModoDeepL::log('Parent translation lookup failed', ['parent_id' => $parentId, 'exception' => $e->getMessage()]);
                return 0;
            }
        }

        /**
         * @param array<string,mixed> $data
         */
        public static function createPage(array $data): int
        {
            $db = self::db();
            if (!$db) {
                throw new \RuntimeException('Database connection unavailable');
            }

            $stmt = $db->prepare("
                INSERT INTO pages (
                    parent_id, slug, title, content, type, page_type_id, status, lang,
                    translation_group, sort_order, featured_image, meta_title,
                    meta_description, author_id, published_at
                ) VALUES (
                    :parent_id, :slug, :title, :content, :type, :page_type_id, :status, :lang,
                    :translation_group, :sort_order, :featured_image, :meta_title,
                    :meta_description, :author_id, :published_at
                )
            ");
            $stmt->execute([
                ':parent_id'         => (int)($data['parent_id'] ?? 0),
                ':slug'              => (string)($data['slug'] ?? ''),
                ':title'             => (string)($data['title'] ?? ''),
                ':content'           => (string)($data['content'] ?? ''),
                ':type'              => (string)($data['type'] ?? 'page'),
                ':page_type_id'      => $data['page_type_id'] ?? null,
                ':status'            => (string)($data['status'] ?? 'draft'),
                ':lang'              => (string)($data['lang'] ?? ''),
                ':translation_group' => (string)($data['translation_group'] ?? ''),
                ':sort_order'        => (int)($data['sort_order'] ?? 0),
                ':featured_image'    => (string)($data['featured_image'] ?? ''),
                ':meta_title'        => $data['meta_title'] ?? null,
                ':meta_description'  => $data['meta_description'] ?? null,
                ':author_id'         => $data['author_id'] ?? null,
                ':published_at'      => $data['published_at'] ?? null,
            ]);

            return (int)$db->lastInsertId();
        }

        public static function createJob(int $sourcePageId, string $targetLang, string $sourceLang, string $status, int $createdBy): int
        {
            $db = self::db();
            if (!$db) {
                return 0;
            }

            $status = in_array($status, ['queued', 'running', 'done', 'error'], true) ? $status : 'queued';

            try {
                $stmt = $db->prepare("
                    INSERT INTO modo_deepl_jobs (
                        source_page_id, target_page_id, source_lang, target_lang,
                        status, chars, error, created_by, finished_at
                    ) VALUES (
                        :source_page_id, NULL, :source_lang, :target_lang,
                        :status, 0, NULL, :created_by, NULL
                    )
                ");
                $stmt->execute([
                    ':source_page_id' => $sourcePageId,
                    ':source_lang'    => $sourceLang,
                    ':target_lang'    => $targetLang,
                    ':status'         => $status,
                    ':created_by'     => $createdBy > 0 ? $createdBy : null,
                ]);
                return (int)$db->lastInsertId();
            } catch (\Throwable $e) {
                ModoDeepL::log('Job creation failed', ['source_page_id' => $sourcePageId, 'exception' => $e->getMessage()]);
                return 0;
            }
        }

        /** @return array<string,mixed>|null */
        public static function findJob(int $id): ?array
        {
            $db = self::db();
            if (!$db || $id <= 0) {
                return null;
            }

            try {
                $stmt = $db->prepare("SELECT * FROM modo_deepl_jobs WHERE id = :id LIMIT 1");
                $stmt->execute([':id' => $id]);
                $row = $stmt->fetch();
                return $row ?: null;
            } catch (\Throwable $e) {
                return null;
            }
        }

        /** @return array<int,array<string,mixed>> */
        public static function queuedJobs(int $limit): array
        {
            $db = self::db();
            if (!$db) {
                return [];
            }

            try {
                $stmt = $db->prepare("
                    SELECT * FROM modo_deepl_jobs
                    WHERE status = 'queued'
                    ORDER BY id ASC
                    LIMIT :limit
                ");
                $stmt->bindValue(':limit', max(1, min(50, $limit)), \PDO::PARAM_INT);
                $stmt->execute();
                return $stmt->fetchAll() ?: [];
            } catch (\Throwable $e) {
                ModoDeepL::log('Queue read failed', ['exception' => $e->getMessage()]);
                return [];
            }
        }

        public static function claimJob(int $id): bool
        {
            $db = self::db();
            if (!$db || $id <= 0) {
                return false;
            }

            try {
                $stmt = $db->prepare("UPDATE modo_deepl_jobs SET status = 'running' WHERE id = :id AND status = 'queued'");
                $stmt->execute([':id' => $id]);
                return $stmt->rowCount() > 0;
            } catch (\Throwable $e) {
                return false;
            }
        }

        public static function finishJob(int $id, bool $ok, int $targetPageId, int $chars, string $error): void
        {
            $db = self::db();
            if (!$db || $id <= 0) {
                return;
            }

            try {
                $stmt = $db->prepare("
                    UPDATE modo_deepl_jobs
                    SET status = :status,
                        target_page_id = :target_page_id,
                        chars = :chars,
                        error = :error,
                        finished_at = CURRENT_TIMESTAMP
                    WHERE id = :id
                ");
                $stmt->execute([
                    ':status'         => $ok ? 'done' : 'error',
                    ':target_page_id' => $targetPageId > 0 ? $targetPageId : null,
                    ':chars'          => max(0, $chars),
                    ':error'          => $ok || $error === '' ? null : (function_exists('mb_substr') ? mb_substr($error, 0, 1000, 'UTF-8') : substr($error, 0, 1000)),
                    ':id'             => $id,
                ]);
            } catch (\Throwable $e) {
                ModoDeepL::log('Job update failed', ['job_id' => $id, 'exception' => $e->getMessage()]);
            }
        }

        public static function pendingJobExists(int $sourcePageId, string $targetLang): bool
        {
            $db = self::db();
            if (!$db) {
                return false;
            }

            try {
                $stmt = $db->prepare("
                    SELECT 1 FROM modo_deepl_jobs
                    WHERE source_page_id = :source_page_id
                      AND target_lang = :target_lang
                      AND status IN ('queued', 'running')
                    LIMIT 1
                ");
                $stmt->execute([':source_page_id' => $sourcePageId, ':target_lang' => $targetLang]);
                return $stmt->fetchColumn() !== false;
            } catch (\Throwable $e) {
                return false;
            }
        }

        public static function retryJob(int $id): bool
        {
            $db = self::db();
            if (!$db || $id <= 0) {
                return false;
            }

            try {
                $stmt = $db->prepare("
                    UPDATE modo_deepl_jobs
                    SET status = 'queued', error = NULL, finished_at = NULL
                    WHERE id = :id AND status = 'error'
                ");
                $stmt->execute([':id' => $id]);
                return $stmt->rowCount() > 0;
            } catch (\Throwable $e) {
                return false;
            }
        }

        public static function deleteFinishedJobs(): int
        {
            $db = self::db();
            if (!$db) {
                return 0;
            }

            try {
                $stmt = $db->exec("DELETE FROM modo_deepl_jobs WHERE status IN ('done', 'error')");
                return (int)$stmt;
            } catch (\Throwable $e) {
                return 0;
            }
        }

        public static function resetRunningJobs(): int
        {
            $db = self::db();
            if (!$db) {
                return 0;
            }

            try {
                $stmt = $db->exec("
                    UPDATE modo_deepl_jobs
                    SET status = 'queued', error = NULL, finished_at = NULL
                    WHERE status = 'running'
                ");
                return (int)$stmt;
            } catch (\Throwable $e) {
                return 0;
            }
        }

        /** @return array{queued:int,running:int,done:int,error:int} */
        public static function jobCounts(): array
        {
            $counts = ['queued' => 0, 'running' => 0, 'done' => 0, 'error' => 0];
            $db = self::db();
            if (!$db) {
                return $counts;
            }

            try {
                foreach ($db->query("SELECT status, COUNT(*) AS total FROM modo_deepl_jobs GROUP BY status")->fetchAll() ?: [] as $row) {
                    $status = (string)($row['status'] ?? '');
                    if (isset($counts[$status])) {
                        $counts[$status] = (int)($row['total'] ?? 0);
                    }
                }
            } catch (\Throwable $e) {
                // Defaults are fine.
            }

            return $counts;
        }

        /** @return array<int,array<string,mixed>> */
        public static function recentJobs(int $limit = 100): array
        {
            $db = self::db();
            if (!$db) {
                return [];
            }

            try {
                $stmt = $db->prepare("
                    SELECT j.*,
                           p.title AS source_title, p.slug AS source_slug, p.lang AS source_page_lang,
                           t.title AS target_title
                    FROM modo_deepl_jobs j
                    LEFT JOIN pages p ON p.id = j.source_page_id
                    LEFT JOIN pages t ON t.id = j.target_page_id
                    ORDER BY j.id DESC
                    LIMIT :limit
                ");
                $stmt->bindValue(':limit', max(1, min(500, $limit)), \PDO::PARAM_INT);
                $stmt->execute();
                return $stmt->fetchAll() ?: [];
            } catch (\Throwable $e) {
                ModoDeepL::log('Job list failed', ['exception' => $e->getMessage()]);
                return [];
            }
        }

        /**
         * Builds a list of translation groups that still miss configured languages.
         *
         * @return array<int,array{group:string,source:array<string,mixed>,pages:array<string,array<string,mixed>>,missing:string[]}>
         */
        public static function translationGroups(int $limit = 300): array
        {
            $db = self::db();
            if (!$db) {
                return [];
            }

            $targets = ModoDeepL::targetLanguages();
            $sourcePreference = ModoDeepL::opt('source_lang', 'auto');
            $defaultLocale = class_exists('\Core\I18n') ? (string)\Core\I18n::getDefaultLocale() : 'en';

            try {
                $rows = $db->query("
                    SELECT id, title, slug, lang, translation_group, type, status, updated_at
                    FROM pages
                    WHERE deleted_at IS NULL AND type IN ('page', 'post')
                    ORDER BY translation_group ASC, lang ASC, id ASC
                    LIMIT 5000
                ")->fetchAll() ?: [];
            } catch (\Throwable $e) {
                ModoDeepL::log('Translation group query failed', ['exception' => $e->getMessage()]);
                return [];
            }

            $groups = [];
            foreach ($rows as $row) {
                $group = (string)($row['translation_group'] ?? '');
                if ($group === '') {
                    $group = '__page_' . (int)($row['id'] ?? 0);
                }
                if (!isset($groups[$group])) {
                    $groups[$group] = [
                        'group' => $group,
                        'pages' => [],
                    ];
                }
                $lang = (string)($row['lang'] ?? '');
                if ($lang !== '' && !isset($groups[$group]['pages'][$lang])) {
                    $groups[$group]['pages'][$lang] = $row;
                }
            }

            $out = [];
            foreach ($groups as $group) {
                $pages = $group['pages'];
                if ($pages === []) {
                    continue;
                }

                $source = null;
                if ($sourcePreference !== 'auto' && isset($pages[$sourcePreference])) {
                    $source = $pages[$sourcePreference];
                } elseif (isset($pages[$defaultLocale])) {
                    $source = $pages[$defaultLocale];
                } else {
                    $source = reset($pages);
                }
                if (!is_array($source)) {
                    continue;
                }

                $missing = [];
                foreach ($targets as $target) {
                    if (!isset($pages[$target]) && $target !== (string)($source['lang'] ?? '')) {
                        $missing[] = $target;
                    }
                }
                if ($missing === []) {
                    continue;
                }

                $out[] = [
                    'group'   => (string)$group['group'],
                    'source'  => $source,
                    'pages'   => $pages,
                    'missing' => $missing,
                ];
            }

            usort($out, static function (array $a, array $b): int {
                return strcasecmp((string)($a['source']['title'] ?? ''), (string)($b['source']['title'] ?? ''));
            });

            return array_slice($out, 0, max(1, $limit));
        }
    }
}

if (!class_exists('ModoDeepL_Client')) {
    final class ModoDeepL_Client
    {
        private const MAX_TEXTS = 50;

        private const MAX_ATTEMPTS = 3;

        public static function configured(): bool
        {
            return trim(ModoDeepL::opt('api_key')) !== '';
        }

        public static function endpoint(): string
        {
            $key = trim(ModoDeepL::opt('api_key'));
            return str_ends_with($key, ':fx')
                ? 'https://api-free.deepl.com/v2/translate'
                : 'https://api.deepl.com/v2/translate';
        }

        public static function endpointHost(): string
        {
            if (!self::configured()) {
                return '';
            }
            $host = parse_url(self::endpoint(), PHP_URL_HOST);
            return is_string($host) ? $host : '';
        }

        /**
         * Splits long HTML into block-level chunks, batches texts and translates
         * everything through the DeepL v2 API.
         *
         * @param array<string,string> $fields
         * @return array{ok:bool,fields:array<string,string>,chars:int,error:string}
         */
        public static function translateFields(array $fields, string $targetLang, ?string $sourceLang): array
        {
            $empty = ['ok' => false, 'fields' => [], 'chars' => 0, 'error' => ''];

            if (!self::configured()) {
                $empty['error'] = ModoDeepL::t('err_api_key');
                return $empty;
            }
            if (!function_exists('curl_init')) {
                $empty['error'] = ModoDeepL::t('err_curl_missing');
                return $empty;
            }

            $targetLang = strtoupper(trim($targetLang));
            if ($targetLang === '') {
                $empty['error'] = ModoDeepL::t('err_target_invalid');
                return $empty;
            }
            $sourceLang = $sourceLang !== null && trim($sourceLang) !== '' ? strtoupper(trim($sourceLang)) : null;

            $maxChars = max(1000, min(100000, ModoDeepL::int('max_chars', 50000)));
            $chars = 0;
            $chunks = [];
            $segments = [];

            foreach ($fields as $name => $value) {
                $text = (string)$value;
                $chars += self::length($text);
                if ($text === '') {
                    $chunks[$name] = [];
                    continue;
                }
                $parts = self::chunkText($text, $maxChars);
                $chunks[$name] = $parts;
                foreach ($parts as $index => $part) {
                    $segments[] = [
                        'field' => $name,
                        'index' => $index,
                        'text'  => $part,
                    ];
                }
            }

            if ($segments === []) {
                return ['ok' => true, 'fields' => [], 'chars' => 0, 'error' => ''];
            }

            $batches = [];
            $current = [];
            $currentChars = 0;
            foreach ($segments as $segment) {
                $len = self::length($segment['text']);
                if ($current !== [] && (count($current) >= self::MAX_TEXTS || $currentChars + $len > $maxChars)) {
                    $batches[] = $current;
                    $current = [];
                    $currentChars = 0;
                }
                $current[] = $segment;
                $currentChars += $len;
            }
            if ($current !== []) {
                $batches[] = $current;
            }

            $translated = [];
            foreach ($batches as $batch) {
                $texts = array_map(static fn(array $segment): string => (string)$segment['text'], $batch);
                $response = self::request($texts, $targetLang, $sourceLang);
                if (empty($response['ok'])) {
                    return [
                        'ok'     => false,
                        'fields' => [],
                        'chars'  => $chars,
                        'error'  => (string)($response['error'] ?? ModoDeepL::t('err_unexpected')),
                    ];
                }

                $resultTexts = is_array($response['texts'] ?? null) ? $response['texts'] : [];
                if (count($resultTexts) !== count($texts)) {
                    return [
                        'ok'     => false,
                        'fields' => [],
                        'chars'  => $chars,
                        'error'  => ModoDeepL::t('err_json'),
                    ];
                }

                foreach ($batch as $i => $segment) {
                    $translated[$segment['field']][(int)$segment['index']] = (string)$resultTexts[$i];
                }
            }

            $out = [];
            foreach ($fields as $name => $value) {
                $parts = $chunks[$name] ?? [];
                if ($parts === []) {
                    $out[$name] = '';
                    continue;
                }
                $pieces = [];
                foreach (array_keys($parts) as $index) {
                    $pieces[] = (string)($translated[$name][$index] ?? $parts[$index]);
                }
                $out[$name] = implode('', $pieces);
            }

            return ['ok' => true, 'fields' => $out, 'chars' => $chars, 'error' => ''];
        }

        /**
         * @param string[] $texts
         * @return array{ok:bool,texts:string[],error:string,status:int,retry:bool,retry_after:int}
         */
        private static function request(array $texts, string $targetLang, ?string $sourceLang): array
        {
            $formality = self::formalityValue($targetLang);
            $sendFormality = $formality !== '';
            $attempt = 1;
            $last = [
                'ok'          => false,
                'texts'       => [],
                'error'       => ModoDeepL::t('err_unexpected'),
                'status'      => 0,
                'retry'       => false,
                'retry_after' => 0,
            ];

            while ($attempt <= self::MAX_ATTEMPTS) {
                $last = self::httpPost($texts, $targetLang, $sourceLang, $sendFormality, $formality);

                if (!empty($last['ok'])) {
                    return $last;
                }

                if ((int)($last['status'] ?? 0) === 400 && $sendFormality) {
                    // Some target languages do not support formality. Retry once
                    // without it instead of failing the whole translation.
                    $sendFormality = false;
                    continue;
                }

                if (empty($last['retry']) || $attempt >= self::MAX_ATTEMPTS) {
                    return $last;
                }

                $delay = (int)($last['retry_after'] ?? 0);
                if ($delay > 0) {
                    $delaySeconds = min(10, max(1, $delay));
                } else {
                    $delaySeconds = match ($attempt) {
                        1 => 1,
                        2 => 2,
                        default => 4,
                    };
                }

                usleep($delaySeconds * 1000000);
                $attempt++;
            }

            return $last;
        }

        /**
         * @param string[] $texts
         * @return array{ok:bool,texts:string[],error:string,status:int,retry:bool,retry_after:int}
         */
        private static function httpPost(array $texts, string $targetLang, ?string $sourceLang, bool $sendFormality, string $formality): array
        {
            if (!function_exists('curl_init')) {
                return [
                    'ok' => false, 'texts' => [], 'error' => ModoDeepL::t('err_curl_missing'),
                    'status' => 0, 'retry' => false, 'retry_after' => 0,
                ];
            }

            $key = trim(ModoDeepL::opt('api_key'));
            if ($key === '') {
                return [
                    'ok' => false, 'texts' => [], 'error' => ModoDeepL::t('err_api_key'),
                    'status' => 0, 'retry' => false, 'retry_after' => 0,
                ];
            }

            $timeout = max(5, min(120, ModoDeepL::int('timeout', 20)));

            $params = [
                'auth_key'            => $key,
                'target_lang'         => strtoupper($targetLang),
                'tag_handling'        => 'html',
                'preserve_formatting' => '1',
                'ignore_tags'         => 'script,style,code',
            ];
            if ($sourceLang !== null && $sourceLang !== '' && strtoupper($sourceLang) !== 'AUTO') {
                $params['source_lang'] = strtoupper($sourceLang);
            }
            if ($sendFormality && $formality !== '') {
                $params['formality'] = $formality;
            }

            $glossaryId = (string)preg_replace('/[^A-Za-z0-9_-]/', '', ModoDeepL::opt('glossary_id'));
            if ($glossaryId !== '') {
                $params['glossary_id'] = $glossaryId;
            }

            $pairs = [];
            foreach ($params as $name => $value) {
                $pairs[] = rawurlencode((string)$name) . '=' . rawurlencode((string)$value);
            }
            foreach ($texts as $text) {
                // DeepL accepts repeated text parameters; text[] is the documented array form.
                $pairs[] = 'text%5B%5D=' . rawurlencode((string)$text);
            }
            $body = implode('&', $pairs);

            $retryAfter = 0;
            $ch = curl_init(self::endpoint());
            if ($ch === false) {
                return [
                    'ok' => false, 'texts' => [], 'error' => ModoDeepL::t('err_network'),
                    'status' => 0, 'retry' => true, 'retry_after' => 0,
                ];
            }

            curl_setopt_array($ch, [
                CURLOPT_POST              => true,
                CURLOPT_POSTFIELDS        => $body,
                CURLOPT_RETURNTRANSFER    => true,
                CURLOPT_TIMEOUT           => $timeout,
                CURLOPT_CONNECTTIMEOUT    => min(10, max(3, $timeout)),
                CURLOPT_SSL_VERIFYPEER    => true,
                CURLOPT_SSL_VERIFYHOST    => 2,
                CURLOPT_FOLLOWLOCATION    => false,
                CURLOPT_USERAGENT         => 'ModoDeepL/' . ModoDeepL::VERSION . ' (+' . ModoDeepL::REPO_URL . ')',
                CURLOPT_HTTPHEADER        => [
                    'Content-Type: application/x-www-form-urlencoded',
                    'Accept: application/json',
                ],
                CURLOPT_HEADERFUNCTION    => static function ($curl, string $header) use (&$retryAfter): int {
                    if (stripos($header, 'Retry-After:') === 0) {
                        $retryAfter = (int)trim(substr($header, strlen('Retry-After:')));
                    }
                    return strlen($header);
                },
            ]);

            $raw = curl_exec($ch);
            $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $curlError = (string)curl_error($ch);
            curl_close($ch);

            if ($raw === false) {
                $message = $curlError !== '' ? self::limit($curlError, 300) : ModoDeepL::t('err_network');
                return [
                    'ok' => false, 'texts' => [],
                    'error' => ModoDeepL::t('err_network') . ' ' . $message,
                    'status' => $status, 'retry' => true, 'retry_after' => 0,
                ];
            }

            $decoded = json_decode((string)$raw, true);
            $apiMessage = '';
            if (is_array($decoded) && isset($decoded['message'])) {
                $apiMessage = self::limit((string)$decoded['message'], 300);
            } elseif (is_string($raw)) {
                $apiMessage = self::limit(trim(strip_tags($raw)), 300);
            }

            if ($status < 200 || $status >= 300) {
                $prefix = match (true) {
                    $status === 403 => ModoDeepL::t('err_auth'),
                    $status === 456 => ModoDeepL::t('err_quota'),
                    $status === 429 => ModoDeepL::t('err_rate'),
                    $status === 400 => ModoDeepL::t('err_request'),
                    default          => ModoDeepL::t('err_http'),
                };
                $error = trim($prefix . ($apiMessage !== '' ? ' ' . $apiMessage : ''));

                ModoDeepL::log('DeepL API error', [
                    'status'     => $status,
                    'target'     => $targetLang,
                    'error'      => $error,
                ]);

                return [
                    'ok'          => false,
                    'texts'       => [],
                    'error'       => $error,
                    'status'      => $status,
                    'retry'       => $status === 0 || $status === 429 || $status >= 500,
                    'retry_after' => $retryAfter,
                ];
            }

            if (!is_array($decoded) || !isset($decoded['translations']) || !is_array($decoded['translations'])) {
                return [
                    'ok' => false, 'texts' => [], 'error' => ModoDeepL::t('err_json'),
                    'status' => $status, 'retry' => false, 'retry_after' => $retryAfter,
                ];
            }

            $out = [];
            foreach ($decoded['translations'] as $translation) {
                if (!is_array($translation)) {
                    return [
                        'ok' => false, 'texts' => [], 'error' => ModoDeepL::t('err_json'),
                        'status' => $status, 'retry' => false, 'retry_after' => $retryAfter,
                    ];
                }
                $out[] = (string)($translation['text'] ?? '');
            }

            return [
                'ok'          => true,
                'texts'       => $out,
                'error'       => '',
                'status'      => $status,
                'retry'       => false,
                'retry_after' => $retryAfter,
            ];
        }

        private static function formalityValue(string $targetLang): string
        {
            $setting = ModoDeepL::opt('formality', 'default');
            if (!in_array($setting, ['default', 'more', 'less', 'prefer_more', 'prefer_less'], true)) {
                $setting = 'default';
            }
            if ($setting === 'default') {
                return '';
            }

            $base = strtoupper((string)(explode('-', strtoupper($targetLang))[0] ?? ''));
            $supported = [
                'DE', 'FR', 'IT', 'ES', 'NL', 'PL', 'PT', 'JA', 'KO', 'ZH',
                'RU', 'UK', 'CS', 'DA', 'SV', 'FI', 'NB', 'EL', 'HU', 'RO',
                'SK', 'SL', 'BG', 'ET', 'LT', 'LV',
            ];

            return in_array($base, $supported, true) ? $setting : '';
        }

        /** @return string[] */
        private static function chunkText(string $text, int $maxChars): array
        {
            if (self::length($text) <= $maxChars) {
                return [$text];
            }

            $segments = [];
            $cursor = 0;
            $matches = [];
            if (preg_match_all(
                '#</(?:p|div|h[1-6]|section|article|blockquote|pre|figure|figcaption|form|fieldset|header|footer|main|aside|nav|table)>#i',
                $text,
                $matches,
                PREG_OFFSET_CAPTURE
            )) {
                foreach ($matches[0] as $match) {
                    $end = (int)$match[1] + strlen((string)$match[0]);
                    if ($end <= $cursor) {
                        continue;
                    }
                    $segments[] = substr($text, $cursor, $end - $cursor);
                    $cursor = $end;
                }
            }
            if ($cursor < strlen($text)) {
                $segments[] = substr($text, $cursor);
            }
            if ($segments === []) {
                $segments[] = $text;
            }

            $chunks = [];
            $current = '';
            foreach ($segments as $segment) {
                $segmentLen = self::length($segment);
                if ($segmentLen > $maxChars) {
                    if ($current !== '') {
                        $chunks[] = $current;
                        $current = '';
                    }
                    foreach (self::hardSplit($segment, $maxChars) as $piece) {
                        $chunks[] = $piece;
                    }
                    continue;
                }

                if ($current !== '' && self::length($current) + $segmentLen > $maxChars) {
                    $chunks[] = $current;
                    $current = '';
                }
                $current .= $segment;
            }
            if ($current !== '') {
                $chunks[] = $current;
            }

            return $chunks !== [] ? $chunks : [$text];
        }

        /** @return string[] */
        private static function hardSplit(string $text, int $maxChars): array
        {
            $tokens = preg_split(
                '/(<[^>]+>|\s+)/u',
                $text,
                -1,
                PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY
            );
            if (!is_array($tokens) || $tokens === []) {
                $chunks = [];
                $length = self::length($text);
                for ($offset = 0; $offset < $length; $offset += $maxChars) {
                    $chunks[] = self::slice($text, $offset, $maxChars);
                }
                return $chunks !== [] ? $chunks : [$text];
            }

            $chunks = [];
            $current = '';
            foreach ($tokens as $token) {
                $token = (string)$token;
                $len = self::length($token);

                if ($len > $maxChars) {
                    if ($current !== '') {
                        $chunks[] = $current;
                        $current = '';
                    }
                    $offset = 0;
                    while ($offset < $len) {
                        $chunks[] = self::slice($token, $offset, $maxChars);
                        $offset += $maxChars;
                    }
                    continue;
                }

                if ($current !== '' && self::length($current) + $len > $maxChars) {
                    $chunks[] = $current;
                    $current = '';
                }
                $current .= $token;
            }
            if ($current !== '') {
                $chunks[] = $current;
            }

            return $chunks !== [] ? $chunks : [$text];
        }

        private static function length(string $value): int
        {
            return function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
        }

        private static function limit(string $value, int $length): string
        {
            if ($length <= 0) {
                return '';
            }
            if (function_exists('mb_strlen') && function_exists('mb_substr')) {
                return mb_strlen($value, 'UTF-8') > $length
                    ? mb_substr($value, 0, $length, 'UTF-8')
                    : $value;
            }
            return strlen($value) > $length ? substr($value, 0, $length) : $value;
        }

        private static function slice(string $value, int $start, int $length): string
        {
            if (function_exists('mb_substr')) {
                return mb_substr($value, $start, $length, 'UTF-8');
            }
            return substr($value, $start, $length);
        }
    }
}

if (!class_exists('ModoDeepL_Admin')) {
    final class ModoDeepL_Admin
    {
        public static function init(): void
        {
            if (class_exists('\Core\Auth') && \Core\Auth::check()) {
                self::handleActions();
            }

            if (class_exists('\Core\Hooks')) {
                \Core\Hooks::addAction('admin_head', [self::class, 'headAssets']);
                \Core\Hooks::addAction('admin_footer', [self::class, 'footerAssets']);
                \Core\Hooks::addAction('admin-edit-form', [self::class, 'renderEditorPanel']);
                \Core\Hooks::addAction('admin-save-page', [self::class, 'handlePageSaved']);
            }
        }

        // ---------------------------------------------------------------------
        // POST actions (PRG: redirect back to a tab with a notice flag)
        // ---------------------------------------------------------------------

        private static function handleActions(): void
        {
            $script = basename((string)($_SERVER['PHP_SELF'] ?? ''));
            if ($script !== 'plugins.php' || self::getString('id') !== ModoDeepL::ID) {
                return;
            }
            if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
                return;
            }

            $action = self::postString('mdl_action');
            if ($action === '') {
                return;
            }

            $tab = self::safeTab(self::postString('mdl_tab', 'settings'));

            if (!class_exists('\Core\Security')
                || !\Core\Security::verifyCsrfToken(self::postString('csrf_token'))) {
                self::redirect($tab, 'csrf');
            }

            switch ($action) {
                case 'settings':
                    self::handleSettingsSave();
                    break;
                case 'translate_tab':
                    self::handleTranslateTab();
                    break;
                case 'process_queue':
                    self::handleProcessQueue();
                    break;
                case 'retry_job':
                    self::handleRetryJob();
                    break;
                case 'clear_jobs':
                    self::handleClearJobs();
                    break;
                case 'reset_running':
                    self::handleResetRunning();
                    break;
                default:
                    self::redirect($tab, 'invalid');
            }
        }

        private static function handleSettingsSave(): void
        {
            self::requireCapability('manage_settings', 'settings');

            $apiKey = self::postString('api_key');
            $removeKey = !empty($_POST['api_key_remove']);

            if ($removeKey) {
                ModoDeepL::setOption('api_key', '');
            } elseif ($apiKey !== '') {
                ModoDeepL::setOption('api_key', trim($apiKey));
            }

            $plan = self::postString('plan', 'free');
            $plan = in_array($plan, ['free', 'pro'], true) ? $plan : 'free';
            ModoDeepL::setOption('plan', $plan);

            $source = self::postString('source_lang', 'auto');
            if ($source !== 'auto' && !ModoDeepL::isAvailableLanguage($source)) {
                $source = 'auto';
            }
            ModoDeepL::setOption('source_lang', $source);

            $available = ModoDeepL::availableLanguages();
            $postedTargets = $_POST['target_langs'] ?? [];
            $targets = [];
            if (is_array($postedTargets)) {
                foreach ($postedTargets as $code) {
                    if (!is_scalar($code)) {
                        continue;
                    }
                    $code = trim((string)$code);
                    if ($code !== '' && isset($available[$code]) && !in_array($code, $targets, true)) {
                        $targets[] = $code;
                    }
                }
            }
            ModoDeepL::setOption('target_langs', implode(',', $targets));

            $formality = self::postString('formality', 'default');
            if (!in_array($formality, ['default', 'more', 'less', 'prefer_more', 'prefer_less'], true)) {
                $formality = 'default';
            }
            ModoDeepL::setOption('formality', $formality);

            $glossary = (string)preg_replace('/[^A-Za-z0-9_-]/', '', self::postString('glossary_id'));
            ModoDeepL::setOption('glossary_id', $glossary);

            ModoDeepL::setOption('auto_translate_on_save', !empty($_POST['auto_translate_on_save']) ? '1' : '0');
            ModoDeepL::setOption('max_chars', (string)max(1000, min(100000, (int)($_POST['max_chars'] ?? 50000))));
            ModoDeepL::setOption('timeout', (string)max(5, min(120, (int)($_POST['timeout'] ?? 20))));

            if (class_exists('\Core\Audit')) {
                \Core\Audit::log('modo_deepl.settings', 'plugin:' . ModoDeepL::ID, [
                    'plan'          => $plan,
                    'source_lang'   => $source,
                    'target_langs'  => implode(',', $targets),
                    'auto'          => !empty($_POST['auto_translate_on_save']) ? 1 : 0,
                ]);
            }

            self::redirect('settings', 'saved');
        }

        private static function handleTranslateTab(): void
        {
            self::requireCapability('manage_pages', 'translate');

            if (isset($_POST['bulk_queue'])) {
                $ids = $_POST['bulk'] ?? [];
                if (!is_array($ids)) {
                    self::redirect('translate', 'invalid');
                }

                $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $id): bool => $id > 0)));
                if ($ids === []) {
                    self::redirect('translate', 'invalid');
                }

                $queued = 0;
                $skipped = 0;
                $noKey = 0;
                foreach ($ids as $sourceId) {
                    foreach (self::missingTargetsForSource($sourceId) as $target) {
                        $result = ModoDeepL::queueJob($sourceId, $target, (int)\Core\Auth::id());
                        if (!empty($result['ok'])) {
                            $queued++;
                        } else {
                            $skipped++;
                            if (($result['status'] ?? '') === 'no_key') {
                                $noKey++;
                            }
                        }
                    }
                }

                if (class_exists('\Core\Audit')) {
                    \Core\Audit::log('modo_deepl.bulk_queue', 'pages:' . count($ids), ['queued' => $queued, 'skipped' => $skipped]);
                }

                if ($queued > 0) {
                    self::redirect('translate', 'bulk_queued', sprintf(ModoDeepL::t('Queued: %d, skipped: %d'), $queued, $skipped));
                }
                if ($noKey > 0) {
                    self::redirect('translate', 'no_key');
                }
                self::redirect('translate', 'bulk_none');
            }

            $sourceId = (int)($_POST['translate_one'] ?? 0);
            if ($sourceId <= 0) {
                self::redirect('translate', 'invalid');
            }

            $target = self::postString('target_' . $sourceId);
            $page = ModoDeepL_Repo::findPage($sourceId);
            if (!$page) {
                self::redirect('translate', 'invalid');
            }
            if ($target === '' || !ModoDeepL::isAvailableLanguage($target)
                || !in_array($target, ModoDeepL::targetLanguages(), true)
                || $target === (string)($page['lang'] ?? '')) {
                self::redirect('translate', 'error', ModoDeepL::t('err_target_invalid'));
            }

            $group = (string)($page['translation_group'] ?? '');
            $existing = ModoDeepL_Repo::findTranslation($group, $target);
            if ($existing) {
                self::redirect('translate', 'exists', '', (int)$existing['id']);
            }
            if (!ModoDeepL_Client::configured()) {
                self::redirect('translate', 'no_key');
            }

            $jobId = ModoDeepL_Repo::createJob(
                $sourceId,
                $target,
                (string)($page['lang'] ?? ''),
                'running',
                (int)\Core\Auth::id()
            );
            if ($jobId <= 0) {
                self::redirect('translate', 'error', ModoDeepL::t('err_db'));
            }

            try {
                $result = ModoDeepL::translatePage($sourceId, $target, (int)\Core\Auth::id());
            } catch (\Throwable $e) {
                ModoDeepL::log('Direct translation crashed', ['source_page_id' => $sourceId, 'exception' => $e->getMessage()]);
                $result = ['ok' => false, 'error' => ModoDeepL::t('err_unexpected'), 'page_id' => 0, 'chars' => 0, 'existing_id' => 0];
            }
            ModoDeepL::finishJob($jobId, $result);

            if (!empty($result['ok'])) {
                self::redirect('translate', 'translated', sprintf(ModoDeepL::t('Draft created: #%d'), (int)$result['page_id']), (int)$result['page_id']);
            }
            if ((int)($result['existing_id'] ?? 0) > 0) {
                self::redirect('translate', 'exists', '', (int)$result['existing_id']);
            }
            self::redirect('translate', 'error', self::truncate((string)($result['error'] ?? ModoDeepL::t('err_unexpected')), 300));
        }

        private static function handleProcessQueue(): void
        {
            self::requireCapability('manage_pages', 'jobs');

            if (!ModoDeepL_Client::configured()) {
                self::redirect('jobs', 'no_key');
            }

            $result = ModoDeepL::processQueue(5);
            self::redirect('jobs', 'queue_done', sprintf(
                ModoDeepL::t('Processed: %d, done: %d, errors: %d'),
                (int)$result['processed'],
                (int)$result['done'],
                (int)$result['error']
            ));
        }

        private static function handleRetryJob(): void
        {
            self::requireCapability('manage_pages', 'jobs');
            $jobId = (int)($_POST['job_id'] ?? 0);

            if ($jobId > 0 && ModoDeepL_Repo::retryJob($jobId)) {
                if (class_exists('\Core\Audit')) {
                    \Core\Audit::log('modo_deepl.jobs.retry', 'job:' . $jobId);
                }
                self::redirect('jobs', 'retried');
            }
            self::redirect('jobs', 'invalid');
        }

        private static function handleClearJobs(): void
        {
            self::requireCapability('manage_settings', 'jobs');
            $removed = ModoDeepL_Repo::deleteFinishedJobs();

            if (class_exists('\Core\Audit')) {
                \Core\Audit::log('modo_deepl.jobs.clear', 'jobs:' . $removed);
            }

            self::redirect('jobs', 'cleared', sprintf(ModoDeepL::t('Removed jobs: %d'), $removed));
        }

        private static function handleResetRunning(): void
        {
            self::requireCapability('manage_pages', 'jobs');
            $reset = ModoDeepL_Repo::resetRunningJobs();

            if (class_exists('\Core\Audit')) {
                \Core\Audit::log('modo_deepl.jobs.reset_running', 'jobs:' . $reset);
            }

            self::redirect('jobs', 'running_reset', sprintf(ModoDeepL::t('Reset jobs: %d'), $reset));
        }

        private static function requireCapability(string $capability, string $tab): void
        {
            if (!class_exists('\Core\Auth') || !\Core\Auth::can($capability)) {
                self::redirect($tab, 'capability');
            }
        }

        private static function redirect(string $tab, string $message = '', string $detail = '', int $pageId = 0): void
        {
            $params = ['id' => ModoDeepL::ID, 'mdl_tab' => self::safeTab($tab)];
            if ($message !== '') {
                $params['mdl_msg'] = $message;
            }
            if ($detail !== '') {
                $params['mdl_detail'] = self::truncate($detail, 300);
            }
            if ($pageId > 0) {
                $params['mdl_page'] = $pageId;
            }

            $url = ModoDeepL::adminUrl('plugins.php?' . http_build_query($params));
            if (!headers_sent()) {
                header('Location: ' . $url, true, 303);
            }
            exit;
        }

        // ---------------------------------------------------------------------
        // Plugin page
        // ---------------------------------------------------------------------

        public static function render(): void
        {
            if (!class_exists('\Core\Auth') || !\Core\Auth::check()) {
                echo '<div class="card"><p>' . ModoDeepL::e(ModoDeepL::t('no_access')) . '</p></div>';
                return;
            }

            $canSettings = \Core\Auth::can('manage_settings');
            $canPages = \Core\Auth::can('manage_pages');
            if (!$canSettings && !$canPages) {
                echo '<div class="card"><p>' . ModoDeepL::e(ModoDeepL::t('no_access')) . '</p></div>';
                return;
            }

            $tab = self::requestedTab($canSettings, $canPages);
            $counts = ModoDeepL_Repo::jobCounts();
            $jobsBadge = $counts['queued'] > 0 ? ' <span class="mdl-tab__count">' . (int)$counts['queued'] . '</span>' : '';
            ?>
            <div class="mdl-admin" id="modo-deepl-admin">
                <div class="mdl-admin__header">
                    <div>
                        <h1 class="page-title"><?= ModoDeepL::e(ModoDeepL::t('plugin_name')) ?></h1>
                        <p class="mdl-admin__subtitle"><?= ModoDeepL::e(ModoDeepL::t('plugin_desc')) ?></p>
                    </div>
                    <div class="mdl-admin__header-actions">
                        <a class="btn btn-secondary" href="<?= ModoDeepL::e(ModoDeepL::REPO_URL) ?>" target="_blank" rel="noopener">
                            <?= ModoDeepL::e(ModoDeepL::t('docs')) ?> &nearr;
                        </a>
                    </div>
                </div>

                <nav class="mdl-tabs" aria-label="<?= ModoDeepL::e(ModoDeepL::t('plugin_name')) ?>">
                    <?php if ($canSettings): ?>
                        <a class="mdl-tab<?= $tab === 'settings' ? ' is-active' : '' ?>" href="<?= ModoDeepL::e(ModoDeepL::pluginUrl('settings')) ?>">
                            <?= ModoDeepL::e(ModoDeepL::t('tab_settings')) ?>
                        </a>
                    <?php endif; ?>
                    <?php if ($canPages): ?>
                        <a class="mdl-tab<?= $tab === 'translate' ? ' is-active' : '' ?>" href="<?= ModoDeepL::e(ModoDeepL::pluginUrl('translate')) ?>">
                            <?= ModoDeepL::e(ModoDeepL::t('tab_translate')) ?>
                        </a>
                        <a class="mdl-tab<?= $tab === 'jobs' ? ' is-active' : '' ?>" href="<?= ModoDeepL::e(ModoDeepL::pluginUrl('jobs')) ?>">
                            <?= ModoDeepL::e(ModoDeepL::t('tab_jobs')) ?><?= $jobsBadge ?>
                        </a>
                    <?php endif; ?>
                    <a class="mdl-tab<?= $tab === 'help' ? ' is-active' : '' ?>" href="<?= ModoDeepL::e(ModoDeepL::pluginUrl('help')) ?>">
                        <?= ModoDeepL::e(ModoDeepL::t('tab_help')) ?>
                    </a>
                </nav>

                <?= self::noticeHtml() ?>

                <?php
                switch ($tab) {
                    case 'translate':
                        self::renderTranslate();
                        break;
                    case 'jobs':
                        self::renderJobs();
                        break;
                    case 'help':
                        self::renderHelp();
                        break;
                    default:
                        self::renderSettings();
                }
                ?>
            </div>
            <?php
        }

        private static function requestedTab(bool $canSettings, bool $canPages): string
        {
            $tab = self::safeTab(self::getString('mdl_tab', 'settings'));

            if ($tab === 'settings' && !$canSettings) {
                $tab = $canPages ? 'translate' : 'help';
            }
            if (($tab === 'translate' || $tab === 'jobs') && !$canPages) {
                $tab = $canSettings ? 'settings' : 'help';
            }

            return $tab;
        }

        private static function safeTab(string $tab): string
        {
            return in_array($tab, ['settings', 'translate', 'jobs', 'help'], true) ? $tab : 'settings';
        }

        private static function noticeHtml(): string
        {
            $message = self::getString('mdl_msg');
            if ($message === '') {
                return '';
            }

            $map = [
                'saved'        => ['success', ModoDeepL::t('Settings saved.')],
                'translated'   => ['success', ModoDeepL::t('Translation draft created.')],
                'exists'       => ['warning', ModoDeepL::t('A translation already exists in this language.')],
                'error'        => ['error', ModoDeepL::t('Translation failed.')],
                'bulk_queued'  => ['success', ModoDeepL::t('Translation jobs queued.')],
                'bulk_none'    => ['warning', ModoDeepL::t('Nothing was queued.')],
                'queue_done'   => ['success', ModoDeepL::t('Queue processed.')],
                'cleared'      => ['success', ModoDeepL::t('Finished jobs removed.')],
                'running_reset'=> ['success', ModoDeepL::t('Running jobs reset.')],
                'retried'      => ['success', ModoDeepL::t('Job queued again.')],
                'csrf'         => ['error', ModoDeepL::t('Invalid security token. Please try again.')],
                'capability'   => ['error', ModoDeepL::t('You do not have permission to perform this action.')],
                'invalid'      => ['error', ModoDeepL::t('Invalid request.')],
                'no_key'       => ['warning', ModoDeepL::t('Add a DeepL API key first.')],
                'no_targets'   => ['warning', ModoDeepL::t('No target languages configured.')],
            ];

            [$type, $text] = $map[$message] ?? ['info', ModoDeepL::t('Action completed.')];
            $detail = self::getString('mdl_detail');
            if ($detail !== '') {
                $text .= ' ' . $detail;
            }

            $pageId = self::getInt('mdl_page');
            $html = '<div class="mdl-notice mdl-notice--' . ModoDeepL::e($type) . '">' . ModoDeepL::e($text);
            if ($pageId > 0) {
                $html .= ' <a href="' . ModoDeepL::e(ModoDeepL::adminUrl('page-edit.php?id=' . $pageId)) . '">'
                    . ModoDeepL::e(ModoDeepL::t('Edit page')) . '</a>';
            }
            $html .= '</div>';

            return $html;
        }

        private static function renderSettings(): void
        {
            $available = ModoDeepL::availableLanguages();
            $targets = ModoDeepL::targetLanguages();
            $hasKey = ModoDeepL_Client::configured();
            $endpointHost = ModoDeepL_Client::endpointHost();
            $plan = ModoDeepL::opt('plan', 'free');
            $source = ModoDeepL::opt('source_lang', 'auto');
            $formality = ModoDeepL::opt('formality', 'default');
            ?>
            <form method="post" action="<?= ModoDeepL::e(ModoDeepL::adminUrl('plugins.php?id=' . ModoDeepL::ID)) ?>" class="mdl-form">
                <?= self::csrfField() ?>
                <input type="hidden" name="mdl_action" value="settings">
                <input type="hidden" name="mdl_tab" value="settings">

                <?php if (!$hasKey): ?>
                    <div class="mdl-notice mdl-notice--warning"><?= ModoDeepL::e(ModoDeepL::t('api_key_missing')) ?></div>
                <?php endif; ?>

                <section class="mdl-card">
                    <h2 class="mdl-card__title"><?= ModoDeepL::e(ModoDeepL::t('api_section')) ?></h2>
                    <p class="mdl-help-text"><?= ModoDeepL::e(ModoDeepL::t('api_key_help')) ?></p>

                    <div class="form-group">
                        <label class="form-label" for="mdl-api-key"><?= ModoDeepL::e(ModoDeepL::t('api_key')) ?></label>
                        <input class="form-control" type="password" id="mdl-api-key" name="api_key" value=""
                               autocomplete="new-password" spellcheck="false"
                               placeholder="<?= ModoDeepL::e($hasKey ? ModoDeepL::t('api_key_placeholder_saved') : 'xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx:fx') ?>">
                        <div class="mdl-key-state <?= $hasKey ? 'is-ok' : 'is-missing' ?>">
                            <?= ModoDeepL::e($hasKey ? ModoDeepL::t('api_key_saved') : ModoDeepL::t('api_key_missing')) ?>
                        </div>
                        <label class="form-check mdl-check">
                            <input type="checkbox" name="api_key_remove" value="1">
                            <span><?= ModoDeepL::e(ModoDeepL::t('api_key_remove')) ?></span>
                        </label>
                        <small class="mdl-help-text"><?= ModoDeepL::e(ModoDeepL::t('api_key_never_shown')) ?></small>
                    </div>

                    <div class="mdl-grid-2">
                        <div class="form-group">
                            <label class="form-label" for="mdl-plan"><?= ModoDeepL::e(ModoDeepL::t('plan')) ?></label>
                            <select class="form-control" id="mdl-plan" name="plan">
                                <option value="free"<?= $plan === 'free' ? ' selected' : '' ?>><?= ModoDeepL::e(ModoDeepL::t('plan_free')) ?></option>
                                <option value="pro"<?= $plan === 'pro' ? ' selected' : '' ?>><?= ModoDeepL::e(ModoDeepL::t('plan_pro')) ?></option>
                            </select>
                            <small class="mdl-help-text"><?= ModoDeepL::e(ModoDeepL::t('plan_help')) ?></small>
                        </div>
                        <div class="form-group">
                            <label class="form-label"><?= ModoDeepL::e(ModoDeepL::t('endpoint')) ?></label>
                            <div class="mdl-readonly">
                                <?= $endpointHost !== '' ? '<code>' . ModoDeepL::e($endpointHost) . '</code>' : ModoDeepL::e(ModoDeepL::t('not_configured')) ?>
                            </div>
                            <small class="mdl-help-text"><?= ModoDeepL::e(ModoDeepL::t('endpoint_help')) ?></small>
                        </div>
                    </div>
                </section>

                <section class="mdl-card">
                    <h2 class="mdl-card__title"><?= ModoDeepL::e(ModoDeepL::t('language_section')) ?></h2>

                    <div class="form-group">
                        <label class="form-label" for="mdl-source-lang"><?= ModoDeepL::e(ModoDeepL::t('source_lang')) ?></label>
                        <select class="form-control" id="mdl-source-lang" name="source_lang">
                            <option value="auto"<?= $source === 'auto' ? ' selected' : '' ?>><?= ModoDeepL::e(ModoDeepL::t('source_auto')) ?></option>
                            <?php foreach ($available as $code => $name): ?>
                                <option value="<?= ModoDeepL::e((string)$code) ?>"<?= $source === (string)$code ? ' selected' : '' ?>>
                                    <?= ModoDeepL::e((string)$name) ?> (<?= ModoDeepL::e(strtoupper((string)$code)) ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <small class="mdl-help-text"><?= ModoDeepL::e(ModoDeepL::t('source_help')) ?></small>
                    </div>

                    <div class="form-group">
                        <label class="form-label"><?= ModoDeepL::e(ModoDeepL::t('target_langs')) ?></label>
                        <div class="mdl-check-grid">
                            <?php foreach ($available as $code => $name): ?>
                                <label class="form-check mdl-check">
                                    <input type="checkbox" name="target_langs[]" value="<?= ModoDeepL::e((string)$code) ?>"<?= in_array((string)$code, $targets, true) ? ' checked' : '' ?>>
                                    <span><?= ModoDeepL::e((string)$name) ?> (<?= ModoDeepL::e(strtoupper((string)$code)) ?>)</span>
                                </label>
                            <?php endforeach; ?>
                        </div>
                        <small class="mdl-help-text"><?= ModoDeepL::e(ModoDeepL::t('target_langs_help')) ?></small>
                    </div>

                    <div class="mdl-grid-2">
                        <div class="form-group">
                            <label class="form-label" for="mdl-formality"><?= ModoDeepL::e(ModoDeepL::t('formality')) ?></label>
                            <select class="form-control" id="mdl-formality" name="formality">
                                <?php
                                $formalityOptions = [
                                    'default'     => 'formality_default',
                                    'more'        => 'formality_more',
                                    'less'        => 'formality_less',
                                    'prefer_more' => 'formality_prefer_more',
                                    'prefer_less' => 'formality_prefer_less',
                                ];
                                foreach ($formalityOptions as $value => $labelKey):
                                    ?>
                                    <option value="<?= ModoDeepL::e($value) ?>"<?= $formality === $value ? ' selected' : '' ?>>
                                        <?= ModoDeepL::e(ModoDeepL::t($labelKey)) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <small class="mdl-help-text"><?= ModoDeepL::e(ModoDeepL::t('formality_help')) ?></small>
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="mdl-glossary"><?= ModoDeepL::e(ModoDeepL::t('glossary_id')) ?></label>
                            <input class="form-control" type="text" id="mdl-glossary" name="glossary_id" value="<?= ModoDeepL::e(ModoDeepL::opt('glossary_id')) ?>" spellcheck="false">
                            <small class="mdl-help-text"><?= ModoDeepL::e(ModoDeepL::t('glossary_help')) ?></small>
                        </div>
                    </div>
                </section>

                <section class="mdl-card">
                    <h2 class="mdl-card__title"><?= ModoDeepL::e(ModoDeepL::t('automation_section')) ?></h2>

                    <label class="form-check mdl-check">
                        <input type="checkbox" name="auto_translate_on_save" value="1"<?= ModoDeepL::bool('auto_translate_on_save') ? ' checked' : '' ?>>
                        <span><?= ModoDeepL::e(ModoDeepL::t('auto_translate')) ?></span>
                    </label>
                    <small class="mdl-help-text"><?= ModoDeepL::e(ModoDeepL::t('auto_translate_help')) ?></small>

                    <div class="mdl-grid-2">
                        <div class="form-group">
                            <label class="form-label" for="mdl-max-chars"><?= ModoDeepL::e(ModoDeepL::t('max_chars')) ?></label>
                            <input class="form-control" type="number" min="1000" max="100000" step="1000" id="mdl-max-chars" name="max_chars" value="<?= (int)ModoDeepL::int('max_chars', 50000) ?>">
                            <small class="mdl-help-text"><?= ModoDeepL::e(ModoDeepL::t('max_chars_help')) ?></small>
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="mdl-timeout"><?= ModoDeepL::e(ModoDeepL::t('timeout')) ?></label>
                            <input class="form-control" type="number" min="5" max="120" step="1" id="mdl-timeout" name="timeout" value="<?= (int)ModoDeepL::int('timeout', 20) ?>">
                            <small class="mdl-help-text"><?= ModoDeepL::e(ModoDeepL::t('timeout_help')) ?></small>
                        </div>
                    </div>
                </section>

                <button type="submit" class="btn btn-primary"><?= ModoDeepL::e(ModoDeepL::t('save_settings')) ?></button>
            </form>
            <?php
        }

        private static function renderTranslate(): void
        {
            $hasKey = ModoDeepL_Client::configured();
            $targets = ModoDeepL::targetLanguages();
            $groups = ModoDeepL_Repo::translationGroups(300);
            ?>
            <section class="mdl-card">
                <h2 class="mdl-card__title"><?= ModoDeepL::e(ModoDeepL::t('translate_title')) ?></h2>
                <p class="mdl-help-text"><?= ModoDeepL::e(ModoDeepL::t('translate_intro')) ?></p>

                <?php if (!$hasKey): ?>
                    <div class="mdl-notice mdl-notice--warning">
                        <?= ModoDeepL::e(ModoDeepL::t('api_key_missing')) ?>
                        <a href="<?= ModoDeepL::e(ModoDeepL::adminUrl('plugins.php?id=' . ModoDeepL::ID . '&mdl_tab=settings')) ?>"><?= ModoDeepL::e(ModoDeepL::t('tab_settings')) ?></a>
                    </div>
                <?php endif; ?>
                <?php if ($targets === []): ?>
                    <div class="mdl-notice mdl-notice--warning">
                        <?= ModoDeepL::e(ModoDeepL::t('no_targets')) ?>
                        <a href="<?= ModoDeepL::e(ModoDeepL::adminUrl('plugins.php?id=' . ModoDeepL::ID . '&mdl_tab=settings')) ?>"><?= ModoDeepL::e(ModoDeepL::t('tab_settings')) ?></a>
                    </div>
                <?php endif; ?>

                <?php if ($groups === []): ?>
                    <div class="mdl-empty"><?= ModoDeepL::e(ModoDeepL::t('no_missing')) ?></div>
                <?php else: ?>
                    <form method="post" action="<?= ModoDeepL::e(ModoDeepL::adminUrl('plugins.php?id=' . ModoDeepL::ID)) ?>">
                        <?= self::csrfField() ?>
                        <input type="hidden" name="mdl_action" value="translate_tab">
                        <input type="hidden" name="mdl_tab" value="translate">

                        <div class="mdl-table-wrap">
                            <table class="mdl-table">
                                <thead>
                                    <tr>
                                        <th class="mdl-col-check"><input type="checkbox" id="mdl-select-all" aria-label="<?= ModoDeepL::e(ModoDeepL::t('select_all')) ?>"></th>
                                        <th><?= ModoDeepL::e(ModoDeepL::t('source_page')) ?></th>
                                        <th><?= ModoDeepL::e(ModoDeepL::t('existing')) ?></th>
                                        <th><?= ModoDeepL::e(ModoDeepL::t('missing')) ?></th>
                                        <th><?= ModoDeepL::e(ModoDeepL::t('actions')) ?></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($groups as $group): ?>
                                        <?php
                                        $source = $group['source'];
                                        $sourceId = (int)($source['id'] ?? 0);
                                        $sourceLang = (string)($source['lang'] ?? '');
                                        ?>
                                        <tr>
                                            <td class="mdl-col-check">
                                                <input class="mdl-row-check" type="checkbox" name="bulk[]" value="<?= $sourceId ?>" aria-label="<?= ModoDeepL::e((string)($source['title'] ?? '')) ?>">
                                            </td>
                                            <td>
                                                <a class="mdl-title-link" href="<?= ModoDeepL::e(ModoDeepL::adminUrl('page-edit.php?id=' . $sourceId)) ?>">
                                                    <?= ModoDeepL::e((string)($source['title'] ?? ('#' . $sourceId))) ?>
                                                </a>
                                                <div class="mdl-meta">
                                                    <span class="mdl-badge mdl-badge--lang"><?= ModoDeepL::e(strtoupper($sourceLang)) ?></span>
                                                    <span class="mdl-badge"><?= ModoDeepL::e((string)($source['type'] ?? 'page')) ?></span>
                                                    <span class="mdl-badge mdl-badge--<?= ModoDeepL::e(self::statusClass((string)($source['status'] ?? 'draft'))) ?>"><?= ModoDeepL::e(self::statusLabel((string)($source['status'] ?? 'draft'))) ?></span>
                                                </div>
                                            </td>
                                            <td>
                                                <div class="mdl-pills">
                                                    <?php foreach ($group['pages'] as $code => $translation): ?>
                                                        <a class="mdl-pill<?= (string)$code === $sourceLang ? ' is-current' : '' ?>"
                                                           href="<?= ModoDeepL::e(ModoDeepL::adminUrl('page-edit.php?id=' . (int)$translation['id'])) ?>"
                                                           title="<?= ModoDeepL::e((string)($translation['title'] ?? '')) ?>">
                                                            <?= ModoDeepL::e(strtoupper((string)$code)) ?>
                                                            <span class="mdl-dot mdl-dot--<?= ModoDeepL::e(self::statusClass((string)($translation['status'] ?? 'draft'))) ?>"></span>
                                                        </a>
                                                    <?php endforeach; ?>
                                                </div>
                                            </td>
                                            <td>
                                                <div class="mdl-pills">
                                                    <?php foreach ($group['missing'] as $code): ?>
                                                        <span class="mdl-badge mdl-badge--missing"><?= ModoDeepL::e(strtoupper($code)) ?></span>
                                                    <?php endforeach; ?>
                                                </div>
                                            </td>
                                            <td>
                                                <?php if ($group['missing'] !== []): ?>
                                                    <div class="mdl-inline-action">
                                                        <select class="form-control mdl-inline-select" name="target_<?= $sourceId ?>" aria-label="<?= ModoDeepL::e(ModoDeepL::t('target_lang')) ?>">
                                                            <?php foreach ($group['missing'] as $code): ?>
                                                                <option value="<?= ModoDeepL::e($code) ?>"><?= ModoDeepL::e(strtoupper($code)) ?> – <?= ModoDeepL::e(ModoDeepL::languageName($code)) ?></option>
                                                            <?php endforeach; ?>
                                                        </select>
                                                        <button type="submit" class="btn btn-primary" name="translate_one" value="<?= $sourceId ?>"<?= $hasKey ? '' : ' disabled' ?>>
                                                            <?= ModoDeepL::e(ModoDeepL::t('translate_now')) ?>
                                                        </button>
                                                    </div>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>

                        <div class="mdl-form-footer">
                            <button type="submit" class="btn btn-secondary" name="bulk_queue" value="1"
                                    data-confirm="<?= ModoDeepL::e(ModoDeepL::t('queue_selected_confirm')) ?>"<?= $hasKey ? '' : ' disabled' ?>>
                                <?= ModoDeepL::e(ModoDeepL::t('queue_selected')) ?>
                            </button>
                            <span class="mdl-help-text"><?= ModoDeepL::e(ModoDeepL::t('limit_note')) ?></span>
                        </div>
                    </form>
                <?php endif; ?>
            </section>
            <?php
        }

        private static function renderJobs(): void
        {
            $counts = ModoDeepL_Repo::jobCounts();
            $jobs = ModoDeepL_Repo::recentJobs(100);
            $finished = $counts['done'] + $counts['error'];
            $hasKey = ModoDeepL_Client::configured();
            ?>
            <section class="mdl-card">
                <h2 class="mdl-card__title"><?= ModoDeepL::e(ModoDeepL::t('jobs_title')) ?></h2>
                <p class="mdl-help-text"><?= ModoDeepL::e(ModoDeepL::t('jobs_intro')) ?></p>

                <?php if (!$hasKey): ?>
                    <div class="mdl-notice mdl-notice--warning">
                        <?= ModoDeepL::e(ModoDeepL::t('api_key_missing')) ?>
                        <a href="<?= ModoDeepL::e(ModoDeepL::adminUrl('plugins.php?id=' . ModoDeepL::ID . '&mdl_tab=settings')) ?>"><?= ModoDeepL::e(ModoDeepL::t('tab_settings')) ?></a>
                    </div>
                <?php endif; ?>

                <div class="mdl-stats">
                    <div class="mdl-stat"><span class="mdl-stat__value"><?= (int)$counts['queued'] ?></span><span class="mdl-stat__label"><?= ModoDeepL::e(ModoDeepL::t('status_queued')) ?></span></div>
                    <div class="mdl-stat"><span class="mdl-stat__value"><?= (int)$counts['running'] ?></span><span class="mdl-stat__label"><?= ModoDeepL::e(ModoDeepL::t('status_running')) ?></span></div>
                    <div class="mdl-stat"><span class="mdl-stat__value"><?= (int)$counts['done'] ?></span><span class="mdl-stat__label"><?= ModoDeepL::e(ModoDeepL::t('status_done')) ?></span></div>
                    <div class="mdl-stat"><span class="mdl-stat__value"><?= (int)$counts['error'] ?></span><span class="mdl-stat__label"><?= ModoDeepL::e(ModoDeepL::t('status_error')) ?></span></div>
                </div>

                <div class="mdl-actions">
                    <form method="post" action="<?= ModoDeepL::e(ModoDeepL::adminUrl('plugins.php?id=' . ModoDeepL::ID)) ?>">
                        <?= self::csrfField() ?>
                        <input type="hidden" name="mdl_action" value="process_queue">
                        <input type="hidden" name="mdl_tab" value="jobs">
                        <button type="submit" class="btn btn-primary"<?= $hasKey && $counts['queued'] > 0 ? '' : ' disabled' ?>>
                            <?= ModoDeepL::e(ModoDeepL::t('process_queue')) ?>
                        </button>
                    </form>
                    <form method="post" action="<?= ModoDeepL::e(ModoDeepL::adminUrl('plugins.php?id=' . ModoDeepL::ID)) ?>">
                        <?= self::csrfField() ?>
                        <input type="hidden" name="mdl_action" value="clear_jobs">
                        <input type="hidden" name="mdl_tab" value="jobs">
                        <button type="submit" class="btn btn-secondary" data-confirm="<?= ModoDeepL::e(ModoDeepL::t('clear_finished_confirm')) ?>"<?= $finished > 0 ? '' : ' disabled' ?>>
                            <?= ModoDeepL::e(ModoDeepL::t('clear_finished')) ?>
                        </button>
                    </form>
                    <form method="post" action="<?= ModoDeepL::e(ModoDeepL::adminUrl('plugins.php?id=' . ModoDeepL::ID)) ?>">
                        <?= self::csrfField() ?>
                        <input type="hidden" name="mdl_action" value="reset_running">
                        <input type="hidden" name="mdl_tab" value="jobs">
                        <button type="submit" class="btn btn-secondary" data-confirm="<?= ModoDeepL::e(ModoDeepL::t('reset_running_confirm')) ?>"<?= $counts['running'] > 0 ? '' : ' disabled' ?>>
                            <?= ModoDeepL::e(ModoDeepL::t('reset_running')) ?>
                        </button>
                    </form>
                </div>

                <div class="mdl-cron">
                    <label class="form-label" for="mdl-cron-url"><?= ModoDeepL::e(ModoDeepL::t('cron')) ?></label>
                    <div class="mdl-cron__row">
                        <input class="form-control" type="text" id="mdl-cron-url" value="<?= ModoDeepL::e(ModoDeepL::cronUrl()) ?>" readonly>
                        <button type="button" class="btn btn-secondary" data-copy="#mdl-cron-url"><?= ModoDeepL::e(ModoDeepL::t('copy')) ?></button>
                    </div>
                    <small class="mdl-help-text"><?= ModoDeepL::e(ModoDeepL::t('cron_help')) ?></small>
                </div>

                <?php if ($jobs === []): ?>
                    <div class="mdl-empty"><?= ModoDeepL::e(ModoDeepL::t('no_jobs')) ?></div>
                <?php else: ?>
                    <div class="mdl-table-wrap">
                        <table class="mdl-table">
                            <thead>
                                <tr>
                                    <th>#</th>
                                    <th><?= ModoDeepL::e(ModoDeepL::t('job_source')) ?></th>
                                    <th><?= ModoDeepL::e(ModoDeepL::t('job_target')) ?></th>
                                    <th><?= ModoDeepL::e(ModoDeepL::t('job_status')) ?></th>
                                    <th><?= ModoDeepL::e(ModoDeepL::t('job_chars')) ?></th>
                                    <th><?= ModoDeepL::e(ModoDeepL::t('job_created')) ?></th>
                                    <th><?= ModoDeepL::e(ModoDeepL::t('job_error')) ?></th>
                                    <th><?= ModoDeepL::e(ModoDeepL::t('job_actions')) ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($jobs as $job): ?>
                                    <?php
                                    $jobId = (int)($job['id'] ?? 0);
                                    $status = (string)($job['status'] ?? 'queued');
                                    $sourceId = (int)($job['source_page_id'] ?? 0);
                                    $targetPageId = (int)($job['target_page_id'] ?? 0);
                                    $errorText = (string)($job['error'] ?? '');
                                    ?>
                                    <tr>
                                        <td><?= $jobId ?></td>
                                        <td>
                                            <?php if ($sourceId > 0): ?>
                                                <a class="mdl-title-link" href="<?= ModoDeepL::e(ModoDeepL::adminUrl('page-edit.php?id=' . $sourceId)) ?>">
                                                    <?= ModoDeepL::e((string)($job['source_title'] ?? ('#' . $sourceId))) ?>
                                                </a>
                                                <div class="mdl-meta">
                                                    <span class="mdl-badge"><?= ModoDeepL::e(strtoupper((string)(($job['source_lang'] ?? '') !== '' ? $job['source_lang'] : ($job['source_page_lang'] ?? '')))) ?></span>
                                                </div>
                                            <?php else: ?>
                                                #<?= $sourceId ?>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <span class="mdl-badge mdl-badge--lang"><?= ModoDeepL::e(strtoupper((string)($job['target_lang'] ?? ''))) ?></span>
                                            <?php if ($targetPageId > 0): ?>
                                                <div class="mdl-meta">
                                                    <a href="<?= ModoDeepL::e(ModoDeepL::adminUrl('page-edit.php?id=' . $targetPageId)) ?>"><?= ModoDeepL::e((string)($job['target_title'] ?? ('#' . $targetPageId))) ?></a>
                                                </div>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <span class="mdl-status mdl-status--<?= ModoDeepL::e(self::statusClass($status)) ?>"><?= ModoDeepL::e(self::statusLabel($status)) ?></span>
                                        </td>
                                        <td><?= (int)($job['chars'] ?? 0) ?></td>
                                        <td class="mdl-nowrap"><?= ModoDeepL::e(self::formatDate((string)($job['created_at'] ?? ''))) ?></td>
                                        <td class="mdl-error-cell">
                                            <?php if ($errorText !== ''): ?>
                                                <span title="<?= ModoDeepL::e($errorText) ?>"><?= ModoDeepL::e(self::truncate($errorText, 120)) ?></span>
                                            <?php else: ?>
                                                <span class="mdl-muted">—</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php if ($status === 'error'): ?>
                                                <form method="post" action="<?= ModoDeepL::e(ModoDeepL::adminUrl('plugins.php?id=' . ModoDeepL::ID)) ?>" class="mdl-inline-form">
                                                    <?= self::csrfField() ?>
                                                    <input type="hidden" name="mdl_action" value="retry_job">
                                                    <input type="hidden" name="mdl_tab" value="jobs">
                                                    <input type="hidden" name="job_id" value="<?= $jobId ?>">
                                                    <button type="submit" class="btn btn-secondary"><?= ModoDeepL::e(ModoDeepL::t('retry')) ?></button>
                                                </form>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </section>
            <?php
        }

        private static function renderHelp(): void
        {
            ?>
            <section class="mdl-card mdl-help">
                <h2 class="mdl-card__title"><?= ModoDeepL::e(ModoDeepL::t('help_title')) ?></h2>
                <p><?= ModoDeepL::e(ModoDeepL::t('help_intro')) ?></p>

                <h3><?= ModoDeepL::e(ModoDeepL::t('help_setup_title')) ?></h3>
                <ol>
                    <li><?= ModoDeepL::e(ModoDeepL::t('help_setup_1')) ?></li>
                    <li><?= ModoDeepL::e(ModoDeepL::t('help_setup_2')) ?></li>
                    <li><?= ModoDeepL::e(ModoDeepL::t('help_setup_3')) ?></li>
                </ol>

                <h3><?= ModoDeepL::e(ModoDeepL::t('help_editor_title')) ?></h3>
                <p><?= ModoDeepL::e(ModoDeepL::t('help_editor_text')) ?></p>

                <h3><?= ModoDeepL::e(ModoDeepL::t('help_queue_title')) ?></h3>
                <p><?= ModoDeepL::e(ModoDeepL::t('help_queue_text')) ?></p>
                <pre class="mdl-code">curl -s "<?= ModoDeepL::e(ModoDeepL::cronUrl()) ?>"</pre>

                <h3><?= ModoDeepL::e(ModoDeepL::t('help_security_title')) ?></h3>
                <p><?= ModoDeepL::e(ModoDeepL::t('help_security_text')) ?></p>

                <h3><?= ModoDeepL::e(ModoDeepL::t('help_api_title')) ?></h3>
                <p><?= ModoDeepL::e(ModoDeepL::t('help_api_text')) ?></p>

                <h3><?= ModoDeepL::e(ModoDeepL::t('help_limits_title')) ?></h3>
                <ul>
                    <li><?= ModoDeepL::e(ModoDeepL::t('help_limits_1')) ?></li>
                    <li><?= ModoDeepL::e(ModoDeepL::t('help_limits_2')) ?></li>
                    <li><?= ModoDeepL::e(ModoDeepL::t('help_limits_3')) ?></li>
                    <li><?= ModoDeepL::e(ModoDeepL::t('help_limits_4')) ?></li>
                </ul>
            </section>
            <?php
        }

        // ---------------------------------------------------------------------
        // Editor panel & save hook
        // ---------------------------------------------------------------------

        public static function renderEditorPanel(int $pageId): void
        {
            if (!class_exists('\Core\Auth') || !\Core\Auth::can('manage_pages')) {
                return;
            }

            $flash = self::pullEditorFlash();

            if ($pageId <= 0) {
                ?>
                <div class="card mdl-editor-card" id="modo-deepl-editor">
                    <h3 class="mdl-editor-card__title"><?= ModoDeepL::e(ModoDeepL::t('editor_title')) ?></h3>
                    <?= self::editorNoticeHtml($flash) ?>
                    <p class="mdl-help-text"><?= ModoDeepL::e(ModoDeepL::t('editor_save_first')) ?></p>
                </div>
                <?php
                return;
            }

            $page = ModoDeepL_Repo::findPage($pageId);
            if (!$page) {
                return;
            }

            $lang = (string)($page['lang'] ?? '');
            $group = (string)($page['translation_group'] ?? '');
            $translations = ModoDeepL_Repo::translationsInGroup($group);
            $targets = ModoDeepL::targetLanguages();
            $missing = [];
            foreach ($targets as $target) {
                if ($target !== $lang && !isset($translations[$target])) {
                    $missing[] = $target;
                }
            }

            $hasKey = ModoDeepL_Client::configured();
            $settingsUrl = ModoDeepL::adminUrl('plugins.php?id=' . ModoDeepL::ID . '&mdl_tab=settings');
            ?>
            <div class="card mdl-editor-card" id="modo-deepl-editor">
                <h3 class="mdl-editor-card__title"><?= ModoDeepL::e(ModoDeepL::t('editor_title')) ?></h3>
                <?= self::editorNoticeHtml($flash) ?>

                <div class="mdl-meta mdl-meta--block">
                    <span><?= ModoDeepL::e(ModoDeepL::t('editor_current_lang')) ?>:
                        <strong><?= ModoDeepL::e(strtoupper($lang)) ?></strong> (<?= ModoDeepL::e(ModoDeepL::languageName($lang)) ?>)
                    </span>
                    <?php if ($group !== ''): ?>
                        <span><?= ModoDeepL::e(ModoDeepL::t('editor_group')) ?>: <code><?= ModoDeepL::e($group) ?></code></span>
                    <?php endif; ?>
                </div>

                <?php if ($translations !== []): ?>
                    <div class="mdl-field">
                        <span class="form-label"><?= ModoDeepL::e(ModoDeepL::t('editor_existing')) ?></span>
                        <div class="mdl-pills">
                            <?php foreach ($translations as $code => $translation): ?>
                                <a class="mdl-pill<?= (string)$code === $lang ? ' is-current' : '' ?>"
                                   href="<?= ModoDeepL::e(ModoDeepL::adminUrl('page-edit.php?id=' . (int)$translation['id'])) ?>">
                                    <?= ModoDeepL::e(strtoupper((string)$code)) ?>
                                    <span class="mdl-dot mdl-dot--<?= ModoDeepL::e(self::statusClass((string)($translation['status'] ?? 'draft'))) ?>"></span>
                                </a>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php endif; ?>

                <?php if ($targets === []): ?>
                    <div class="mdl-notice mdl-notice--warning">
                        <?= ModoDeepL::e(ModoDeepL::t('no_targets')) ?>
                        <a href="<?= ModoDeepL::e($settingsUrl) ?>"><?= ModoDeepL::e(ModoDeepL::t('tab_settings')) ?></a>
                    </div>
                <?php elseif ($missing === []): ?>
                    <div class="mdl-notice mdl-notice--success"><?= ModoDeepL::e(ModoDeepL::t('editor_no_missing')) ?></div>
                <?php else: ?>
                    <?php if (!$hasKey): ?>
                        <div class="mdl-notice mdl-notice--warning">
                            <?= ModoDeepL::e(ModoDeepL::t('editor_no_key')) ?>
                            <a href="<?= ModoDeepL::e($settingsUrl) ?>"><?= ModoDeepL::e(ModoDeepL::t('tab_settings')) ?></a>
                        </div>
                    <?php endif; ?>

                    <div class="mdl-field">
                        <label class="form-label" for="modo-deepl-target"><?= ModoDeepL::e(ModoDeepL::t('editor_target')) ?></label>
                        <select class="form-control" id="modo-deepl-target" name="modo_deepl_target_lang">
                            <?php foreach ($missing as $code): ?>
                                <option value="<?= ModoDeepL::e($code) ?>"><?= ModoDeepL::e(strtoupper($code)) ?> – <?= ModoDeepL::e(ModoDeepL::languageName($code)) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <button type="submit" class="btn btn-primary mdl-editor-card__button" name="modo_deepl_translate" value="1"<?= $hasKey ? '' : ' disabled' ?>>
                        <?= ModoDeepL::e(ModoDeepL::t('editor_translate')) ?>
                    </button>
                    <p class="mdl-help-text"><?= ModoDeepL::e(ModoDeepL::t('editor_note')) ?></p>
                <?php endif; ?>
            </div>
            <?php
        }

        public static function handlePageSaved(int $pageId): void
        {
            if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
                return;
            }
            if (!class_exists('\Core\Auth') || !\Core\Auth::can('manage_pages')) {
                return;
            }
            if ($pageId <= 0) {
                return;
            }

            $page = ModoDeepL_Repo::findPage($pageId);
            if (!$page) {
                return;
            }

            $explicit = isset($_POST['modo_deepl_translate'])
                && is_scalar($_POST['modo_deepl_translate'])
                && (string)$_POST['modo_deepl_translate'] === '1';

            if ($explicit) {
                $target = self::postString('modo_deepl_target_lang');
                $pageLang = (string)($page['lang'] ?? '');
                $group = (string)($page['translation_group'] ?? '');

                if ($target === '' || !ModoDeepL::isAvailableLanguage($target)
                    || !in_array($target, ModoDeepL::targetLanguages(), true)) {
                    self::setEditorFlash('error', ModoDeepL::t('err_target_invalid'));
                    return;
                }
                if ($target === $pageLang) {
                    self::setEditorFlash('error', ModoDeepL::t('err_same_language'));
                    return;
                }

                $existing = ModoDeepL_Repo::findTranslation($group, $target);
                if ($existing) {
                    self::setEditorFlash('warning', ModoDeepL::t('err_existing'), (int)$existing['id']);
                    return;
                }
                if (!ModoDeepL_Client::configured()) {
                    self::setEditorFlash('error', ModoDeepL::t('err_api_key'));
                    return;
                }

                $jobId = ModoDeepL_Repo::createJob($pageId, $target, $pageLang, 'running', (int)\Core\Auth::id());
                if ($jobId <= 0) {
                    self::setEditorFlash('error', ModoDeepL::t('err_db'));
                    return;
                }

                try {
                    $result = ModoDeepL::translatePage($pageId, $target, (int)\Core\Auth::id());
                } catch (\Throwable $e) {
                    ModoDeepL::log('Editor translation crashed', ['source_page_id' => $pageId, 'exception' => $e->getMessage()]);
                    $result = ['ok' => false, 'error' => ModoDeepL::t('err_unexpected'), 'page_id' => 0, 'chars' => 0, 'existing_id' => 0];
                }
                ModoDeepL::finishJob($jobId, $result);

                if (!empty($result['ok'])) {
                    self::setEditorFlash('success', sprintf(ModoDeepL::t('Draft created: #%d'), (int)$result['page_id']), (int)$result['page_id']);
                    return;
                }
                if ((int)($result['existing_id'] ?? 0) > 0) {
                    self::setEditorFlash('warning', ModoDeepL::t('err_existing'), (int)$result['existing_id']);
                    return;
                }

                self::setEditorFlash('error', self::truncate((string)($result['error'] ?? ModoDeepL::t('err_unexpected')), 300));
                return;
            }

            if (!ModoDeepL::bool('auto_translate_on_save') || !ModoDeepL_Client::configured()) {
                return;
            }

            $pageLang = (string)($page['lang'] ?? '');
            $queued = 0;
            foreach (ModoDeepL::targetLanguages() as $target) {
                if ($target === $pageLang) {
                    continue;
                }
                $result = ModoDeepL::queueJob($pageId, $target, (int)\Core\Auth::id());
                if (!empty($result['ok'])) {
                    $queued++;
                }
            }

            if ($queued > 0) {
                self::setEditorFlash('info', sprintf(ModoDeepL::t('Queued translation jobs: %d'), $queued));
            }
        }

        private static function missingTargetsForSource(int $sourceId): array
        {
            $page = ModoDeepL_Repo::findPage($sourceId);
            if (!$page) {
                return [];
            }

            $sourceLang = (string)($page['lang'] ?? '');
            $group = (string)($page['translation_group'] ?? '');
            $translations = ModoDeepL_Repo::translationsInGroup($group);

            $missing = [];
            foreach (ModoDeepL::targetLanguages() as $target) {
                if ($target !== $sourceLang && !isset($translations[$target])) {
                    $missing[] = $target;
                }
            }

            return $missing;
        }

        /** @param array<string,mixed>|null $flash */
        private static function editorNoticeHtml(?array $flash): string
        {
            if (!$flash) {
                return '';
            }

            $type = in_array((string)($flash['type'] ?? 'info'), ['success', 'error', 'warning', 'info'], true)
                ? (string)$flash['type']
                : 'info';
            $message = (string)($flash['message'] ?? '');
            $pageId = (int)($flash['page'] ?? 0);
            if ($message === '') {
                return '';
            }

            $html = '<div class="mdl-notice mdl-notice--' . ModoDeepL::e($type) . '">' . ModoDeepL::e($message);
            if ($pageId > 0) {
                $html .= ' <a href="' . ModoDeepL::e(ModoDeepL::adminUrl('page-edit.php?id=' . $pageId)) . '">'
                    . ModoDeepL::e(ModoDeepL::t('Edit page')) . '</a>';
            }
            $html .= '</div>';

            return $html;
        }

        private static function setEditorFlash(string $type, string $message, int $pageId = 0): void
        {
            $_SESSION['mdl_editor_flash'] = [
                'type'    => $type,
                'message' => self::truncate($message, 300),
                'page'    => $pageId,
            ];
        }

        /** @return array<string,mixed>|null */
        private static function pullEditorFlash(): ?array
        {
            $flash = $_SESSION['mdl_editor_flash'] ?? null;
            unset($_SESSION['mdl_editor_flash']);

            return is_array($flash) ? $flash : null;
        }

        // ---------------------------------------------------------------------
        // Assets
        // ---------------------------------------------------------------------

        public static function headAssets(): void
        {
            $script = basename((string)($_SERVER['PHP_SELF'] ?? ''));
            $isPlugin = $script === 'plugins.php' && self::getString('id') === ModoDeepL::ID;
            $isEditor = $script === 'page-edit.php';

            if (!$isPlugin && !$isEditor) {
                return;
            }

            echo '<link rel="stylesheet" href="' . ModoDeepL::e(ModoDeepL::assetUrl('admin.css')) . '">' . PHP_EOL;
        }

        public static function footerAssets(): void
        {
            $script = basename((string)($_SERVER['PHP_SELF'] ?? ''));
            $isPlugin = $script === 'plugins.php' && self::getString('id') === ModoDeepL::ID;
            $isEditor = $script === 'page-edit.php';

            if (!$isPlugin && !$isEditor) {
                return;
            }

            $strings = json_encode([
                'copied'  => ModoDeepL::t('Copied'),
                'confirm' => ModoDeepL::t('Are you sure?'),
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

            echo '<script>window.ModoDeepLAdmin=' . $strings . ';</script>' . PHP_EOL;
            echo '<script src="' . ModoDeepL::e(ModoDeepL::assetUrl('admin.js')) . '" defer></script>' . PHP_EOL;
        }

        // ---------------------------------------------------------------------
        // Small helpers
        // ---------------------------------------------------------------------

        private static function csrfField(): string
        {
            $token = class_exists('\Core\Security') ? \Core\Security::generateCsrfToken() : '';
            return '<input type="hidden" name="csrf_token" value="' . ModoDeepL::e($token) . '">';
        }

        private static function postString(string $key, string $default = ''): string
        {
            if (!isset($_POST[$key]) || !is_scalar($_POST[$key])) {
                return $default;
            }
            return trim((string)$_POST[$key]);
        }

        private static function getString(string $key, string $default = ''): string
        {
            if (!isset($_GET[$key]) || !is_scalar($_GET[$key])) {
                return $default;
            }
            return trim((string)$_GET[$key]);
        }

        private static function getInt(string $key, int $default = 0): int
        {
            if (!isset($_GET[$key]) || !is_scalar($_GET[$key])) {
                return $default;
            }
            return (int)$_GET[$key];
        }

        private static function statusLabel(string $status): string
        {
            return match ($status) {
                'draft'      => ModoDeepL::t('status_draft'),
                'published'  => ModoDeepL::t('status_published'),
                'queued'     => ModoDeepL::t('status_queued'),
                'running'    => ModoDeepL::t('status_running'),
                'done'       => ModoDeepL::t('status_done'),
                'error'      => ModoDeepL::t('status_error'),
                default      => ucfirst($status),
            };
        }

        private static function statusClass(string $status): string
        {
            return in_array($status, ['draft', 'published', 'queued', 'running', 'done', 'error'], true)
                ? $status
                : 'draft';
        }

        private static function formatDate(string $value): string
        {
            if ($value === '') {
                return '—';
            }
            $timestamp = strtotime($value);
            return $timestamp !== false ? date('Y-m-d H:i', $timestamp) : $value;
        }

        private static function truncate(string $value, int $length): string
        {
            if ($length <= 0) {
                return '';
            }
            if (function_exists('mb_strlen') && function_exists('mb_substr')) {
                return mb_strlen($value, 'UTF-8') > $length
                    ? mb_substr($value, 0, $length, 'UTF-8') . '…'
                    : $value;
            }
            return strlen($value) > $length ? substr($value, 0, $length) . '...' : $value;
        }
    }
}

if (class_exists('ModoDeepL')) {
    ModoDeepL::init();
}
