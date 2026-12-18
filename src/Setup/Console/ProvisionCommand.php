<?php

declare(strict_types=1);

namespace Thallo\Core\Setup\Console;

use Thallo\Core\Content\Blocks\StarterBlockTypeSeeder;
use Thallo\Core\Content\Blocks\StarterBlockTypeSync;
use Thallo\Core\Providers\CoreServiceProvider;
use Thallo\Core\Setup\AdminBundlePublisher;
use Thallo\Core\Setup\UpdaterInstaller;
use Thallo\Core\Updater\OperationStore;
use Thallo\Core\Updater\Paths as UpdaterPaths;
use Glueful\Queue\RestartSignal;
use Glueful\Cache\CacheStore;
use Glueful\Routing\RouteCache;
use Thallo\Core\Setup\ApiReferencePublisher;
use Thallo\Core\Setup\UpgradeCaches;
use Thallo\Contracts\Style\StyleArtifactCompiler;
use Thallo\Core\Content\Console\ConvertSettingsCommand;
use Thallo\Core\Content\Style\Conversion\DecisionsFile;
use Thallo\Core\Content\Style\Conversion\SettingsConversion;
use Thallo\Contracts\Style\StyleCompileFailed;
use Thallo\Core\Setup\CapabilityAdoption;
use Thallo\Core\Setup\CapabilityAdoptionCaptureFailed;
use Thallo\Core\Setup\DefaultLanguage;
use Thallo\Core\Setup\FrameworkProvisionInstaller;
use Thallo\Core\Setup\ProvisionInstaller;
use Thallo\Core\Setup\CapabilityProvisioning;
use Thallo\Core\Setup\InstallRoleGrants;
use Thallo\Core\Setup\SetupService;
use Thallo\Core\Setup\Doctor\Check;
use Thallo\Core\Setup\Doctor\Doctor;
use Thallo\Core\Setup\PgsqlDatabaseConfigFactory;
use Glueful\Bootstrap\ApplicationContext;
use Glueful\Console\BaseCommand;
use Glueful\Extensions\ExtensionManager;
use Glueful\Installer\DatabaseConfig;
use Glueful\Installer\EnvWriter;
use Glueful\Installer\InstallOptions;
use Glueful\Installer\InstallResult;
use Glueful\Installer\InstallStep;
use Glueful\Security\RandomStringGenerator;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Psr\Container\ContainerInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Thallo\Tenancy\System\SystemFlags;

use function base_path;

#[AsCommand(
    name: 'thallo:provision',
    description: 'Configure the database + security keys and run migrations (Layer 1; no admin)',
)]
final class ProvisionCommand extends BaseCommand
{
    /** @param string|null $envPath Override the .env location (tests); null = <base>/.env. */
    private readonly ProvisionInstaller $installer;

    /** Why adopting failed after the migrations ran, for the operator; null when it didn't. */
    private ?string $adoptionFailure = null;

    public function __construct(
        ?ContainerInterface $container = null,
        ?ApplicationContext $context = null,
        private readonly ?string $envPath = null,
        ?ProvisionInstaller $installer = null,
    ) {
        parent::__construct($container, $context);
        $this->installer = $installer ?? new FrameworkProvisionInstaller();
    }

    /**
     * The schema-changing part of provision (feature activation spec §7.3a): capture upgrade-adoption
     * eligibility on the database being installed against, before anything migrates it; run the
     * installer (connection test, .env, keys, migrations); then adopt exactly what was captured.
     * An interrupted run keeps its capture, so the retry applies it. Adopting that fails after the
     * migrations ran is reported (adoptionFailure()) rather than thrown: the migrations stand, the
     * capture is kept for the retry, and the rest of provision still runs.
     *
     * @throws CapabilityAdoptionCaptureFailed when an existing database can't be inspected
     */
    public function installWithAdoption(string $basePath, InstallOptions $options): InstallResult
    {
        $this->adoptionFailure = null;
        $adoption = $this->getContainer()->get(CapabilityAdoption::class);
        $adoption->capture($options->database);
        $result = $this->installer->run($basePath, $this->getContext(), $options);
        if ($result->ok) {
            $this->publishGeneratedKeys($basePath . '/.env');
            try {
                $adoption->run();
            } catch (\Throwable $e) {
                $this->adoptionFailure = 'Provision migrated the database, but keeping your capabilities as they '
                    . "were failed ({$e->getMessage()}). Nothing was lost: run php glueful thallo:provision again "
                    . 'to finish.';
            }
        }
        return $result;
    }

