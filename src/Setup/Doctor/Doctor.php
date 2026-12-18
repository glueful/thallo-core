<?php

declare(strict_types=1);

namespace Thallo\Core\Setup\Doctor;

use Thallo\Contracts\ThemeBlocks\ThemePartsStatus;
use Thallo\Contracts\Themes\ThemeVersionConfirmation;
use Dotenv\Dotenv;
use Dotenv\Exception\InvalidFileException;
use Glueful\Installer\ConnectionTester;
use Glueful\Installer\DatabaseConfig;
use Glueful\Installer\EnvWriter;
use Thallo\Render\Style\CompiledStyleArtifacts;
use Thallo\Render\Style\StyleCompiler;
use Thallo\Render\Style\ThemeVocabulary;
use Thallo\Render\ThemeConfigError;
use Thallo\Render\ThemeLocator;
use Thallo\Render\Themes\Check\ThemeLoadCheck;
use Thallo\Render\Themes\Check\ThemeProblem;
use Thallo\Render\Themes\Store\ThemeResolver;

/**
 * First-run environment checks. Two phases:
 *  - preflight(): no DB credentials needed; runs BEFORE any prompt.
 *  - reachability(): needs a DatabaseConfig; runs after creds exist (or against existing env).
 *
 * Runtime facts (PHP version, loaded extensions, base path) are injected so every branch is
 * unit-testable. `thallo:setup` calls preflight() before prompting; `thallo:doctor` calls both.
 */
final class Doctor
{
    private const MIN_PHP = '8.3.0';
    private const REQUIRED_EXTENSIONS = ['pdo_pgsql'];
    private const THEME_NAME = '/\A[a-z0-9][a-z0-9_-]*\z/i';

    private readonly ThemeResolver $themes;

    /**
     * @param list<string> $loadedExtensions
     * @param (\Closure(string): ?int)|null $httpProbe GET a URL, return the final HTTP status or
     *        null when unreachable; defaults to a short-timeout stream request. Injected for tests.
     * @param ?string $storedTheme the theme chosen on the Appearance page (the raw settings row),
     *        which wins over RENDER_THEME at runtime; empty when none is chosen, null when that is
     *        not known (the database cannot be read, or each workspace chooses its own).
     * @param (\Closure(string): ?string)|null $environment a variable as the running application has
     *        it ({@see applicationEnvironment()}), null when it has none; without this, `.env` alone
     *        is read.
     * @param list<string>|null $workspaceThemes with workspaces on, the theme each has chosen, empty
     *        for one that has chosen none; null when they are off or cannot be read.
     * @param bool $updating whether provision asks: what only $environment makes a failure is then a
     *        warning.
     */
    public function __construct(
        private readonly string $basePath,
        private readonly string $phpVersion,
        private readonly array $loadedExtensions,
        private readonly ?\Closure $httpProbe = null,
        private readonly ?string $storedTheme = null,
        private readonly ?\Closure $environment = null,
        private readonly ?array $workspaceThemes = null,
        private readonly bool $updating = false,
        private readonly ?ThemePartsStatus $parts = null,
        ?ThemeVersionConfirmation $confirmations = null,
        /** @var ?\Closure(): array<string,\Thallo\Contracts\ThemeBlocks\RepairResult> by workspace name */
        private readonly ?\Closure $themeBlockRepairs = null,
    ) {
        $this->themes = new ThemeResolver(
            $basePath . '/themes',
            dirname((string) (new \ReflectionClass(ThemeLocator::class))->getFileName(), 2) . '/themes',
            $confirmations === null ? null : $confirmations->isConfirmed(...),
        );
    }

