<?php

declare(strict_types=1);

namespace Thallo\Core\Setup\Console;

use Thallo\Contracts\ThemeBlocks\ThemeBlockRepairs;
use Thallo\Contracts\Capability\CapabilityRegistry;
use Thallo\Contracts\ThemeBlocks\ThemePartsStatus;
use Thallo\Contracts\Themes\ThemeVersionConfirmation;
use Thallo\Core\Setup\Doctor\Check;
use Thallo\Core\Setup\Doctor\Doctor;
use Thallo\Core\Setup\Doctor\UndrawnBlocksCheck;
use Thallo\Core\Settings\GeneralSettings;
use Thallo\Core\Settings\SettingsStore;
use Thallo\Core\Setup\PgsqlDatabaseConfigFactory;
use Glueful\Console\BaseCommand;
use Glueful\Extensions\Contracts\Tenancy\TenantContextRunner;
use Glueful\Installer\ConnectionTester;
use Glueful\Installer\EnvWriter;
use Glueful\Installer\InstallState;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Thallo\Tenancy\Enablement\EnablementStep;
use Thallo\Tenancy\Enablement\TenancyEnablement;
use Thallo\Tenancy\System\SystemFlags;

use function base_path;

#[AsCommand(
    name: 'thallo:doctor',
    description: 'Check that this host can run a Thallo instance (PHP, extensions, paths, database)',
)]
final class DoctorCommand extends BaseCommand
{
    protected function configure(): void
    {
        $this->addOption(
            'strict',
            null,
            InputOption::VALUE_NONE,
            'Treat warnings (e.g. absent security keys) as failures, except undrawn-blocks, which is about content',
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $strict = (bool) $input->getOption('strict');
        $basePath = base_path($this->getContext());
        $environment = Doctor::applicationEnvironment();
        $doctor = new Doctor($basePath, PHP_VERSION, get_loaded_extensions(), environment: $environment);

        // Reachability only when the DB is already configured in .env (best-effort).
        $reachability = null;
        $state = new InstallState($basePath, $this->getContext());
        if ($state->isDatabaseConfigured()) {
            $config = (new PgsqlDatabaseConfigFactory())->fromEnv(new EnvWriter($basePath . '/.env'));
            $reachability = $doctor->reachability($config, new ConnectionTester($this->getContext()));
        }

        // The Appearance page's theme wins over RENDER_THEME at runtime, so check that one when
        // the database can say what it is.
        if ($reachability?->status === Check::OK) {
            $container = $this->getContext()->getContainer();
            $doctor = new Doctor(
                $basePath,
                PHP_VERSION,
                get_loaded_extensions(),
                storedTheme: $this->storedTheme(),
                environment: $environment,
                workspaceThemes: $this->workspaceThemes(),
                confirmations: self::optional($container, ThemeVersionConfirmation::class),
                parts: self::optional($container, ThemePartsStatus::class),
                themeBlockConflicts: $container->has(ThemeBlockRepairs::class)
                    ? static fn (): array => $container->get(ThemeBlockRepairs::class)->conflictsEverywhere()
                    : null,
            );
        }

        $checks = $doctor->preflight();
        if ($reachability !== null) {
            $checks[] = $reachability;
        }
        $workspaces = $reachability?->status === Check::OK ? $this->workspacesCheck() : null;
        if ($workspaces !== null) {
            $checks[] = $workspaces;
        }
        $blocks = $reachability?->status === Check::OK ? $this->blocksCheck() : null;
        if ($blocks !== null) {
            $checks[] = $blocks;
        }
        $declarations = $this->capabilityDeclarationsCheck();
        if ($declarations !== null) {
            $checks[] = $declarations;
        }

        $rows = [];
        $failed = false;
        foreach ($checks as $check) {
            $rows[] = [$this->badge($check->status), $check->name, $check->message];
            // A FAIL always fails; under --strict a WARN (e.g. missing keys) fails too, unless it is about
            // the content.
            $failed = $failed || $check->fails($strict);
        }
        $this->table(['', 'Check', 'Detail'], $rows);

        if ($failed) {
            $this->error('Some checks failed. Resolve them, then run php glueful thallo:provision.');
            return self::FAILURE;
        }

        $this->success('Environment looks healthy.');
        return self::SUCCESS;
    }

    /**
     * The raw stored theme row, empty when there is none. Null when no one theme can be named:
     * before migrations run, when settings cannot be read, or when each workspace has its own.
     */
    /**
     * A service the doctor can do without. One that cannot be built here, as on a fresh install
     * without an encryption key, leaves its rows out: the doctor reports what is wrong, it never
     * dies of it.
     *
     * @template T of object
     * @param class-string<T> $id
     * @return ?T
     */
    private static function optional(\Psr\Container\ContainerInterface $container, string $id): ?object
    {
        try {
            return $container->has($id) ? $container->get($id) : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function storedTheme(): ?string
    {
        try {
            return $this->getService(SystemFlags::class)->tenancyEnabled()
                ? null
                : ($this->getService(GeneralSettings::class)->themeOverride() ?? '');
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * With workspaces on, the raw stored theme of each active one, empty where there is none. Null
     * with them off, or when they cannot be read.
     *
     * @return list<string>|null
     */
    private function workspaceThemes(): ?array
    {
        try {
            if (!$this->getService(SystemFlags::class)->tenancyEnabled()) {
                return null;
            }
            $store = $this->getService(SettingsStore::class);
            $settings = $this->getService(GeneralSettings::class);
            $themes = [];
            try {
                $this->getService(TenantContextRunner::class)->forEachTenant(
                    static function () use ($store, $settings, &$themes): void {
                        // The store keeps what it read for the workspace before.
                        $store->clearCache();
                        $themes[] = $settings->themeOverride() ?? '';
                    },
                );
            } finally {
                $store->clearCache();
            }
            return $themes === [] ? null : $themes;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Turning workspaces on or off that has stopped halfway: content cannot be changed until it goes
     * on. Null when nothing is under way, or when it cannot be read.
     */
    private function workspacesCheck(): ?Check
    {
        try {
            if ($this->getService(SystemFlags::class)->get('tenancy.retrofit_active') !== '1') {
                return null;
            }
            $status = $this->getService(TenancyEnablement::class)->status();
        } catch (\Throwable) {
            return null;
        }
        $readOnly = 'Content cannot be changed until this is finished. ';
        if ($status->step === EnablementStep::FAILED) {
            return Check::fail('workspaces', 'Turning workspaces on or off stopped: '
                . ($status->failure ?? 'no reason was recorded') . ' ' . $readOnly
                . 'Fix the cause, then run php glueful thallo:tenancy:enable --retry.');
        }
        if ($status->waitingFor !== []) {
            return Check::fail('workspaces', 'Turning workspaces on cannot finish. ' . $readOnly
                . implode(' ', array_column($status->waitingFor, 'message')));
        }
        $off = in_array($status->step, [EnablementStep::DISABLING, EnablementStep::DISABLED_WIDENED], true);

        return Check::warn('workspaces', 'Turning workspaces ' . ($off ? 'off' : 'on') . ' is not finished. '
            . $readOnly . 'Run php glueful thallo:tenancy:' . ($off ? 'disable' : 'enable') . '.');
    }

    /**
     * Blocks that visitors should see and the theme cannot show. Null before the migrations, and where Thallo
     * renders no pages.
     */
    private function blocksCheck(): ?Check
    {
        try {
            return $this->getService(CapabilityRegistry::class)->isEnabled('thallo.render')
                ? $this->getService(UndrawnBlocksCheck::class)->run()
                : null;
        } catch (\Throwable $e) {
            $isBeforeSetup = $e instanceof \PDOException && ($e->errorInfo[0] ?? null) === '42P01';
            return $isBeforeSetup ? null : Check::warnOfContent(
                'undrawn-blocks',
                'Could not look for blocks that the theme cannot show: ' . $e->getMessage(),
            );
        }
    }

    private function badge(string $status): string
    {
        return match ($status) {
            Check::OK => 'OK',
            Check::WARN => 'WARN',
            default => 'FAIL',
        };
    }

    /**
     * Capability declarations that conflict (spec §7.3): each one is blocked everywhere until its
     * packages are fixed, so it fails the doctor. Skipped when the application can't build them.
     */
    private function capabilityDeclarationsCheck(): ?Check
    {
        try {
            $container = $this->getContext()->getContainer();
            $set = $container->get(\Thallo\Core\Capabilities\Declarations\DeclarationSet::class);
            $policy = $container->get(\Thallo\Core\Capabilities\FeatureManagementPolicy::class);
        } catch (\Throwable) {
            return null;
        }
        $problems = [];
        foreach (array_keys($set->misconfigured()) as $id) {
            $problems[] = (string) $policy->misconfiguration($id);
        }
        return $problems === []
            ? Check::ok('capability-declarations', 'Every capability declaration is consistent.')
            : Check::fail('capability-declarations', implode(' ', $problems));
    }
}