    /**
     * Hands the running process the keys the installer just generated into .env. The framework
     * Installer publishes only the database settings it writes, so on a fresh install every later
     * step of this provision still saw an empty APP_KEY: the docs sync's scheduled jobs were stored
     * unsigned, and every later scheduler run refused them. A key the process already has stays.
     */
    private function publishGeneratedKeys(string $envPath): void
    {
        if (!is_file($envPath)) {
            return;
        }
        $env = new EnvWriter($envPath);
        $published = false;
        foreach (['APP_KEY', 'TOKEN_SALT', 'JWT_KEY'] as $key) {
            $current = $_ENV[$key] ?? getenv($key);
            $value = $env->get($key);
            if ((is_string($current) && $current !== '') || $value === null || $value === '') {
                continue;
            }
            $_ENV[$key] = $value;
            $_SERVER[$key] = $value;
            putenv($key . '=' . $value);
            $published = true;
        }
        if ($published) {
            foreach (['app', 'encryption', 'session'] as $config) {
                $this->getContext()->forgetConfig($config);
            }
        }
    }

    /** Why adopting failed in the last installWithAdoption(), or null. */
    public function adoptionFailure(): ?string
    {
        return $this->adoptionFailure;
    }

    protected function configure(): void
    {
        $this->addOption(
            'force',
            null,
            InputOption::VALUE_NONE,
            'Regenerate keys / rewrite .env / re-run pending migrations',
        );
        foreach (['db-host', 'db-port', 'db-name', 'db-user', 'db-password', 'db-schema', 'db-sslmode'] as $opt) {
            $this->addOption($opt, null, InputOption::VALUE_REQUIRED, "Override {$opt}");
        }
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $basePath = base_path($this->getContext());
        $factory = new PgsqlDatabaseConfigFactory();

        // 1. Pre-prompt environment checks (read-only; no .env mutation). The doctor is not told
        //    which theme is chosen, so a theme the site may not use cannot stop an update.
        foreach (self::doctor($basePath)->preflight() as $check) {
            if ($check->status === Check::FAIL) {
                $this->error("Preflight failed ({$check->name}): {$check->message}");
                return self::FAILURE;
            }
        }

        $quiet = !$this->isInteractive();
        $env = new EnvWriter($this->envPath ?? $basePath . '/.env');

        // 2. Build the pgsql DatabaseConfig (engine is fixed; never prompted).
        //    Interactive + a .env that already holds real values: ONE confirmation screen; a
        //    "no" re-prompts with those values prefilled. Otherwise the plain prompts.
        $fromEnv = $this->fromEnvWithOverrides($factory, $env, $input);
        if ($quiet) {
            $database = $fromEnv;
        } elseif ($factory->isProvided($fromEnv) && $this->confirmSettings($fromEnv)) {
            $database = $fromEnv;
        } else {
            $database = $this->promptForCredentials(
                $factory,
                $input,
                $factory->isProvided($fromEnv) ? $fromEnv : null,
            );
        }

        // Presence is tracked separately from the value: --db-password="" or a
        // present-but-empty .env line means "none" (trust-auth), which validates;
        // interactive mode always asks, so the answer is always provided.
        $passwordProvided = !$quiet
            || $input->getOption('db-password') !== null
            || $factory->passwordProvidedInEnv($env);

        // 3. Validate — fail LOUDLY before the Installer touches anything.
        $missing = $factory->requiredFieldErrors($database, $passwordProvided);
        if ($missing !== []) {
            $this->error('Missing/invalid database settings: ' . implode(', ', $missing)
                . ($quiet ? ' — set DB_PGSQL_* in .env or pass --db-* options.' : '.'));
            return self::FAILURE;
        }

        // 4. Capture adoption eligibility, hand to the framework Installer (single connection test →
        //    .env → keys → migrate), then adopt what was captured.
        try {
            $result = $this->installWithAdoption($basePath, new InstallOptions(
                database: $database,
                force: (bool) $input->getOption('force'),
            ));
        } catch (CapabilityAdoptionCaptureFailed $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }

        $this->table(['Step', 'Status', 'Detail'], array_map(
            static fn ($s) => [$s->name, $s->status, $s->message],
            $result->steps,
        ));

        if (!$result->ok) {
            foreach ($result->steps as $step) {
                if ($step->status === InstallStep::FAILED) {
                    $this->error('Provision failed: ' . $step->message);
                    break;
                }
            }
            return self::FAILURE;
        }

        if ($this->adoptionFailure !== null) {
            $this->error($this->adoptionFailure);
        }

        // SETUP_TOKEN gates the unauthenticated first-run POST /admin/setup in production
        // (X-Setup-Token header). Minted here exactly like the other keys: only when empty. Once
        // setup has run it is blanked instead: PHP-FPM may not be able to write .env, this can.
        try {
            $installed = $this->getContainer()->get(SetupService::class)->isInstalled();
        } catch (\Throwable) {
            $installed = false;
        }
        $setupToken = self::ensureSetupToken($env, $installed);

        // Install roles: persist the declared permission catalog and grant superuser (all) and
        // administrator (all but system.config) every row — idempotent, so a pack added on
        // upgrade reaches the install roles on the next provision run.
        try {
            $grants = $this->getContainer()->get(InstallRoleGrants::class)->apply();
            $this->line(sprintf(
                'Install roles granted: superuser +%d, administrator +%d (%d permissions declared).',
                $grants->granted['superuser'] ?? 0,
                $grants->granted['administrator'] ?? 0,
                $grants->declared,
            ));
        } catch (\Throwable $e) {
            $this->warning('Install role grants skipped (' . $e->getMessage() . ').');
        }

        // A feature left preparing (a deploy-time `--prepare`, an interrupted turn-on) finishes in
        // a child process: this process booted before any engine step, so it never verifies one.
        try {
            $this->getContainer()->get(CapabilityProvisioning::class)->syncRows();
            $exit = $this->getContainer()->get(CapabilityProvisioning::class)
                ->resumeOpenActivations(fn (string $line) => $this->line($line));
            if ($exit !== null && $exit !== 0) {
                $this->warning('A feature did not finish turning on — see `php glueful thallo:capabilities:status`.');
            }
        } catch (\Throwable $e) {
            $this->warning('Capabilities not resumed (' . $e->getMessage() . ').');
        }

        // The default language: a real row in Settings › Languages where none is the default yet
        // (an install, or an upgrade from when `en` was only a fallback). Idempotent.
        try {
            $language = $this->getContainer()->get(DefaultLanguage::class)->ensure();
            if ($language !== null) {
                $this->line("Default language: {$language}.");
            }
        } catch (\Throwable $e) {
            $this->warning('Default language skipped (' . $e->getMessage() . ').');
        }

        // Starter block types: seed any the library has that this instance lacks (a starter
        // added on upgrade; an instance that only ever received migration 021's subset), then
        // sync the evolved definitions onto the existing rows — new fields, and the style
        // declaration the settings conversion below and every render rely on. Only once
        // installed — the fresh-install seed runs inside setup — and only single-store: with
        // workspaces on, run `thallo:blocks:seed --all` and `thallo:blocks:sync --all`.
        try {
            $setup = $this->getContainer()->get(SetupService::class);
            $flags = $this->getContainer()->get(SystemFlags::class);
            if ($setup->isInstalled() && !$flags->tenancyEnabled()) {
                $blocks = $this->getContainer()->get(StarterBlockTypeSeeder::class)->seedMissing();
                $synced = $this->getContainer()->get(StarterBlockTypeSync::class)->sync();
                $this->line(sprintf(
                    'Starter block types: created %d, synced %d, unchanged %d.',
                    count($blocks['created']),
                    count($synced['synced']),
                    $synced['unchanged'],
                ));
            } elseif ($setup->isInstalled()) {
                $this->line(
                    'Starter block types: workspaces are on — run `php glueful thallo:blocks:seed --all` '
                        . 'and `php glueful thallo:blocks:sync --all`.',
                );
            }
        } catch (\Throwable $e) {
            $this->warning('Starter block types not seeded (' . $e->getMessage() . ').');
        }

        // The font library (block typeface spec §2.7): Custom's uploads become library families,
        // once per workspace (every workspace, each with its own marker). Never fatal: a run that
        // fails leaves nothing behind, and the next provision tries again.
        try {
            if ($this->getContainer()->get(SetupService::class)->isInstalled()) {
                $fonts = $this->getContainer()->get(\Thallo\Core\Content\Fonts\FontLibraryUpgradeStep::class)->run();
                $this->line(sprintf(
                    'Font library: %d %s checked, %d custom %s moved into the library, %d font %s made public.',
                    $fonts['workspaces'],
                    $fonts['workspaces'] === 1 ? 'workspace' : 'workspaces',
                    $fonts['created'],
                    $fonts['created'] === 1 ? 'font' : 'fonts',
                    $fonts['published'],
                    $fonts['published'] === 1 ? 'file' : 'files',
                ));
            }
        } catch (\Throwable $e) {
            $this->warning('Custom fonts not moved into the font library (' . $e->getMessage()
                . ') — run php glueful thallo:provision again.');
        }

        // API keys bound before keys carried their own binding (sites with workspaces on): copy each
        // recorded binding onto its key. A key not yet copied is refused, so this only restores
        // access. Never fatal: the next provision tries again.
        try {
            if ($this->getContainer()->get(SetupService::class)->isInstalled()) {
                $keys = $this->getContainer()
                    ->get(\Thallo\Tenancy\ApiKeyBinding\RecordedBindingCopyStep::class)
                    ->run();
                if ($keys['skipped'] === null) {
                    $this->line(sprintf(
                        'API key workspaces: %d copied onto their keys, %d records of revoked or removed keys dropped.',
                        $keys['copied'],
                        $keys['dropped'],
                    ));
                    foreach ($keys['kept'] as $keyUuid => $reason) {
                        $this->warning("API key {$keyUuid} keeps refusing requests: {$reason}. "
                            . 'Create a new key for its workspace and revoke this one.');
                    }
                }
            }
        } catch (\Throwable $e) {
            $this->warning('API key workspaces not copied (' . $e->getMessage()
                . ') — run php glueful thallo:provision again.');
        }

        // The docs sync's recurring recovery and pruning, in the scheduler's table: it reaches every
        // install on its next provision, where a config/schedule.php entry would reach new ones only.
        // Never fatal: the next provision tries again.
        try {
            $schedule = $this->getContainer()->get(\Thallo\Core\Content\DocsSync\DocsSyncScheduleStep::class)->run();
            if ($schedule['skipped'] !== null) {
                $this->warning($schedule['skipped']);
            } else {
                $this->line(
                    'Docs sync: recovery and pruning scheduled (' . implode(', ', $schedule['registered']) . ').',
                );
            }
        } catch (\Throwable $e) {
            $this->warning('Docs sync recovery and pruning not scheduled (' . $e->getMessage()
                . ') — run php glueful thallo:provision again.');
        }

        // A theme live without a save (RENDER_THEME, a deploy, a workspace that is new or back) gets its
        // blocks, and the schedule keeps doing so. Never fatal: a conflict is named, the rest goes on.
        try {
            $schedule = $this->getContainer()->get(\Thallo\Core\Content\Blocks\Theme\ThemeBlocksScheduleStep::class)
                ->run();
            if ($schedule['skipped'] !== null) {
                $this->warning($schedule['skipped']);
            }
            $repairs = $this->getContainer()->get(\Thallo\Contracts\ThemeBlocks\ThemeBlockRepairs::class);
            foreach ($repairs->everywhere() as $workspace => $result) {
                $where = $workspace === '' ? '' : " in workspace {$workspace}";
                if ($result->added !== [] || $result->changed !== []) {
                    $this->line("Theme blocks{$where}: " . implode(', ', [...$result->added, ...$result->changed])
                        . ' brought from the theme ' . $result->theme . '.');
                }
                foreach ($result->conflicts as $conflict) {
                    $this->warning("Theme block {$conflict['block']}{$where} not brought: {$conflict['why']}");
                }
                if ($result->skipped === 'failed') {
                    $this->warning("Theme blocks{$where} not repaired ({$result->error}) — the schedule tries again.");
                }
                if ($result->skipped === 'busy') {
                    $this->warning("Theme blocks{$where} not repaired: a theme change was running — the schedule "
                        . 'tries again.');
                }
                if ($result->waiting) {
                    $this->warning("Theme blocks{$where} wait for a block migration that runs or has failed: "
                        . 'finish it in Settings › Block types.');
                }
            }
        } catch (\Throwable $e) {
            $this->warning('Theme blocks not repaired (' . $e->getMessage()
                . ') — run php glueful thallo:provision again.');
        }

        // Production boot refuses live extension discovery, so the compiled extension cache
        // must exist before the next `php glueful` call — rebuild it from the provisioned state.
        try {
            $this->getContainer()->get(ExtensionManager::class)->writeCacheNow();
            $this->line('Extension cache rebuilt.');
        } catch (\Throwable $e) {
            $this->warning(
                'Extension cache not rebuilt (' . $e->getMessage() . ') — run `php glueful extensions:cache`.',
            );
        }

        // A package Thallo requires that is missing from the enabled list is put back.
        try {
            $this->getContainer()->get(CapabilityProvisioning::class)
                ->repairRequiredProviders(fn (string $line) => $this->line($line));
        } catch (\Throwable $e) {
            $this->warning('Required packages not checked (' . $e->getMessage() . ').');
        }

        // The admin bundle ships in core/resources/admin and is served from there by PHP; a copy
        // is PUBLISHED into public/admin so the web server serves the assets from disk (and no
        // operator has to route /admin/* to PHP). Refreshed on every provision.
        $published = (new AdminBundlePublisher())->publish(
            CoreServiceProvider::corePath('resources/admin'),
            $basePath . '/public/admin',
        );
        if ($published === null) {
            $this->warning(
                'Admin bundle not published: core/resources/admin holds no build (dev checkout without `pnpm build`?).',
            );
        } else {
            $this->line(sprintf(
                'Admin bundle published to public/admin (%d files, %d stale removed).',
                $published['published'],
                $published['removed'],
            ));
        }

        // Updating from the admin (docs/upgrading.md): the runner and the guard are installed into
        // the site only while THALLO_ADMIN_UPDATES is on, and refreshed when core ships newer copies.
        try {
            $store = new OperationStore(new UpdaterPaths($basePath), static fn (): int => time());
            $operation = $store->current();
            $installer = new UpdaterInstaller();
            $enabled = (bool) config($this->getContext(), 'thallo.admin_updates.enabled', false);
            $resources = CoreServiceProvider::corePath('resources/updater');
            $result = $installer->sync($basePath, $resources, $enabled, $operation);
            if ($result === 'installed-first') {
                // Workers started before the guard hold no admission lock: ask them to restart through it.
                $this->getService(RestartSignal::class)->signal(time());
                $this->line('Update runner: installed-first. Where PHP-FPM runs as this same user (simple mode),');
                $this->line('nothing else is needed. Where it runs as another user, restart PHP-FPM (or Apache),');
                $this->line('every queue worker and every long-running job, then run:');
                $this->line('php bin/thallo-updater confirm-restart --yes');
            } else {
                $this->line('Update runner: ' . $result . '.');
            }
            $included = $enabled ? $installer->includeGuard($basePath) : [];
            if ($included !== []) {
                $this->line('Update guard: now included by ' . implode(' and ', $included) . '.');
            }
        } catch (\Throwable $e) {
            $this->warning('Update runner skipped (' . $e->getMessage() . ').');
        }

        // The API reference (/api-docs) is generated from this install's live routes, so it
        // reflects its enabled capabilities and the operator's own routes; refreshed on every
        // provision, exactly what `php glueful generate:openapi -f --ui` writes. Never fatal: an
        // install without its reference is still an install.
        try {
            $reference = (new ApiReferencePublisher())->publish($this->getContext());
            $this->line(sprintf(
                'API reference generated: %s and %s.',
                str_replace($basePath . '/', '', $reference['spec']),
                str_replace($basePath . '/', '', $reference['ui']),
            ));
        } catch (\Throwable $e) {
            $this->warning(
                'API reference not generated (' . $e->getMessage()
                    . ') — run `php glueful generate:openapi -f --ui`.',
            );
        }

        // Settings conversion (visual builder spec §7.4): provision runs the converter only when
        // the preflight is clean — a single unresolved diagnostic stops provision here, before the
        // style artifact and cache steps, with the report path and the decisions file to fill.
        try {
            $conversion = $this->container->get(SettingsConversion::class);
            $blocked = $conversion->blockedBy();
            if ($blocked !== null) {
                $this->error("Provision stopped: a block type migration is in progress ({$blocked}).");
                return self::FAILURE;
            }
            $decisionsPath = $basePath . '/' . ConvertSettingsCommand::DEFAULT_DECISIONS;
            $evaluation = $conversion->evaluate(DecisionsFile::load(is_file($decisionsPath) ? $decisionsPath : null));
            if ($evaluation['pending'] > 0) {
                $reportPath = SettingsConversion::reportPath($evaluation, $basePath);
                $evaluation['report']->write($reportPath);
                if ($evaluation['unresolved'] > 0) {
                    $this->error(sprintf(
                        'Provision stopped: %d unresolved settings conversion diagnostics. Review %s, record '
                            . 'decisions in %s, then run provision again.',
                        $evaluation['unresolved'],
                        $reportPath,
                        $decisionsPath,
                    ));
                    return self::FAILURE;
                }
                $result = $conversion->apply($evaluation);
                if ($result['changed'] !== []) {
                    $this->error(sprintf(
                        'Provision stopped: %d documents changed during conversion; run provision again.',
                        count($result['changed']),
                    ));
                    return self::FAILURE;
                }
                $this->line(sprintf(
                    'Settings conversion: %d documents converted (report %s).',
                    $result['converted'],
                    $reportPath,
                ));
                // Kept where moving them is not proven to draw the same: listed, never blocking.
                $retained = $evaluation['report']->counts()['retained'] ?? 0;
                if ($retained > 0) {
                    $this->warning(sprintf(
                        'Settings conversion: %d block fields kept where moving them could change a page; '
                            . 'the report lists each with its reason.',
                        $retained,
                    ));
                }
                foreach (SettingsConversion::keptDefinitionLines($result['kept_definitions']) as $line) {
                    $this->warning('Settings conversion: ' . $line);
                }
            }
        } catch (\Throwable $e) {
            $this->error('Provision stopped: settings conversion failed (' . $e->getMessage() . ').');
            return self::FAILURE;
        }

        // The compiled style artifact (visual builder spec §2.4) is compiled here, before any page
        // links it. Fatal: a vocabulary that cannot compile must not go live; the previous artifact
        // stays on disk and keeps serving the pages already in browsers.
        if ($this->container->has(StyleArtifactCompiler::class)) {
            try {
                $hash = $this->container->get(StyleArtifactCompiler::class)->compile();
                $this->line("Style artifact compiled: storage/cache/style/settings-{$hash}.css.");
            } catch (StyleCompileFailed $e) {
                $this->error('Provision failed: ' . $e->getMessage());
                return self::FAILURE;
            }
        }

        // The upgrade is `composer update && thallo:provision`, so provision drops what outlives a
        // release: the compiled route table and the rendered pages. Never fatal.
        try {
            $cleared = (new UpgradeCaches(
                $this->getService(RouteCache::class),
                $this->getService(CacheStore::class),
                $this->getService(ApplicationContext::class)->getBasePath() . '/storage/cache/twig',
                $this->getService(ApplicationContext::class)->getBasePath() . '/storage/cache/container',
            ))->clear();
            $this->line('Caches cleared: ' . implode(', ', $cleared) . '.');
        } catch (\Throwable $e) {
            $this->warning(
                'Caches not cleared (' . $e->getMessage()
                    . ') — run `php glueful route:cache:clear && php glueful render:cache:clear`.',
            );
        }

        // Postgres is fixed; the password is never shown.
        $this->success(sprintf(
            'Database configured: %s:%d/%s (migrations applied).',
            $database->host,
            $database->port,
            $database->database,
        ));
        if (!$installed) {
            $this->line('Next: create the first admin');
            foreach (self::nextSteps($env->get('BASE_URL'), $setupToken) as $step) {
                $this->line('  ' . $step);
            }
            $this->line('  (The link carries this install\'s SETUP_TOKEN; re-run provision to print it again.)');
            if (($warning = self::baseUrlWarning($env->get('BASE_URL'))) !== null) {
                $this->warning($warning);
            }
        }
        // The checks that need the site (is the web server serving public/, do the PHP-served
        // paths reach PHP) run again now that .env holds the BASE_URL: on a fresh install the
        // preflight ran before it existed. Said here, under the link the operator opens next.
        foreach (self::closingWarnings(self::doctor($basePath)) as $warning) {
            $this->warning($warning);
        }
        $this->line('');
        if ($this->adoptionFailure !== null) {
            $this->error($this->adoptionFailure);
            return self::FAILURE;
        }
        return self::SUCCESS;
    }