    /** @return list<Check> what keeps a live theme from bringing its blocks, by workspace */
    private function themeBlockChecks(): array
    {
        if ($this->themeBlockRepairs === null) {
            return [];
        }
        try {
            $found = ($this->themeBlockRepairs)();
        } catch (\Throwable $e) {
            return [Check::warn('theme-blocks', 'Could not read what the theme block repair met: ' . $e->getMessage())];
        }
        $checks = [];
        foreach ($found as $workspace => $result) {
            foreach ($result->conflicts as $conflict) {
                $checks[] = Check::warn('theme-blocks', "{$workspace}: the live theme cannot bring "
                    . "{$conflict['block']}. {$conflict['why']} {$conflict['solve']}");
            }
            if ($result->waiting) {
                $checks[] = Check::warn('theme-blocks', "{$workspace}: the live theme's blocks wait for a block "
                    . 'migration that runs or has failed. Finish it in Settings › Block types.');
            }
            if ($result->skipped === 'failed') {
                $checks[] = Check::warn('theme-blocks', "{$workspace}: the live theme's blocks could not be "
                    . "brought: {$result->error}");
            }
        }
        return $checks;
    }

    /**
     * Reads a variable where env() does, and in its order. The application has put `.env` there when
     * it started, except for what the server had set already.
     *
     * @return \Closure(string): ?string
     */
    public static function applicationEnvironment(): \Closure
    {
        return static function (string $key): ?string {
            $value = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);
            return is_string($value) ? $value : null;
        };
    }

    /** @return list<Check> */
    public function preflight(): array
    {
        $checks = [];

        $checks[] = version_compare($this->phpVersion, self::MIN_PHP, '>=')
            ? Check::ok('php', "PHP {$this->phpVersion} (>= " . self::MIN_PHP . ').')
            : Check::fail('php', "PHP {$this->phpVersion} is below the required " . self::MIN_PHP . '.');

        foreach (self::REQUIRED_EXTENSIONS as $ext) {
            $checks[] = in_array($ext, $this->loadedExtensions, true)
                ? Check::ok("ext:{$ext}", "Extension {$ext} loaded.")
                : Check::fail("ext:{$ext}", "Required PHP extension {$ext} is not loaded.");
        }

        $checks[] = $this->envTargetCheck();
        $checks[] = $this->writableStorageCheck();
        $checks[] = $this->logExposureCheck();
        $checks[] = $this->keysCheck();
        $schedule = $this->scheduleCheck();
        if ($schedule !== null) {
            $checks[] = $schedule;
        }
        $environment = $this->environmentCheck();
        // A web server that is not serving public/ fails every path below for that one reason:
        // say it once, and do not send the operator after asset rules.
        $documentRoot = $this->documentRootCheck();
        $servesPublic = $documentRoot === null || $documentRoot->status === Check::OK;
        if ($documentRoot !== null) {
            $checks[] = $documentRoot;
        }
        $assetRouting = $servesPublic ? $this->assetRoutingCheck() : null;
        if ($assetRouting !== null) {
            $checks[] = $assetRouting;
        }
        [$vocabulary, $themeChecks] = $this->themeChecks();
        array_push($checks, ...$themeChecks);
        try {
            foreach ($this->themes->waitingWarnings() as $warning) {
                $checks[] = Check::warn('waiting-theme', $warning);
            }
        } catch (ThemeConfigError $e) {
            $checks[] = Check::warn('waiting-theme', $e->getMessage());
        }
        array_push($checks, ...$this->themeBlockChecks());
        if ($vocabulary !== null) {
            $checks[] = $this->styleArtifactCheck($vocabulary);
        }
        $apiRouting = $servesPublic ? $this->apiRoutingCheck() : null;
        if ($apiRouting !== null) {
            $checks[] = $apiRouting;
        }
        if ($environment !== null) {
            $checks[] = $environment;
        }

        return $checks;
    }

    public function reachability(DatabaseConfig $config, ConnectionTester $tester): Check
    {
        $result = $tester->test($config);

        return $result->ok
            ? Check::ok('database', "Connected to {$config->host}:{$config->port}/{$config->database}.")
            : Check::fail('database', $result->message);
    }

    /**
     * The `.env` we will WRITE must be reachable: if it exists it must be writable; if it does not
     * exist, the project root must be writable AND .env.example must be readable (the framework
     * Installer creates .env from .env.example). "keys present" is intentionally NOT checked here —
     * Layer 1 generates them.
     */
    private function envTargetCheck(): Check
    {
        $env = $this->basePath . '/.env';
        if (is_file($env)) {
            return is_writable($env)
                ? Check::ok('env-target', '.env is writable.')
                : Check::fail('env-target', '.env exists but is not writable.');
        }

        $example = $this->basePath . '/.env.example';
        if (!is_file($example) || !is_readable($example)) {
            return Check::fail('env-target', '.env is absent and .env.example is missing/unreadable.');
        }
        if (!is_writable($this->basePath)) {
            return Check::fail('env-target', 'Project root is not writable; cannot create .env.');
        }

        return Check::ok('env-target', '.env will be created from .env.example.');
    }

    /**
     * `.env.example` ships in production mode; a public BASE_URL still running in development
     * (debug output, API docs, no HTTPS enforcement) is the silent mistake this warns about.
     * Local hosts are fine in any mode. Null when there is no .env to read yet.
     */
    /**
     * Log files under public/ are served to anyone who asks for them. A relative LOG_FILE_PATH once
     * put every request's log in public/storage/logs/ (a web request's working directory is
     * public/); the config now resolves it against the site, but the files it already wrote stay
     * until someone deletes them. A warning, not a failure: this runs inside provision, and a
     * failure would stop an upgrade halfway.
     */
    private function logExposureCheck(): Check
    {
        $public = $this->basePath . '/public';
        $found = [];
        if (is_dir($public)) {
            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($public, \FilesystemIterator::SKIP_DOTS),
            );
            foreach ($files as $file) {
                if ($file->isFile() && str_ends_with(strtolower($file->getFilename()), '.log')) {
                    $found[] = substr($file->getPathname(), strlen($this->basePath) + 1);
                    if (count($found) === 3) {
                        break;
                    }
                }
            }
        }
        if ($found === []) {
            return Check::ok('log-exposure', 'No log files under public/.');
        }
        sort($found);

        return Check::warn(
            'log-exposure',
            'Log files under public/ are served to anyone: ' . implode(', ', $found) . '. Delete them, '
                . 'and remove a relative LOG_FILE_PATH from .env (logs then go to storage/logs/).',
        );
    }

    private function environmentCheck(): ?Check
    {
        $env = $this->basePath . '/.env';
        if (!is_file($env)) {
            return null;
        }

        $writer = new EnvWriter($env);
        $appEnv = (string) ($writer->get('APP_ENV') ?? 'production');
        $host = (string) (parse_url((string) ($writer->get('BASE_URL') ?? ''), PHP_URL_HOST) ?? '');

        if ($appEnv === 'production') {
            return Check::ok('environment', 'Production mode.');
        }
        if ($host === '' || $this->isLocalHost($host)) {
            return Check::ok('environment', "{$appEnv} mode with a local BASE_URL.");
        }

        return Check::warn(
            'environment',
            "APP_ENV={$appEnv} but BASE_URL points at a public host ({$host}) — set APP_ENV=production"
            . ' (php glueful system:production) before going live.',
        );
    }

    /**
     * The web server's document root must be the project's `public/` folder: the front controller
     * (`index.php`) and the admin bundle provision publishes (`public/admin/`) live there. A root
     * left at the project folder, or at a panel's empty default, answers `/` with 403 (a folder
     * with no index file) and `/admin/` with 404, and nginx never hands a request to PHP. Probe the
     * admin on the public BASE_URL. Null when there is no public BASE_URL, the admin is switched
     * off (ADMIN_ENABLED=false, so a 404 there is expected), or the host is unreachable.
     */
    private function documentRootCheck(): ?Check
    {
        $base = $this->publicBaseUrl();
        if ($base === null) {
            return null;
        }
        $enabled = (new EnvWriter($this->basePath . '/.env'))->get('ADMIN_ENABLED');
        if ($enabled !== null && in_array(strtolower(trim((string) $enabled)), ['false', '0', 'off', 'no'], true)) {
            return null;
        }

        $status = ($this->httpProbe ?? self::defaultHttpProbe(...))($base . '/admin/');
        if ($status === null) {
            return null;
        }
        if ($status === 403 || $status === 404) {
            return Check::warn(
                'document-root',
                "{$base}/admin/ answers {$status} — the web server is not serving Thallo's public folder, so "
                . "no request reaches PHP. Point its document root (nginx `root`) at {$this->basePath}/public, "
                . 'then reload it (docs/production.md).',
            );
        }

        return Check::ok('document-root', 'The web server serves the public folder.');
    }

    /**
     * `/theme-assets/*` and `/_thallo/*` are served by PHP, not from disk. A web-server rule that
     * serves every `.css`/`.js`/`.woff2` URL straight from the document root (CloudPanel's and many
     * nginx templates) answers them with 404 and the rendered site and the designer load unstyled.
     * Probe one theme asset on the public BASE_URL; a 404 is that misconfiguration. Null when
     * there is no public BASE_URL to probe or the host is unreachable from here (no verdict).
     */
    private function assetRoutingCheck(): ?Check
    {
        $env = $this->basePath . '/.env';
        if (!is_file($env)) {
            return null;
        }
        $base = rtrim((string) ((new EnvWriter($env))->get('BASE_URL') ?? ''), '/');
        $host = (string) (parse_url($base, PHP_URL_HOST) ?? '');
        if ($host === '' || $this->isLocalHost($host)) {
            return null;
        }

        $url = $base . '/theme-assets/site.css?t=default';
        $status = ($this->httpProbe ?? self::defaultHttpProbe(...))($url);
        if ($status === null) {
            return null;
        }
        if ($status === 404) {
            return Check::warn(
                'asset-routing',
                "{$base}/theme-assets/site.css answers 404 — the web server is serving /theme-assets/* and "
                . '/_thallo/* from disk instead of passing them to PHP; the site and the designer will load '
                . 'unstyled. Add the location rule for those two prefixes above the static-file rule '
                . '(docs/production.md, "PHP-served asset paths (web server)").',
            );
        }

        return Check::ok('asset-routing', 'PHP-served asset paths reach PHP.');
    }

    /**
     * Some API paths end like files — the site's custom stylesheet is the template
     * `/v1/admin/render/templates/custom.css` — and the same static-file rule that breaks the
     * theme assets answers them 404 on GET and 405 on PUT from the web server, so saving the
     * custom CSS fails. The probe is anonymous: a 401 means the request reached the API.
     */
    private function apiRoutingCheck(): ?Check
    {
        $base = $this->publicBaseUrl();
        if ($base === null) {
            return null;
        }

        $status = ($this->httpProbe ?? self::defaultHttpProbe(...))(
            $base . '/v1/admin/render/templates/custom.css?theme=default',
        );
        if ($status === null) {
            return null;
        }
        if ($status === 404 || $status === 405) {
            return Check::warn(
                'api-routing',
                "{$base}/v1/admin/render/templates/custom.css answers {$status} — the web server is serving "
                . 'file-shaped API paths under /v1/ from disk instead of passing them to PHP; saving the site\'s '
                . 'custom CSS fails. Add /v1/ (and /api-docs/) to the PHP-served location rule above the '
                . 'static-file rule (docs/production.md, "PHP-served asset paths (web server)").',
            );
        }

        return Check::ok('api-routing', 'File-shaped API paths reach PHP.');
    }

    /**
     * The theme the site uses must be one it can serve. The Appearance page's choice wins, as it
     * does at runtime (ActiveThemeSource); otherwise `RENDER_THEME` names an app theme under
     * themes/, and absent means the shipped default. With a theme chosen, RENDER_THEME is what the
     * site falls back to, so a problem in it gets a row of its own.
     *
     * @return array{0: ?ThemeVocabulary, 1: list<Check>} the vocabulary of the theme in use when it
     *         loads, and the verdicts
     */
    private function themeChecks(): array
    {
        $envTheme = $this->renderTheme();
        $fromEnv = "RENDER_THEME={$envTheme}";
        if ($this->fromServer('RENDER_THEME')) {
            $fromEnv .= " in the server's environment";
        }
        $chosen = $this->storedTheme;
        if ($chosen === null && $this->workspaceThemes !== null) {
            return $this->workspaceThemeChecks($envTheme, $fromEnv, $this->workspaceThemes);
        }
        if ($chosen === null || $chosen === '') {
            [$vocabulary, $check] = $this->themeCheck('theme-vocabulary', $envTheme, $fromEnv, $chosen !== null);
            if ($this->updating && $check->status === Check::FAIL && !$this->envFileThemeFails($envTheme)) {
                $check = Check::warn($check->name, $check->message);
            }
            return [$vocabulary, [$check]];
        }
        // ThemeLocator serves the default theme in place of one whose folder is not there.
        $missing = preg_match(self::THEME_NAME, $envTheme) === 1 && $envTheme !== 'default'
            && $this->isMissing($envTheme);
        $fallsBackTo = $missing ? 'the default theme' : $fromEnv;
        // A broken choice does not break the site: the runtime logs it and serves RENDER_THEME.
        [$vocabulary, $check] = $this->themeCheck(
            'theme-vocabulary',
            $chosen,
            'chosen on the Appearance page',
            true,
            "the theme chosen on the Appearance page; until it is fixed the site serves {$fallsBackTo}",
        );
        if ($envTheme === $chosen) {
            return [$vocabulary, [$check]];
        }
        $inUse = $check->status === Check::FAIL;
        $idle = " The site uses \"{$chosen}\", and falls back to {$fallsBackTo} if that breaks.";
        if ($missing) {
            return [$vocabulary, [$check, Check::warn(
                'theme-fallback',
                "There is no folder themes/{$envTheme} ({$fromEnv})"
                    . ($inUse ? ', so the site is on the default theme.' : ".{$idle}"),
            )]];
        }
        $fallback = $this->themeCheck('theme-fallback', $envTheme, $fromEnv, $inUse)[1];
        if ($fallback->status === Check::OK) {
            return [$vocabulary, [$check]];
        }
        return [$vocabulary, [
            $check,
            $inUse ? $fallback : Check::warn($fallback->name, $fallback->message . $idle),
        ]];
    }

    /**
     * RENDER_THEME with workspaces on. A workspace uses it when it has chosen no theme, chosen that
     * one, or chosen one the site cannot serve.
     *
     * @param list<string> $chosen
     * @return array{0: ?ThemeVocabulary, 1: list<Check>}
     */
    private function workspaceThemeChecks(string $envTheme, string $fromEnv, array $chosen): array
    {
        $using = 0;
        foreach (array_count_values($chosen) as $name => $workspaces) {
            $name = (string) $name;
            $serves = $name !== '' && $name !== $envTheme
                && $this->themeCheck('theme-vocabulary', $name, '', true)[1]->status !== Check::FAIL;
            $using += $serves ? 0 : $workspaces;
        }
        $usedBy = "{$fromEnv}, used by {$using} workspace" . ($using === 1 ? '' : 's');
        [$vocabulary, $check] = $this->themeCheck(
            'theme-vocabulary',
            $envTheme,
            $fromEnv,
            $using > 0,
            $using > 0 ? $usedBy : null,
        );
        if ($using === 0 && $check->status !== Check::OK) {
            $check = Check::warn($check->name, $check->message . ' No workspace uses it now.');
        }
        return [$vocabulary, [$check]];
    }

    /** A theme whose record is broken is there, and said to be broken. */
    private function isMissing(string $theme): bool
    {
        try {
            return $this->themes->resolve($theme) === null;
        } catch (ThemeConfigError) {
            return false;
        }
    }

    /** Whether provision already stopped on the theme `.env` names, before it read the server's too. */
    private function envFileThemeFails(string $envTheme): bool
    {
        $name = $this->envValue('RENDER_THEME') ?? '';
        $name = $name === '' ? 'default' : $name;
        return $name === $envTheme
            || $this->themeCheck('theme-vocabulary', $name, '', false)[1]->status === Check::FAIL;
    }

    /**
     * @param bool $inUse false when the site may not be using this theme: what only keeps it from
     *        being served is then a warning, so provision never stops on it. A theme without a
     *        usable vocabulary fails either way.
     * @param ?string $source where the name comes from, for a failure; null = $from
     * @return array{0: ?ThemeVocabulary, 1: Check} the vocabulary when the theme is usable
     */
    private function themeCheck(string $row, string $name, string $from, bool $inUse, ?string $source = null): array
    {
        $source ??= $from;
        if ($name === '' && is_dir($this->basePath . '/themes')) {
            // ThemeLocator takes the themes folder itself for the theme.
            $why = 'RENDER_THEME is empty, so the site has no theme to serve. Name a theme in it, or remove it.';
            return [null, $inUse ? Check::fail($row, $why) : Check::warn($row, $why)];
        }
        $name = $name === '' ? 'default' : $name;
        if (preg_match(self::THEME_NAME, $name) !== 1) {
            return [null, Check::fail($row, "\"{$name}\" is not a valid theme name ({$source}).")];
        }
        try {
            $theme = $this->themes->resolve($name);
        } catch (ThemeConfigError $e) {
            return [null, Check::fail($row, "Theme \"{$name}\" cannot be served ({$source}). {$e->getMessage()}")];
        }
        $dir = $theme?->dir;
        if ($dir === null || !is_file($dir . '/theme.json')) {
            $where = $theme?->version === null
                ? "themes/{$name}"
                : substr($theme->dir, strlen($this->basePath) + 1);
            return [null, Check::fail(
                $row,
                "Theme \"{$name}\" has no theme.json at {$where}/theme.json ({$source}).",
            )];
        }
        // An installed version's folder is called by its id.
        $called = $theme->version === null ? null : $name;
        $seeAll = " To see everything: php glueful render:theme:check {$name}";
        $json = json_decode((string) file_get_contents($dir . '/theme.json'), true);
        try {
            $vocabulary = is_array($json)
                ? ThemeVocabulary::fromThemeJson($json, $dir)
                : throw new ThemeConfigError('theme.json is not valid JSON.');
        } catch (\Throwable $e) {
            return [null, Check::fail(
                $row,
                "Theme \"{$name}\" cannot be served ({$source}). " . $e->getMessage() . $seeAll,
            )];
        }
        $load = new ThemeLoadCheck();
        $problems = $load->problems($dir, name: $called);
        // With the page cache off the site can serve a theme whose stylesheets alone are wrong.
        $refused = $this->pageCacheOn() ? $problems : $load->problems($dir, false, $called);
        if ($refused !== []) {
            $why = self::themeProblems($refused) . $seeAll;
            return $inUse
                ? [null, Check::fail($row, "Theme \"{$name}\" cannot be served ({$source}). {$why}")]
                : [$vocabulary, Check::warn($row, "Theme \"{$name}\" ({$from}) cannot be served. {$why}")];
        }
        if ($problems !== []) {
            return [$vocabulary, Check::warn(
                $row,
                "Theme \"{$name}\" ({$from}) is served only while RENDER_CACHE_ENABLED is off. "
                    . self::themeProblems($problems) . $seeAll,
            )];
        }
        $unread = ThemeLoadCheck::unreadable($dir);
        if ($unread !== []) {
            return [$vocabulary, Check::warn(
                $row,
                "Theme \"{$name}\" ({$from}) is served without part of its CSS. " . self::themeProblems($unread)
                    . ' Let the web server read it.' . $seeAll,
            )];
        }
        if ($inUse && $this->parts !== null) {
            try {
                $warning = $this->parts->partsWarning($dir, $name);
            } catch (\Throwable) {
                $warning = 'Could not check the blocks and starter pages.';
            }
            if ($warning !== null) {
                return [$vocabulary, Check::warn($row, "Theme \"{$name}\" ({$from}). {$warning}{$seeAll}")];
            }
        }
        // Nothing breaks, so it is not said of the theme the site only falls back to.
        if ($vocabulary->ignored() !== [] && $row === 'theme-vocabulary') {
            return [$vocabulary, Check::warn(
                $row,
                "Theme \"{$name}\" ({$from}) maps " . implode(', ', $vocabulary->ignored())
                . ' — ignored: brand colours are set in Appearance (custom palette).',
            )];
        }
        return [$vocabulary, Check::ok(
            $row,
            "Theme \"{$name}\" ({$from}) maps the platform vocabulary and its stylesheets build.",
        )];
    }

    /** @param non-empty-list<ThemeProblem> $problems */
    private static function themeProblems(array $problems): string
    {
        $first = $problems[0];
        $more = count($problems) - 1;
        return "{$first->file}:{$first->line} {$first->message}"
            . ($more > 0 ? " (and {$more} more)" : '');
    }

    /** A value in `.env` as the application loads it, so without the comment after it; null when absent. */
    private function envValue(string $key): ?string
    {
        $env = $this->basePath . '/.env';
        if (!is_file($env)) {
            return null;
        }
        try {
            return Dotenv::parse((string) file_get_contents($env))[$key] ?? null;
        } catch (InvalidFileException) {
            // The application cannot load this file either; read the one line.
            return (new EnvWriter($env))->get($key);
        }
    }

    /** Whether the application has a value of its own for this, other than the one in `.env`. */
    private function fromServer(string $key): bool
    {
        $value = $this->environment === null ? null : ($this->environment)($key);
        return $value !== null && $value !== $this->envValue($key);
    }

    /** A variable as the application has it, and from `.env` when it has none. */
    private function appValue(string $key): ?string
    {
        return ($this->environment === null ? null : ($this->environment)($key)) ?? $this->envValue($key);
    }

    /** RENDER_THEME as env() and the render config read it: `null` or `empty` in it leave no name. */
    private function renderTheme(): string
    {
        $value = $this->appValue('RENDER_THEME') ?? 'default';
        return match (strtolower($value)) {
            'false', '(false)', 'null', '(null)', 'empty', '(empty)' => '',
            'true', '(true)' => '1',
            default => $value,
        };
    }

    /** RENDER_CACHE_ENABLED, read as the application's env() and the render config read it. */
    private function pageCacheOn(): bool
    {
        $value = $this->appValue('RENDER_CACHE_ENABLED');

        return $value === null || !in_array(
            strtolower($value),
            ['false', '(false)', 'null', '(null)', 'empty', '(empty)', '0', ''],
            true,
        );
    }

    /**
     * The compiled style artifact (visual builder spec §2.4): provision compiles it before any
     * page links it; until then the first render compiles it lazily, which is a warning, not a
     * failure.
     */
    private function styleArtifactCheck(ThemeVocabulary $vocabulary): Check
    {
        $file = CompiledStyleArtifacts::fileName(StyleCompiler::hash($vocabulary));
        return is_file($this->basePath . '/storage/cache/style/' . $file)
            ? Check::ok('style-artifact', "Compiled style artifact {$file} is published.")
            : Check::warn(
                'style-artifact',
                "Compiled style artifact {$file} is not published yet — run `php glueful thallo:provision`.",
            );
    }

    /** The public BASE_URL to probe, or null when unset or local (nothing to probe). */
    private function publicBaseUrl(): ?string
    {
        $env = $this->basePath . '/.env';
        if (!is_file($env)) {
            return null;
        }
        $base = rtrim((string) ((new EnvWriter($env))->get('BASE_URL') ?? ''), '/');
        $host = (string) (parse_url($base, PHP_URL_HOST) ?? '');
        if ($host === '' || $this->isLocalHost($host)) {
            return null;
        }

        return $base;
    }

    private static function defaultHttpProbe(string $url): ?int
    {
        $context = stream_context_create([
            'http' => ['method' => 'GET', 'timeout' => 4, 'ignore_errors' => true, 'follow_location' => 1],
            'ssl' => ['verify_peer' => true],
        ]);
        $headers = @get_headers($url, true, $context);
        if ($headers === false) {
            return null;
        }
        // With redirects followed, get_headers() reports every status line; the last one is final.
        $status = null;
        foreach ($headers as $key => $value) {
            if (is_int($key) && is_string($value) && preg_match('#^HTTP/\S+\s+(\d{3})#', $value, $m) === 1) {
                $status = (int) $m[1];
            }
        }
        return $status;
    }

    private function isLocalHost(string $host): bool
    {
        $host = strtolower(trim($host, '[]'));

        return in_array($host, ['localhost', '127.0.0.1', '::1', '0.0.0.0'], true)
            || str_ends_with($host, '.localhost')
            || str_ends_with($host, '.local')
            || str_ends_with($host, '.test');
    }

    /**
     * The scheduled jobs Thallo depends on. A site's config/schedule.php is its own copy and replaces
     * the shipped list, so a job added in a release runs only once the site lists it: an upgrade
     * that skipped the Upgrade Notes would otherwise never index search or finish a CDN purge.
     */
    private const REQUIRED_JOBS = [
        'schedules_run',
        'render_availability_purge',
        'search_reconcile',
        'search_reconcile_full',
    ];

    /** Warns when the site's config/schedule.php is missing a job Thallo runs on; null without one. */
    private function scheduleCheck(): ?Check
    {
        $file = $this->basePath . '/config/schedule.php';
        if (!is_file($file)) {
            return null;
        }
        try {
            $config = (static fn (string $path): mixed => require $path)($file);
        } catch (\Throwable) {
            return Check::warn('schedule', 'config/schedule.php could not be read.');
        }
        $names = [];
        foreach ((array) (is_array($config) ? ($config['jobs'] ?? []) : []) as $job) {
            if (is_array($job) && is_string($job['name'] ?? null)) {
                $names[] = $job['name'];
            }
        }
        $missing = array_values(array_diff(self::REQUIRED_JOBS, $names));
        if ($missing === []) {
            return Check::ok('schedule', 'config/schedule.php lists every job Thallo runs on.');
        }
        return Check::warn(
            'schedule',
            'config/schedule.php is missing ' . implode(', ', $missing)
            . '. Copy them from a new site\'s config/schedule.php; until then they never run.',
        );
    }

    private function writableStorageCheck(): Check
    {
        $storage = $this->basePath . '/storage';
        return is_dir($storage) && is_writable($storage)
            ? Check::ok('storage', 'storage/ is writable.')
            : Check::fail('storage', 'storage/ is missing or not writable.');
    }

    /**
     * Security keys are a WARNING when absent, never a hard preflight FAIL — on a fresh checkout
     * they are absent BY DESIGN and `thallo:setup` generates them via the Installer. Standalone
     * `thallo:doctor --strict` promotes this WARN to a failure (a configured-but-keyless install is
     * a real post-setup problem). All three framework keys are checked (TOKEN_SALT included).
     */
    private function keysCheck(): Check
    {
        $env = $this->basePath . '/.env';
        if (!is_file($env)) {
            return Check::warn('keys', 'No .env yet — security keys will be generated by setup.');
        }

        $writer = new EnvWriter($env);
        $missing = [];
        foreach (['APP_KEY', 'TOKEN_SALT', 'JWT_KEY'] as $key) {
            if ((string) ($writer->get($key) ?? '') === '') {
                $missing[] = $key;
            }
        }

        return $missing === []
            ? Check::ok('keys', 'Security keys present.')
            : Check::warn('keys', 'Missing security keys: ' . implode(', ', $missing) . '.');
    }
}