    private static function doctor(string $basePath): Doctor
    {
        return new Doctor(
            $basePath,
            PHP_VERSION,
            get_loaded_extensions(),
            environment: Doctor::applicationEnvironment(),
            updating: true,
        );
    }

    /** @return list<string> the closing checks' warnings, once the install's .env is written */
    public static function closingWarnings(Doctor $doctor): array
    {
        return self::warningsIn($doctor->preflight());
    }

    /**
     * @param list<Check> $checks
     * @return list<string>
     */
    public static function warningsIn(array $checks): array
    {
        $warnings = [];
        foreach ($checks as $check) {
            if ($check->status === Check::WARN) {
                $warnings[] = "{$check->name}: {$check->message}";
            }
        }
        return $warnings;
    }

    /**
     * Mint SETUP_TOKEN when .env has none — the same rule the framework Installer applies to
     * APP_KEY/JWT_KEY/TOKEN_SALT (generated when empty, never overwritten). Once setup has run
     * ($installed) the token has no use: blank it, mint nothing, and answer null.
     */
    public static function ensureSetupToken(EnvWriter $env, bool $installed = false): ?string
    {
        $current = (string) ($env->get('SETUP_TOKEN') ?? '');
        if ($installed) {
            if ($current !== '') {
                $env->set('SETUP_TOKEN', '');
            }
            return null;
        }
        if ($current !== '') {
            return $current;
        }
        $token = RandomStringGenerator::generate(40);
        $env->set('SETUP_TOKEN', $token);

        return $token;
    }

    /**
     * The two ways to create the first admin, browser first: a CMS operator expects a setup
     * screen, and /admin/setup is that screen; the CLI command is the scripted alternative.
     *
     * @return list<string>
     */
    public static function nextSteps(?string $baseUrl, ?string $setupToken = null): array
    {
        $origin = rtrim(trim((string) $baseUrl), '/');
        if ($origin === '') {
            $origin = 'http://localhost:8000';
        }
        $link = $origin . '/admin/setup';
        if ($setupToken !== null && $setupToken !== '') {
            $link .= '?' . \Thallo\Core\Http\Controllers\SetupController::TOKEN_QUERY_PARAM
                . '=' . rawurlencode($setupToken);
        }

        return [
            '1. In your browser (recommended): ' . $link,
            '2. Or from this terminal:          php glueful thallo:create-admin',
        ];
    }

    /**
     * The setup link is built from BASE_URL, which on a fresh server is often still the local
     * default. Said plainly, so the operator does not send a link nobody else can open.
     */
    public static function baseUrlWarning(?string $baseUrl): ?string
    {
        $host = strtolower((string) parse_url(trim((string) $baseUrl), PHP_URL_HOST));
        $local = $host === '' || $host === 'localhost' || $host === '0.0.0.0' || $host === '::1'
            || str_starts_with($host, '127.') || str_ends_with($host, '.localhost') || $host === '[::1]';
        if (!$local) {
            return null;
        }

        return 'BASE_URL is ' . (trim((string) $baseUrl) === '' ? 'not set' : trim((string) $baseUrl))
            . ', so the link above only opens on this machine. On a server, set BASE_URL in .env to the '
            . 'site\'s real address and re-run provision to print the link again.';
    }

    /** Env-derived config with any explicit --db-* option taking precedence. */
    private function fromEnvWithOverrides(
        PgsqlDatabaseConfigFactory $factory,
        EnvWriter $env,
        InputInterface $input,
    ): DatabaseConfig {
        $base = $factory->fromEnv($env);
        $portOpt = $input->getOption('db-port');
        $port = $portOpt === null
            ? $base->port
            : (ctype_digit((string) $portOpt) ? (int) $portOpt : 0); // non-numeric => 0 => fails validation

        return $factory->fromInput(
            (string) ($input->getOption('db-host') ?? $base->host),
            $port,
            (string) ($input->getOption('db-name') ?? $base->database),
            (string) ($input->getOption('db-user') ?? $base->username),
            (string) ($input->getOption('db-password') ?? $base->password),
            $input->getOption('db-schema') ?? $base->schema,
            $input->getOption('db-sslmode') ?? $base->sslMode,
        );
    }

    /** Show the settings .env already holds and ask once. The password is never echoed. */
    private function confirmSettings(DatabaseConfig $config): bool
    {
        $this->line('Database settings found in .env:');
        $this->table(['Setting', 'Value'], [
            ['Host', $config->host],
            ['Port', (string) $config->port],
            ['Database', $config->database],
            ['User', $config->username],
            ['Password', $config->password === '' ? '(none — trust auth)' : str_repeat('•', 8)],
            ['Schema', $config->schema ?? 'public'],
            ['SSL mode', $config->sslMode ?? 'prefer'],
        ]);

        return $this->confirm('Use these settings? (No = review each one)', true);
    }

    /**
     * Ask for each field. With $defaults (declined confirmation) every prompt is prefilled from
     * .env, so changing one field is Enter through the rest; the password prompt keeps the
     * stored one when left empty.
     */
    private function promptForCredentials(
        PgsqlDatabaseConfigFactory $factory,
        InputInterface $input,
        ?DatabaseConfig $defaults = null,
    ): DatabaseConfig {
        $opt = static fn (string $name, ?string $fallback): ?string => $input->getOption($name) ?? $fallback;

        $host = $this->ask('Postgres host', (string) $opt('db-host', $defaults?->host ?? 'localhost'));
        $port = (int) $this->ask(
            'Postgres port',
            (string) $opt('db-port', $defaults !== null ? (string) $defaults->port : '5432'),
        );
        $database = $this->ask('Database name', (string) $opt('db-name', $defaults?->database ?? ''));
        $username = $this->ask('Database user', (string) $opt('db-user', $defaults?->username ?? ''));
        $password = $defaults === null
            ? $this->secret('Database password')
            : $this->secretOrKeep(
                'Database password (leave empty to keep the current one)',
                $defaults->password,
            );
        $schema = $this->ask('Schema', (string) $opt('db-schema', $defaults?->schema ?? 'public'));
        $sslMode = $this->ask(
            'SSL mode (disable/prefer/require)',
            (string) $opt('db-sslmode', $defaults?->sslMode ?? 'prefer'),
        );

        return $factory->fromInput($host, $port, $database, $username, $password, $schema, $sslMode);
    }

    private function secretOrKeep(string $question, string $current): string
    {
        try {
            $entered = $this->secret($question);
        } catch (\RuntimeException) {
            return $current; // empty/cancelled hidden input keeps the stored password
        }

        return $entered === '' ? $current : $entered;
    }
}
