<?php

declare(strict_types=1);

namespace Thallo\Core\Providers;

use Thallo\Core\Capabilities\CapabilityStateStore;
use Thallo\Contracts\Settings\SystemChannel;
use Thallo\Core\Updates\Console\UpdateBackupCommand;
use Thallo\Core\Updates\RunnerLauncher;
use Thallo\Core\Updates\UpdatePreflight;
use Thallo\Core\Updater\Paths as UpdaterPaths;
use Thallo\Core\Http\Controllers\AdminUpdateController;
use Thallo\Core\Updates\Console\UpdateCheckCommand;
use Thallo\Core\Updates\Console\UpdateClearCachesCommand;
use Thallo\Core\Updates\Console\UpdateVerifyCommand;
use Thallo\Core\Updates\PackagistReleaseFeed;
use Thallo\Core\Updates\ReleaseFeed;
use Thallo\Core\Updates\UpdateChecker;
use Thallo\Core\Capabilities\DefaultCapabilityRegistry;
use Thallo\Core\Capabilities\ExtensionCapabilityAvailabilityResolver;
use Thallo\Core\Payments\Tenancy\PaymentAdoptionContributor;
use Thallo\Core\Payments\Tenancy\PaymentAdoptionGateWrapper;
use Thallo\Core\Payments\Tenancy\ThalloPayviaTenantResolver;
use Thallo\Core\Setup\DefaultLanguage;
use Thallo\Core\Setup\InstallRoleGrants;
use Thallo\Core\Setup\SetupService;
use Thallo\Core\Content\Delivery\DeliveryRepository;
use Thallo\Core\Content\Delivery\EngineMediaUrlResolver;
use Thallo\Core\Content\Delivery\EngineMediaVariantUrlResolver;
use Thallo\Core\Content\Delivery\FilterCompiler;
use Thallo\Core\Content\Delivery\ReferenceFilterResolver;
use Thallo\Core\Content\Delivery\ReferenceResolver;
use Thallo\Core\Content\Delivery\SortCompiler;
use Thallo\Core\Content\Delivery\ThalloCanonicalPublicOriginResolver;
use Thallo\Core\Content\Forms\DefaultFormSealer;
use Thallo\Core\Content\Forms\FormFieldDerivation;
use Thallo\Core\Content\Forms\FormMailSender;
use Thallo\Core\Content\Forms\FormNotifier;
use Glueful\Notifications\Services\NotificationService;
use Thallo\Core\Content\Forms\NotificationFormMailSender;
use Thallo\Core\Content\Forms\FormSubmissionRepository;
use Thallo\Core\Content\Forms\Spam\DefaultFormGuard;
use Thallo\Core\Content\Forms\Spam\FormSubmissionGuard;
use Thallo\Core\Content\Media\TenantBlobPolicy;
use Thallo\Core\Content\Media\TenantBlobPublicUrlProvider;
use Thallo\Core\Content\Media\TenantBlobRouteMiddlewareProvider;
use Thallo\Core\Content\Authorization\OperatorBypass;
use Thallo\Core\Content\Authorization\AuthenticatedPrincipalResolver;
use Thallo\Core\Content\Authorization\PermissionAuthority;
use Thallo\Core\Content\Authorization\CapabilityCatalog;
use Thallo\Core\Content\Authorization\BuiltinRoleAvailabilityRepository;
use Thallo\Core\Content\Authorization\EffectiveRoleEvaluator;
use Thallo\Core\Content\Authorization\EffectiveRoleMatrix;
use Thallo\Core\Content\Authorization\PermissionImplicationSource;
use Thallo\Core\Content\Authorization\PermissionRequirementAuthority;
use Thallo\Core\Content\Authorization\PolicyManifest;
use Thallo\Core\Content\Authorization\RolePolicyDiagnostics;
use Thallo\Core\Content\Authorization\RoleMatrix;
use Thallo\Core\Content\Authorization\TenantMembershipRoleReader;
use Thallo\Core\Content\Authorization\TenantRoleOverrideRepository;
use Thallo\Core\Content\Authorization\TenantRolePolicyMutator;
use Thallo\Core\Content\Authorization\TenantRoleRepository;
use Thallo\Core\Content\Authorization\TenantRoleLifecycle;
use Thallo\Core\Content\Authorization\ThalloMembershipRoleAuthority;
use Thallo\Core\Content\Authorization\WorkspaceThemeAuthority;
use Thallo\Core\Http\Middleware\AdminTenantBindingMiddleware;
use Glueful\Encryption\EncryptionService;
use Glueful\Extensions\Audit\Contracts\AuditRecorderInterface;
use Glueful\Extensions\Contracts\Tenancy\CurrentTenantResolver;
use Glueful\Extensions\Contracts\Tenancy\TenantRuntimeReadiness;
use Glueful\Uploader\Contracts\BlobAccessPolicy;
use Glueful\Uploader\Contracts\BlobCreatedHook;
use Glueful\Uploader\Contracts\BlobPublicUrlProvider;
use Glueful\Uploader\Contracts\BlobRouteMiddlewareProvider;
use Glueful\Uploader\Contracts\MediaProcessorInterface;
use Glueful\Extensions\Contracts\Tenancy\FullTenantResolutionReadiness;
use Glueful\Extensions\Contracts\Tenancy\TenantAdministration;
use Glueful\Extensions\Contracts\Tenancy\TenantContextRunner;
use Glueful\Extensions\Contracts\Tenancy\TenantDomainAdministration;
use Glueful\Extensions\Tenancy\Events\DomainReverificationFailed;
use Glueful\Extensions\Tenancy\Events\DomainReverified;
use Glueful\Extensions\Tenancy\Events\DomainRevoked;
use Glueful\Extensions\Tenancy\Membership\MembershipRoleAuthority;
use Thallo\Contracts\Content\FormSealer;
use Thallo\Tenancy\Reverification\DomainReverificationAuditListener;
use Thallo\Core\Content\Console\PruneVersionsCommand;
use Thallo\Core\Content\Console\PolicyManifestCommand;
use Thallo\Core\Content\Console\RetireAccountLinkCommand;
use Thallo\Core\Content\Console\RunBlockBackfillCommand;
use Thallo\Core\Content\Console\SeedBlockTypesCommand;
use Thallo\Core\Content\Console\SyncBlockTypesCommand;
use Thallo\Core\Content\Console\ResyncCommand;
use Thallo\Core\Content\Console\RunBackfillCommand;
use Thallo\Core\Content\Console\RunDueSchedulesCommand;
use Thallo\Core\Setup\Console\CreateAdminCommand;
use Thallo\Core\Setup\Console\DoctorCommand;
use Thallo\Core\Setup\Console\ProvisionCommand;
use Thallo\Core\Setup\Console\SuperuserGrantCommand;
use Thallo\Core\Setup\Console\SuperuserTransferCommand;
use Thallo\Core\Settings\Console\MigratePlatformPaymentCredentialsCommand;
use Thallo\Core\Content\Backfill\BackfillRunner;
use Thallo\Core\Content\Indexing\FilterIndexJobDispatcher;
use Thallo\Core\Http\Controllers\AdminConfigController;
use Thallo\Core\Http\Controllers\AssignableRolesController;
use Thallo\Core\Http\Controllers\ApiKeyAdminController;
use Thallo\Core\Http\Controllers\CacheAdminController;
use Thallo\Core\Http\Controllers\CapabilityAdminController;
use Thallo\Core\Http\Controllers\ExtensionAdminController;
use Thallo\Core\Http\Controllers\FormSubmissionsController;
use Thallo\Core\Http\Controllers\FormSubmitController;
use Thallo\Core\Http\Controllers\GeneralSettingsController;
use Thallo\Core\Http\Controllers\HealthAdminController;
use Thallo\Core\Http\Controllers\UpdateStatusController;
use Thallo\Core\Http\Controllers\IconInventoryController;
use Thallo\Core\Http\Controllers\ImportExportController;
use Thallo\Core\Http\Controllers\MediaAdminController;
use Thallo\Core\Http\Controllers\PlatformPaymentsSettingsController;
use Thallo\Core\Http\Controllers\RegionAdminController;
use Thallo\Core\Http\Controllers\ScheduledTasksController;
use Thallo\Core\Http\Controllers\TenancyAccessController;
use Thallo\Core\Http\Controllers\UserAdminController;
use Thallo\Core\Http\Controllers\TenantHostCooldownController;
use Thallo\Core\Http\Controllers\TenantRolesController;
use Thallo\Core\Http\Controllers\SignupController;
use Thallo\Core\Signup\ContinuationTokens;
use Thallo\Core\Signup\CustomerSignupService;
use Thallo\Core\Signup\DefaultSignupDiagnostics;
use Thallo\Core\Signup\MemberSignupService;
use Thallo\Core\Signup\NullSignupChallenge;
use Thallo\Core\Signup\RejectingSignupChallenge;
use Thallo\Core\Signup\SignupChallenge;
use Thallo\Core\Signup\SignupConfig;
use Thallo\Core\Signup\SignupCoordinator;
use Thallo\Core\Signup\SignupIntentRepository;
use Thallo\Core\Signup\SignupMailSender;
use Thallo\Core\Signup\VerifiedAccountActivator;
use Thallo\Core\Signup\SignupRolePolicy;
use Thallo\Core\Signup\SignupTelemetry;
use Thallo\Core\Signup\SignupThrottle;
use Thallo\Core\Signup\SignupVerifier;
use Thallo\Core\Signup\WorkspaceSignupService;
use Thallo\Contracts\Tenancy\SignupDiagnostics;
use Thallo\Core\Support\AuthorityAudit;
use Thallo\Core\Support\AuthorityContinuityGuard;
use Thallo\Core\Support\AuthorityMutator;
use Thallo\Core\Support\RoleAuthority;
use Thallo\Core\Support\UserRoleAssignmentPolicy;
use Thallo\Core\Support\TenancyLifecycleAudit;
use Thallo\Contracts\Tenancy\TenancyLifecycleAudit as TenancyLifecycleAuditContract;
use Thallo\Contracts\Tenancy\RolePolicyDiagnostics as RolePolicyDiagnosticsContract;
use Thallo\Core\Settings\GeneralSettings;
use Thallo\Core\Settings\SettingsStore;
use Thallo\Core\Settings\SystemKeyReconciler;
use Thallo\Contracts\Settings\SystemKeyReconciler as SystemKeyReconcilerContract;
use Thallo\Core\Content\Http\Controllers\BlockMigrationController;
use Thallo\Core\Content\Http\Controllers\BlockTypeController;
use Thallo\Core\Content\Http\Controllers\ContentTypeController;
use Thallo\Core\Http\Controllers\SetupController;
use Thallo\Core\Content\Http\Controllers\DeliveryController;
use Thallo\Core\Content\Http\Controllers\EntryController;
use Thallo\Core\Content\Http\Controllers\LocaleAdminController;
use Thallo\Core\Content\Http\Controllers\MigrationController;
use Thallo\Core\Content\Http\Controllers\PreviewController;
use Thallo\Core\Content\Http\Controllers\PublicationController;
use Thallo\Core\Content\Http\Controllers\RedirectController;
use Thallo\Core\Content\Http\Controllers\ScheduleController;
use Thallo\Core\Content\Http\Controllers\TaxonomyController;
use Thallo\Core\Content\ImportExport\ContentExporter;
use Thallo\Core\Content\ImportExport\ContentImporter;
use Thallo\Core\Content\Http\DeliveryEtag;
use Thallo\Core\Content\Events\EntryCreated;
use Thallo\Core\Content\Events\EntryDeleted;
use Thallo\Core\Content\Events\EntryPublished;
use Thallo\Core\Content\Events\EntryUnpublished;
use Thallo\Core\Content\Events\EntryUpdated;
use Thallo\Core\Content\Events\ModelCreated;
use Thallo\Core\Content\Events\ModelDeleted;
use Thallo\Core\Content\Events\ModelUpdated;
use Thallo\Core\Content\Http\DeliveryAccessMiddleware;
use Thallo\Core\Content\Http\OptionalApiKeyAuthMiddleware;
use Thallo\Core\Content\Http\RequirePermission;
use Thallo\Core\Content\Localization\ContentLocaleService;
use Thallo\Core\Content\Events\AssetAttached;
use Thallo\Core\Content\Events\AssetDetached;
use Thallo\Core\Analytics\AnalyticsBridgeListener;
use Thallo\Core\Collections\Audit\CollectionAuditListener;
use Thallo\Core\Content\Pipeline\Listeners\DispatchWebhookListener;
use Thallo\Core\Content\Pipeline\Listeners\InvalidateCacheTagsListener;
use Thallo\Core\Content\Pipeline\Listeners\ProjectPublishedReferencesListener;
use Thallo\Core\Content\Pipeline\Listeners\PurgeCdnListener;
use Thallo\Core\Content\Pipeline\Listeners\MediaUsageProjector;
use Thallo\Core\Content\Pipeline\Listeners\ReindexSearchListener;
use Thallo\Core\Content\Pipeline\Listeners\SeoMetaChangedListener;
use Thallo\Contracts\Seo\SeoMetaChanged;
use Thallo\Core\Content\Blocks\BlockMigrationGate;
use Thallo\Core\Content\Blocks\BlockRestoreProjector;
use Thallo\Core\Content\Blocks\EngineBlockEditableFieldResolver;
use Thallo\Core\Content\Blocks\BlockTypeRepository;
use Thallo\Contracts\ThemeBlocks\BlockDefaults;
use Thallo\Contracts\ThemeBlocks\BlockRegistry;
use Thallo\Core\Content\Blocks\Theme\EngineBlockRegistry;
use Thallo\Core\Content\Blocks\Theme\ThemeBlockPlanner;
use Thallo\Core\Content\Blocks\Theme\ThemeBlockRepository;
use Thallo\Core\Content\Blocks\Theme\ThemeBlockWriter;
use Thallo\Core\Content\Blocks\BlockDefaultResolver;
use Thallo\Core\Content\Events\BlockTypeDefaultsChanged;
use Thallo\Core\Content\Pipeline\Listeners\PurgeBlockDefaults;
use Thallo\Core\Content\Blocks\BlockUsageScanner;
use Thallo\Core\Content\Blocks\Migration\BlockBackfillRunner;
use Thallo\Core\Content\Regions\EngineRegionReader;
use Thallo\Core\Content\Regions\RegionRepository;
use Thallo\Core\Content\Regions\RegionValidator;
use Thallo\Core\Content\Blocks\Migration\BlockInstanceWalker;
use Thallo\Core\Content\Blocks\Migration\BlockMigrationRepository;
use Thallo\Core\Content\Blocks\Migration\BlockMigrationService;
use Thallo\Core\Content\Pipeline\PublishEventEmitter;
use Thallo\Core\Content\Preview\EnginePreviewSessionVerifier;
use Thallo\Core\Content\Preview\PreviewMinter;
use Thallo\Core\Content\Preview\PreviewReader;
use Thallo\Core\Content\Preview\PreviewWorkingCopyStore;
use Thallo\Core\Content\Repositories\ContentTypeRepository;
use Thallo\Core\Content\Repositories\EntryRepository;
use Thallo\Core\Content\Repositories\MigrationRepository;
use Thallo\Core\Content\Repositories\PublishedReferenceRepository;
use Thallo\Core\Content\Repositories\ReferenceProjectionRepository;
use Thallo\Core\Content\Repositories\RouteRepository;
use Thallo\Core\Content\Repositories\ScheduleRepository;
use Thallo\Core\Content\Repositories\VersionRepository;
use Thallo\Core\Content\Retention\VersionPruner;
use Thallo\Core\Content\Schema\Migration\SchemaProjector;
use Thallo\Core\Content\Scheduling\ScheduleRunner;
use Thallo\Core\Content\Scheduling\ScheduledTasksHealthCheck;
use Thallo\Core\Content\Scheduling\SchedulerHeartbeat;
use Thallo\Core\Content\Scheduling\SchedulerOutcomeRecorder;
use Thallo\Core\Content\Scheduling\SchedulerOutcomeStore;
use Thallo\Core\Content\Seo\CanonicalProjector;
use Thallo\Core\Content\Seo\EngineSeoHeadProvider;
use Thallo\Core\Content\Routing\RootMountGuard;
use Thallo\Core\Content\Seo\CanonicalPathBuilder;
use Thallo\Core\Settings\EngineAdminUrlProvider;
use Thallo\Core\Settings\EngineSiteFaviconProvider;
use Thallo\Core\Settings\EngineThemeAppearanceProvider;
use Thallo\Core\Settings\EngineThemeSettingProvider;
use Thallo\Core\Settings\EngineSiteLogoProvider;
use Thallo\Core\Content\Seo\PathRenderer;
use Thallo\Core\Content\Seo\RedirectRepository;
use Thallo\Core\Content\Seo\RouteResolver;
use Thallo\Core\Content\Services\MigrationService;
use Thallo\Core\Content\Authoring\EngineContentWriter;
use Thallo\Core\Content\Authoring\EngineDraftSummaryReader;
use Thallo\Core\Content\Authoring\EngineEntryExistenceReader;
use Thallo\Core\Content\Delivery\EngineEntryTargetResolver;
use Thallo\Core\Content\Context\EngineContext;
use Thallo\Core\Content\Delivery\EngineContentDeliveryReader;
use Thallo\Core\Content\Delivery\EngineEntryListReader;
use Thallo\Core\Content\Delivery\EngineFacetCountsReader;
use Thallo\Core\Content\Delivery\EngineIndexableContentReader;
use Thallo\Core\Content\Delivery\EnginePublishedEntryBlocksReader;
use Thallo\Core\Content\Schema\FieldTypes\DefaultFieldTypeRegistry;
use Thallo\Core\Content\Schema\FieldTypes\EditorialFieldTypes;
use Thallo\Core\Content\Services\PublishService;
use Thallo\Core\Content\Sanitization\TipTapHtmlSanitizer;
use Thallo\Core\Content\Validation\FieldValidator;
use Glueful\Bootstrap\ApplicationContext;
use Glueful\Bootstrap\RequestLifecycle;
use Glueful\Cache\CacheStore;
use Thallo\Contracts\Authoring\ContentWriter;
use Thallo\Contracts\Authorization\PermissionRequirementAuthority as PermissionRequirementAuthorityContract;
use Thallo\Contracts\Content\BlockEditableFieldResolver;
use Thallo\Contracts\Content\EntryExistenceReader;
use Thallo\Contracts\Content\RegionReader;
use Thallo\Contracts\Content\RichHtmlSanitizer;
use Thallo\Contracts\Authoring\DraftSummaryReader;
use Thallo\Contracts\Authoring\PublishGate;
use Thallo\Contracts\Delivery\CanonicalPublicOriginResolver;
use Thallo\Contracts\Delivery\EntryTargetResolver;
use Thallo\Contracts\Delivery\HomepageEntryProvider;
use Thallo\Contracts\Delivery\MediaUrlBatchResolver;
use Thallo\Contracts\Delivery\MediaUrlResolver;
use Thallo\Contracts\Delivery\MediaVariantUrlBatchResolver;
use Thallo\Contracts\Delivery\MediaVariantUrlResolver;
use Thallo\Contracts\Delivery\SeoHeadResolver;
use Thallo\Seo\Meta\SeoMetaResolver;
use Thallo\Contracts\Settings\AdminUrlProvider;
use Thallo\Contracts\Settings\SiteFaviconProvider;
use Thallo\Contracts\Settings\SiteLogoProvider;
use Thallo\Contracts\Settings\ThemeAppearanceProvider;
use Thallo\Contracts\Settings\ThemeSettingProvider;
use Thallo\Contracts\Capability\CapabilityRegistry;
use Thallo\Contracts\Context\Context;
use Thallo\Contracts\Delivery\ContentDeliveryReader;
use Thallo\Contracts\Delivery\EntryListReader;
use Thallo\Contracts\Delivery\FacetCountsReader;
use Thallo\Contracts\Delivery\PreviewSessionVerifier;
use Thallo\Contracts\Delivery\PreviewThemeValidator;
use Thallo\Contracts\Themes\ThemeChangeAuthority;
use Thallo\Contracts\Themes\ThemeFilesChanged;
use Thallo\Core\Themes\ThemeAuditListener;
use Thallo\Contracts\Delivery\PublishedEntryBlocksReader;
use Thallo\Contracts\Delivery\ReferenceTargetResolver;
use Thallo\Contracts\Search\IndexableContentReader;
use Thallo\Contracts\Schema\FieldTypeRegistry;
use Thallo\Contracts\Tenancy\WriteBarrier;
use Thallo\Tenancy\Adoption\AdoptionContributorRegistry;
use Thallo\Tenancy\Adoption\AdoptionGate;
use Thallo\Tenancy\System\SystemFlags;
use Glueful\Database\Connection;
use Glueful\Database\Execution\QueryExecutor;
use Glueful\Database\Migrations\MigrationPriority;
use Glueful\Events\EventService;
use Glueful\Events\Scheduler\ScheduledJobFailed;
use Glueful\Events\Scheduler\ScheduledJobSucceeded;
use Glueful\Permissions\PermissionManager;
use Thallo\Collections\Events\CollectionCreated;
use Thallo\Collections\Events\CollectionDropped;
use Thallo\Collections\Events\CollectionRowCreated;
use Thallo\Collections\Events\CollectionRowDeleted;
use Thallo\Collections\Events\CollectionRowUpdated;
use Thallo\Collections\Events\CollectionUpdated;
use Glueful\Extensions\ServiceProvider;
use Glueful\Permissions\Catalog\Permission;
use Glueful\Support\FieldSelection\Projector;
use Glueful\Support\Process\ComposerBinaryResolver;
use Glueful\Support\Process\PhpBinaryResolver;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Wires the Thallo content engine into the application container.
 *
 * Registered in config/serviceproviders.php. The framework's ProviderClassResolver
 * folds app providers into the same provider list as composer extensions, so this
 * provider's services() are collected by the ContainerFactory and its register()/boot()
 * lifecycle is run by the ExtensionManager (it extends ServiceProvider, the gate
 * ExtensionManager::addProvider() requires).
 *
 * services() composes per-domain binding groups (repositories, the content engine +
 * contract implementations, SEO/routing, the delivery read path, pipeline listeners,
 * preview, import/export, maintenance, the HTTP controllers, and console commands). Each
 * group is a small private static method returning a partial binding array; services()
 * array_merges them so the registration reads as a table of contents. All bindings
 * autowire unless they need a factory (config-derived construction) or explicit arguments.
 *
 * Routes: core/routes/*.php are loaded in boot() via loadRoutesFrom(); the root routes/
 * directory is the operator's (RouteManifest still auto-discovers it, so nothing of
 * Thallo's may sit there — the Router throws on a duplicate static route).
 *
 * Config: core/config/*.php are merged as defaults in register(); the root config/ is the
 * operator's overrides (environment overlays under config/{env}/ still win key by key).
 */
final class CoreServiceProvider extends ServiceProvider implements \Thallo\Contracts\Capability\DeclaresCapabilities
{
    /**
     * Guards registerEventListeners() against a double-run. EventService::addListener
     * APPENDS with no dedup, so a second registration would make every listener fire
     * twice — harmless for idempotent cache invalidation, but a real bug for webhooks
     * (duplicate deliveries). ExtensionManager::boot() already guards each provider's
     * boot() to once per app lifecycle; this flag is cheap defence-in-depth on top.
     */
    private bool $listenersRegistered = false;

    /** @return array<string, array<string, mixed>> */
    /** Absolute path under core/ (the product's own tree; the repo root is the operator's). */
    public static function corePath(string $relative = ''): string
    {
        $core = dirname(__DIR__, 2);
        return $relative === '' ? $core : $core . '/' . ltrim($relative, '/');
    }

    public static function services(): array
    {
        return array_merge(
            self::repositoryServices(),
            self::contentEngineServices(),
            self::starterServices(),
            self::seoServices(),
            self::deliveryServices(),
            self::pipelineListenerServices(),
            self::previewServices(),
            self::importExportServices(),
            self::maintenanceServices(),
            self::contentControllerServices(),
            self::platformControllerServices(),
            self::consoleCommandServices(),
            self::formServices(),
            self::signupServices(),
            self::accountServices(),
        );
    }

    /**
     * Storefront account contracts, implemented by the app over the signup pipeline and the users
     * extension. The account PACK consumes only these interfaces, never `Thallo\Core\Signup`.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function accountServices(): array
    {
        $bind = static fn (string $impl): array => [
            'class' => $impl,
            'shared' => true,
            'autowire' => true,
        ];

        return [
            \Thallo\Contracts\Account\StorefrontAccountRegistration::class => [
                'factory' => [self::class, 'makeStorefrontAccountRegistration'],
                'shared' => true,
            ],
            \Thallo\Contracts\Account\StorefrontAccountRecovery::class =>
                $bind(\Thallo\Core\Account\AppStorefrontAccountRecovery::class),
            \Thallo\Core\Account\AccountMailTemplateChooser::class => [
                'factory' => [self::class, 'makeAccountMailTemplateChooser'],
                'shared' => true,
            ],
            \Thallo\Contracts\Account\StorefrontAccountProfile::class =>
                $bind(\Thallo\Core\Account\AppStorefrontAccountProfile::class),
            \Thallo\Contracts\Account\AccountNavigationRegistry::class =>
                $bind(\Thallo\Core\Account\InMemoryAccountNavigationRegistry::class),
            \Thallo\Contracts\Account\StorefrontTwoFactor::class => [
                'factory' => [self::class, 'makeStorefrontTwoFactor'],
                'shared' => true,
            ],
        ];
    }

    /**
     * The storefront's second sign-in step over the users extension's two-factor service, which
     * is registered only while that extension is enabled; without it nothing can be verified.
     */
    public static function makeMediaTextResolver(
        ContainerInterface $container,
    ): \Thallo\Core\Content\Delivery\EngineMediaTextResolver {
        return new \Thallo\Core\Content\Delivery\EngineMediaTextResolver(
            $container->get(\Glueful\Database\Connection::class),
            $container->get(MediaUrlResolver::class),
        );
    }

    /** Soft-bound: without the mail extension's registry, customers get the built-in templates. */
    public static function makeAccountMailTemplateChooser(
        ContainerInterface $container,
    ): \Thallo\Core\Account\AccountMailTemplateChooser {
        $registry = \Glueful\Extensions\Contracts\Email\EmailTemplateRegistry::class;

        return new \Thallo\Core\Account\AccountMailTemplateChooser(
            $container->has($registry) ? $container->get($registry) : null,
        );
    }

    /**
     * Payments join enable-time adoption next to commerce: push the contributor into the shared
     * registry (packs register in their providers). Idempotent — a second boot in one process
     * finds it already there.
     */
    private static function registerPaymentAdoption(ContainerInterface $container): void
    {
        if (!$container->has(AdoptionContributorRegistry::class)) {
            return;
        }
        $registry = $container->get(AdoptionContributorRegistry::class);
        foreach ($registry->all() as $existing) {
            if ($existing->id() === PaymentAdoptionContributor::ID) {
                return;
            }
        }
        $registry->register($container->get(PaymentAdoptionContributor::class));
    }

    public static function makePaymentCollector(
        ContainerInterface $container,
    ): \Glueful\Extensions\Contracts\Payments\PaymentCollector {
        $gateway = null;
        if (
            class_exists(\Glueful\Extensions\Payvia\Services\PayviaPaymentCollector::class)
            && $container->has(\Glueful\Extensions\Payvia\GatewayManager::class)
            && $container->has(\Glueful\Extensions\Payvia\Repositories\PaymentIntentRepository::class)
        ) {
            $gateway = new \Glueful\Extensions\Payvia\Services\PayviaPaymentCollector(
                $container->get(\Glueful\Extensions\Payvia\GatewayManager::class),
                $container->get(\Glueful\Extensions\Payvia\Repositories\PaymentIntentRepository::class),
            );
        }
        return new \Thallo\Core\Payments\PaymentsGatedCollector(
            $gateway,
            $container->get(\Thallo\Contracts\Payments\OnlinePaymentInitiation::class),
        );
    }

    public static function makePayviaTenantResolver(ContainerInterface $container): ThalloPayviaTenantResolver
    {
        return new ThalloPayviaTenantResolver(
            $container->get(SystemFlags::class),
            $container,
            $container->get(AdoptionGate::class),
        );
    }

    public static function makeStorefrontAccountRegistration(
        ContainerInterface $container,
    ): \Thallo\Core\Account\AppStorefrontAccountRegistration {
        $users = 'Glueful\\Extensions\\Users\\Repositories\\UserRepository';
        $sessionFor = !$container->has($users)
            ? null
            : static function (string $uuid) use ($container, $users): ?array {
                $user = $container->get($users)->findByUuid($uuid);
                if (!is_array($user) || (string) ($user['status'] ?? '') !== 'active') {
                    return null;
                }
                $session = $container->get(\Glueful\Auth\TokenManager::class)->createUserSession($user);
                return $session === [] ? null : $session;
            };

        return new \Thallo\Core\Account\AppStorefrontAccountRegistration(
            $container->get(\Thallo\Core\Signup\CustomerSignupService::class),
            $container->get(\Thallo\Core\Signup\SignupCoordinator::class),
            $container->get(\Psr\Log\LoggerInterface::class),
            $sessionFor,
        );
    }

    public static function makeStorefrontTwoFactor(
        ContainerInterface $container,
    ): \Thallo\Core\Account\AppStorefrontTwoFactor {
        $service = 'Glueful\\Extensions\\Users\\TwoFactor\\TwoFactorService';
        if (!$container->has($service)) {
            return new \Thallo\Core\Account\AppStorefrontTwoFactor(null);
        }

        return new \Thallo\Core\Account\AppStorefrontTwoFactor(
            static fn (string $token, string $code): array => $container->get($service)->verify($token, $code)
        );
    }

    /** @return array<string, array<string, mixed>> */
    private static function signupServices(): array
    {
        $autowired = static fn (string $class): array => [
            'class' => $class,
            'shared' => true,
            'autowire' => true,
        ];

        return [
            SignupConfig::class => $autowired(SignupConfig::class),
            SignupRolePolicy::class => $autowired(SignupRolePolicy::class),
            SignupIntentRepository::class => $autowired(SignupIntentRepository::class),
            SignupMailSender::class => $autowired(SignupMailSender::class),
            SignupTelemetry::class => $autowired(SignupTelemetry::class),
            SignupVerifier::class => $autowired(SignupVerifier::class),
            ContinuationTokens::class => $autowired(ContinuationTokens::class),
            SignupThrottle::class => $autowired(SignupThrottle::class),
            VerifiedAccountActivator::class => $autowired(VerifiedAccountActivator::class),
            MemberSignupService::class => $autowired(MemberSignupService::class),
            CustomerSignupService::class => $autowired(CustomerSignupService::class),
            WorkspaceSignupService::class => $autowired(WorkspaceSignupService::class),
            SignupCoordinator::class => $autowired(SignupCoordinator::class),
            SignupController::class => $autowired(SignupController::class),
            DefaultSignupDiagnostics::class => $autowired(DefaultSignupDiagnostics::class),
            SignupDiagnostics::class => [
                'factory' => [self::class, 'makeSignupDiagnostics'],
                'shared' => true,
            ],
            SignupChallenge::class => [
                'factory' => [self::class, 'makeSignupChallenge'],
                'shared' => true,
            ],
        ];
    }

    public static function makeUpdateChecker(ContainerInterface $container): UpdateChecker
    {
        return UpdateChecker::fromContext(
            $container->get(ApplicationContext::class),
            $container->get(ReleaseFeed::class),
            $container->get(SystemChannel::class),
        );
    }

    /** Updating from the admin: the preflight PHP-FPM answers (spec §4). */
    public static function makeUpdatePreflight(ContainerInterface $container): UpdatePreflight
    {
        $context = $container->get(ApplicationContext::class);
        return new UpdatePreflight(
            (array) config($context, 'thallo.admin_updates', []),
            $container->get(UpdateChecker::class)->status()->toArray(),
            $context->getBasePath(),
            static fn (string $key): string => (string) ini_get($key),
            static fn (): string => PHP_SAPI,
            static fn (): int => time(),
            new RunnerLauncher(
                $context->getBasePath(),
                (new PhpBinaryResolver($context))->resolve(),
                (new ComposerBinaryResolver())->resolve(),
            ),
        );
    }

    public static function makeUpdaterPaths(ContainerInterface $container): UpdaterPaths
    {
        return new UpdaterPaths($container->get(ApplicationContext::class)->getBasePath());
    }

    public static function makeSignupChallenge(ContainerInterface $container): SignupChallenge
    {
        $context = $container->get(ApplicationContext::class);
        $provider = trim((string) config($context, 'signup.challenge.provider', ''));
        if ($provider === '') {
            return new NullSignupChallenge();
        }
        try {
            $challenge = $container->has($provider) ? $container->get($provider) : null;
            return $challenge instanceof SignupChallenge ? $challenge : new RejectingSignupChallenge();
        } catch (\Throwable) {
            return new RejectingSignupChallenge();
        }
    }

    /**
     * Form block backend (form-block spec): the sealed-descriptor sealer. Config-derived
     * (encryption key, descriptor lifetime vs render cache TTL, default recipient, time-trap
     * floor), so it needs a factory rather than autowire.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function formServices(): array
    {
        return [
            FormSealer::class => [
                'factory' => [self::class, 'makeFormSealer'],
                'shared' => true,
            ],
            FormSubmissionRepository::class => [
                'class' => FormSubmissionRepository::class,
                'shared' => true,
                'autowire' => true,
            ],
            DefaultFormGuard::class => [
                'factory' => [self::class, 'makeFormGuard'],
                'shared' => true,
            ],
            FormSubmissionGuard::class => [
                'factory' => [self::class, 'makeFormGuard'],
                'shared' => true,
            ],
            FormNotifier::class => [
                'factory' => [self::class, 'makeFormNotifier'],
                'shared' => true,
            ],
            FormSubmitController::class => [
                'class' => FormSubmitController::class,
                'shared' => true,
                'autowire' => true,
            ],
            FormSubmissionsController::class => [
                'class' => FormSubmissionsController::class,
                'shared' => true,
                'autowire' => true,
            ],
        ];
    }

    public static function makeFormNotifier(ContainerInterface $container): FormNotifier
    {
        // An app may bind its own FormMailSender; otherwise the notification service's email
        // channel sends it — the default install used to bind nothing and send nothing.
        $sender = $container->has(FormMailSender::class) ? $container->get(FormMailSender::class) : null;
        if (!$sender instanceof FormMailSender && $container->has(NotificationService::class)) {
            $sender = new NotificationFormMailSender($container->get(NotificationService::class));
        }
        return new FormNotifier(
            $sender instanceof FormMailSender ? $sender : null,
            $container->get(LoggerInterface::class),
        );
    }

    /** Static (compilable) factories: production compiles the container and refuses closures. */
    public static function makeMigratePlatformPaymentCredentialsCommand(
        ContainerInterface $container,
    ): MigratePlatformPaymentCredentialsCommand {
        return new MigratePlatformPaymentCredentialsCommand($container, $container->get(ApplicationContext::class));
    }

    public static function makeSignupDiagnostics(ContainerInterface $container): SignupDiagnostics
    {
        return $container->get(DefaultSignupDiagnostics::class);
    }

    public static function makePermissionImplicationSource(ContainerInterface $container): PermissionImplicationSource
    {
        return $container->get(CapabilityCatalog::class);
    }

    public static function makeFormGuard(ContainerInterface $container): DefaultFormGuard
    {
        $context = $container->get(ApplicationContext::class);
        return new DefaultFormGuard(
            $container->get(CacheStore::class),
            rateMax: (int) config($context, 'forms.rate_limit.max', 5),
            rateWindow: (int) config($context, 'forms.rate_limit.window', 60),
        );
    }

    public static function makeFormSealer(ContainerInterface $container): DefaultFormSealer
    {
        $context = $container->get(ApplicationContext::class);
        return new DefaultFormSealer(
            $container->get(EncryptionService::class),
            static fn (array $data): array => FormFieldDerivation::derive($data),
            cacheTtl: (int) config($context, 'render.cache_ttl', 3600),
            maxAge: (int) config($context, 'forms.descriptor_max_age', 1209600),
            buffer: (int) config($context, 'forms.descriptor_buffer', 3600),
            defaultRecipient: (string) config($context, 'forms.default_recipient', ''),
            minSeconds: (int) config($context, 'forms.min_seconds', 2),
        );
    }

    /**
     * Content storage repositories — each resolves Connection (RouteRepository also takes
     * the SEO RedirectRepository so route changes can retire stale redirects).
     *
     * @return array<string, array<string, mixed>>
     */
    private static function repositoryServices(): array
    {
        return [
            \Thallo\Contracts\Style\BlockStyleRegistry::class => [
                'class' => \Thallo\Core\Content\Style\EngineBlockStyleRegistry::class,
                'shared' => true,
                'autowire' => true,
            ],
            ThemeBlockRepository::class => [
                'class' => ThemeBlockRepository::class,
                'shared' => true,
                'autowire' => true,
            ],
            // A theme's blocks for a workspace that has it live without a save (theme blocks spec, repair).
            \Thallo\Contracts\ThemeBlocks\ThemeBlockRepairs::class => [
                'factory' => [self::class, 'makeThemeBlockRepairs'],
                'shared' => true,
            ],
            \Thallo\Core\Content\Blocks\Theme\ThemeBlocksScheduleStep::class => [
                'factory' => [self::class, 'makeThemeBlocksScheduleStep'],
                'shared' => true,
            ],
            ThemeBlockPlanner::class => [
                'class' => ThemeBlockPlanner::class,
                'shared' => true,
                'autowire' => true,
            ],
            ThemeBlockWriter::class => [
                'class' => ThemeBlockWriter::class,
                'shared' => true,
                'autowire' => true,
            ],
            BlockRegistry::class => [
                'class' => EngineBlockRegistry::class,
                'shared' => true,
                'autowire' => true,
            ],
            BlockDefaults::class => [
                'class' => BlockDefaultResolver::class,
                'shared' => true,
                'autowire' => true,
            ],
            BlockTypeRepository::class => [
                'class' => BlockTypeRepository::class,
                'shared' => true,
                'autowire' => true,
            ],
            BlockMigrationRepository::class => [
                'class' => BlockMigrationRepository::class,
                'shared' => true,
                'autowire' => true,
            ],
            BlockInstanceWalker::class => [
                'class' => BlockInstanceWalker::class,
                'shared' => true,
                'autowire' => true,
            ],
            BlockMigrationGate::class => [
                'class' => BlockMigrationGate::class,
                'shared' => true,
                'autowire' => true,
            ],
            BlockRestoreProjector::class => [
                'class' => BlockRestoreProjector::class,
                'shared' => true,
                'autowire' => true,
            ],
            BlockUsageScanner::class => [
                'class' => BlockUsageScanner::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Content\Blocks\Loss\BlockPlaceSearch::class => [
                'class' => \Thallo\Core\Content\Blocks\Loss\BlockPlaceSearch::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Content\Blocks\Loss\SearchRepository::class => [
                'class' => \Thallo\Core\Content\Blocks\Loss\SearchRepository::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Content\Blocks\Loss\LossWorkspaces::class => [
                'class' => \Thallo\Core\Content\Blocks\Loss\LossWorkspaces::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Setup\Doctor\UndrawnBlocksCheck::class => [
                'class' => \Thallo\Core\Setup\Doctor\UndrawnBlocksCheck::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Contracts\Themes\ContentLossSearch::class => [
                'class' => \Thallo\Core\Content\Blocks\Loss\DbContentLossSearch::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Contracts\ThemeBlocks\ContentExport::class => [
                'class' => \Thallo\Core\Content\Export\ExportableContent::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Content\Export\WorkspaceIds::class => [
                'class' => \Thallo\Core\Content\Export\WorkspaceIds::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Content\Export\PagePortability::class => [
                'class' => \Thallo\Core\Content\Export\PagePortability::class,
                'shared' => false,
                'autowire' => true,
            ],
            \Thallo\Core\Content\Export\WorkspaceHosts::class => [
                'class' => \Thallo\Core\Content\Export\WorkspaceHosts::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Contracts\Themes\ContentLossTitles::class => [
                'class' => \Thallo\Core\Content\Blocks\Loss\DbContentLossTitles::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Content\Http\Controllers\ContentLossController::class => [
                'class' => \Thallo\Core\Content\Http\Controllers\ContentLossController::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Content\Blocks\BlockFactory::class => [
                'class' => \Thallo\Core\Content\Blocks\BlockFactory::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Content\Patterns\PatternLibrary::class => [
                'class' => \Thallo\Core\Content\Patterns\PatternLibrary::class,
                'shared' => true,
                'autowire' => true,
            ],
            // A theme's starter pages (theme blocks and pages design, Starter pages): those of the theme in
            // effect, when the render pack says which that is.
            \Thallo\Core\Content\Patterns\ThemePages::class => [
                'class' => \Thallo\Core\Content\Patterns\ThemePages::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Content\Patterns\StarterPageInserter::class => [
                'class' => \Thallo\Core\Content\Patterns\StarterPageInserter::class,
                'shared' => true,
                'autowire' => true,
            ],
            // Sections and templates design §3.1: packs push their page patterns here; slugs are
            // unique across core and every pack, and templates name only page sections.
            \Thallo\Contracts\Patterns\PatternContributorRegistry::class => [
                'class' => \Thallo\Core\Content\Patterns\DefaultPatternContributorRegistry::class,
                'shared' => true,
            ],
            ContentTypeRepository::class => [
                'class' => ContentTypeRepository::class,
                'shared' => true,
                'autowire' => true,
            ],
            EntryRepository::class => [
                'class' => EntryRepository::class,
                'shared' => true,
                'autowire' => true,
            ],
            VersionRepository::class => [
                'class' => VersionRepository::class,
                'shared' => true,
                'autowire' => true,
            ],
            RouteRepository::class => [
                'class' => RouteRepository::class,
                'shared' => true,
                'arguments' => ['@' . Connection::class, '@' . RedirectRepository::class],
            ],
            RedirectRepository::class => [
                'class' => RedirectRepository::class,
                'shared' => true,
                'autowire' => true,
            ],
            ReferenceProjectionRepository::class => [
                'class' => ReferenceProjectionRepository::class,
                'shared' => true,
                'autowire' => true,
            ],
            MigrationRepository::class => [
                'class' => MigrationRepository::class,
                'shared' => true,
                'autowire' => true,
            ],
            ScheduleRepository::class => [
                'class' => ScheduleRepository::class,
                'shared' => true,
                'autowire' => true,
            ],
        ];
    }

    /**
     * The content engine core and the contract implementations packs bind against
     * (ContentWriter, ContentDeliveryReader, Context, ContentTypeReader), plus
     * schema/validation, publishing, locale, the capability registry, and setup.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function contentEngineServices(): array
    {
        return [
            SetupService::class => [
                'class'    => SetupService::class,
                'shared'   => true,
                'autowire' => true,
            ],
            InstallRoleGrants::class => [
                'class'    => InstallRoleGrants::class,
                'shared'   => true,
                'autowire' => true,
            ],
            DefaultLanguage::class => [
                'class'    => DefaultLanguage::class,
                'shared'   => true,
                'autowire' => true,
            ],
            FieldTypeRegistry::class => [
                'class'    => DefaultFieldTypeRegistry::class,
                'shared'   => true,
                'autowire' => true,
            ],
            CapabilityRegistry::class => [
                'factory' => [self::class, 'makeCapabilityRegistry'],
                'shared' => true,
            ],
            \Thallo\Contracts\Fields\FieldOptionSourceRegistry::class => [
                'class' => \Thallo\Core\Content\Fields\DefaultFieldOptionSourceRegistry::class,
                'shared' => true,
            ],
            \Thallo\Core\Content\Fields\FieldOptionsController::class => [
                'class' => \Thallo\Core\Content\Fields\FieldOptionsController::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Contracts\Capability\AvailabilityFingerprint::class => [
                'class' => \Thallo\Core\Capabilities\RegistryAvailabilityFingerprint::class,
                'shared' => true,
                'autowire' => true,
            ],
            SchemaProjector::class => [
                'class' => SchemaProjector::class,
                'shared' => false,
                'autowire' => true,
            ],
            FieldValidator::class => [
                'class' => FieldValidator::class,
                'shared' => true,
                'autowire' => true,
            ],
            ContentLocaleService::class => [
                'class' => ContentLocaleService::class,
                'shared' => true,
                'autowire' => true,
            ],
            PublishService::class => [
                // Factory (not autowire): collects tag-registered thallo.publish_gate services
                // (workflow pack etc.); the tag collection is priority-ordered by the compiler.
                'factory' => [self::class, 'makePublishService'],
                'shared' => true,
            ],
            DraftSummaryReader::class => [
                'class'    => EngineDraftSummaryReader::class,
                'shared'   => true,
                'autowire' => true,
            ],
            EntryTargetResolver::class => [
                'class'    => EngineEntryTargetResolver::class,
                'shared'   => true,
                'autowire' => true,
            ],
            EntryExistenceReader::class => [
                'class'    => EngineEntryExistenceReader::class,
                'shared'   => true,
                'autowire' => true,
            ],
            // Describes asset fields a delivery caller names in ?expand.
            \Thallo\Core\Content\Delivery\AssetExpander::class => [
                'class'    => \Thallo\Core\Content\Delivery\AssetExpander::class,
                'shared'   => true,
                'autowire' => true,
            ],
            \Thallo\Core\Content\Delivery\DeliveryItemShaper::class => [
                'class'    => \Thallo\Core\Content\Delivery\DeliveryItemShaper::class,
                'shared'   => true,
                'autowire' => true,
            ],
            \Thallo\Core\Content\Delivery\ListingItemShaper::class => [
                'class'    => \Thallo\Core\Content\Delivery\ListingItemShaper::class,
                'shared'   => true,
                'autowire' => true,
            ],
            // site.version for templates and the thallo-version shortcode (website plan, decision 7).
            \Thallo\Contracts\Delivery\SiteVersionProvider::class => [
                'class'    => \Thallo\Core\Updates\ComposerSiteVersion::class,
                'shared'   => true,
                'autowire' => true,
            ],
            \Thallo\Contracts\Delivery\HomepageEntryProvider::class => [
                'class'    => \Thallo\Core\Content\Delivery\EngineHomepageEntryProvider::class,
                'shared'   => true,
                'autowire' => true,
            ],
            \Thallo\Contracts\Delivery\PublicRouteResolver::class => [
                'class'    => \Thallo\Core\Content\Delivery\EnginePublicRouteResolver::class,
                'shared'   => true,
                'autowire' => true,
            ],
            // The same resolver by its class, for core's listing and archive surfaces (its archived
            // fields and a type's listing paths): one shared instance under both keys.
            \Thallo\Core\Content\Delivery\EnginePublicRouteResolver::class => [
                'factory' => [self::class, 'makeEnginePublicRouteResolver'],
                'shared' => true,
            ],
            FacetCountsReader::class => [
                'class'    => EngineFacetCountsReader::class,
                'shared'   => true,
                'autowire' => true,
            ],
            EntryListReader::class => [
                'class'    => EngineEntryListReader::class,
                'shared'   => true,
                'autowire' => true,
            ],
            \Thallo\Contracts\Delivery\EntryTreeReader::class => [
                'class'    => \Thallo\Core\Content\Delivery\EngineEntryTreeReader::class,
                'shared'   => true,
                'autowire' => true,
            ],
            // Commerce-Slice-2 Fix B: route-independent, tenant-scoped, published-only entry
            // read — the seam Thallo\Render\EntryBlocksRenderer composes to render a
            // route-less linked entry's blocks region (PublicRouteResolver::resolveEntry()
            // requires a live entry_routes row and cannot serve one).
            PublishedEntryBlocksReader::class => [
                'class'    => EnginePublishedEntryBlocksReader::class,
                'shared'   => true,
                'autowire' => true,
            ],
            ContentWriter::class => [
                'class'    => EngineContentWriter::class,
                'shared'   => true,
                'autowire' => true,
            ],
            \Thallo\Contracts\Authoring\ContentUpserter::class => [
                'class'    => \Thallo\Core\Content\Authoring\EngineContentUpserter::class,
                'shared'   => true,
                'autowire' => true,
            ],
            ContentDeliveryReader::class => [
                'factory' => [self::class, 'makeContentDeliveryReader'],
                'shared'  => true,
            ],
            IndexableContentReader::class => [
                'factory' => [self::class, 'makeIndexableContentReader'],
                'shared'  => true,
            ],
            Context::class => [
                'class'    => EngineContext::class,
                'shared'   => true,
                'autowire' => true,
            ],
            \Thallo\Contracts\Schema\ContentTypeReader::class => [
                'class'    => \Thallo\Core\Content\Schema\EngineContentTypeReader::class,
                'shared'   => true,
                'autowire' => true,
            ],
            MigrationService::class => [
                'class' => MigrationService::class,
                'shared' => true,
                'autowire' => true,
            ],
            BlockMigrationService::class => [
                'class' => BlockMigrationService::class,
                'shared' => true,
                'autowire' => true,
            ],
            BlockBackfillRunner::class => [
                'shared' => true,
                'factory' => [self::class, 'makeBlockBackfillRunner'],
            ],
            // The block-bearing document sources (visual builder plan A4.4).
            \Thallo\Core\Content\Blocks\Sources\BlockContentTypes::class => [
                'class' => \Thallo\Core\Content\Blocks\Sources\BlockContentTypes::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Content\Blocks\Sources\EntryDraftsSource::class => [
                'class' => \Thallo\Core\Content\Blocks\Sources\EntryDraftsSource::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Content\Blocks\Sources\EntryVersionsSource::class => [
                'class' => \Thallo\Core\Content\Blocks\Sources\EntryVersionsSource::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Content\Blocks\Sources\LayoutsSource::class => [
                'shared' => true,
                'factory' => [self::class, 'makeLayoutsSource'],
            ],
            \Thallo\Core\Content\Layouts\LayoutBindings::class => [
                'shared' => true,
                'factory' => [self::class, 'makeLayoutBindings'],
            ],
            \Thallo\Core\Content\Blocks\Sources\SavedSectionsSource::class => [
                'class' => \Thallo\Core\Content\Blocks\Sources\SavedSectionsSource::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Content\Blocks\Sources\RegionsSource::class => [
                'class' => \Thallo\Core\Content\Blocks\Sources\RegionsSource::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Content\Blocks\Sources\PublishedEntriesSource::class => [
                'class' => \Thallo\Core\Content\Blocks\Sources\PublishedEntriesSource::class,
                'shared' => true,
                'autowire' => true,
            ],
            // Where a menu is shown (the navigation pack's delete warning).
            \Thallo\Contracts\Navigation\MenuUsageReader::class => [
                'class' => \Thallo\Core\Content\Navigation\EngineMenuUsageReader::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Content\Blocks\Sources\BlockDocumentSources::class => [
                'shared' => true,
                'factory' => [self::class, 'makeBlockDocumentSources'],
            ],
            // The settings converter (visual builder spec §7.3).
            \Thallo\Core\Content\Style\Conversion\Converter::class => [
                'shared' => true,
                'factory' => [self::class, 'makeSettingsConverter'],
            ],
            \Thallo\Core\Content\Style\Conversion\SettingsConversion::class => [
                'shared' => true,
                'factory' => [self::class, 'makeSettingsConversion'],
            ],
            \Thallo\Core\Content\Console\ConvertSettingsCommand::class => [
                'class' => \Thallo\Core\Content\Console\ConvertSettingsCommand::class,
                'shared' => true,
                'autowire' => true,
            ],
        ];
    }

    /** @return array<string, array<string, mixed>> */
    private static function starterServices(): array
    {
        $autowired = static fn(string $class): array => [
            'class' => $class,
            'shared' => true,
            'autowire' => true,
        ];

        return [
            \Thallo\Contracts\Starter\StarterContributorRegistry::class => $autowired(
                \Thallo\Core\Content\Starter\DefaultStarterContributorRegistry::class
            ),
            \Thallo\Contracts\Starter\StarterBlockTypeRegistry::class => $autowired(
                \Thallo\Core\Content\Starter\DefaultStarterBlockTypeRegistry::class
            ),
            \Thallo\Core\Content\Starter\Kinds\ContentTypeKind::class => $autowired(
                \Thallo\Core\Content\Starter\Kinds\ContentTypeKind::class
            ),
            \Thallo\Core\Content\Starter\Kinds\BlockTypeKind::class => $autowired(
                \Thallo\Core\Content\Starter\Kinds\BlockTypeKind::class
            ),
            \Thallo\Core\Content\Starter\Kinds\SettingKind::class => $autowired(
                \Thallo\Core\Content\Starter\Kinds\SettingKind::class
            ),
            \Thallo\Core\Content\Starter\Kinds\RegionKind::class => $autowired(
                \Thallo\Core\Content\Starter\Kinds\RegionKind::class
            ),
            \Thallo\Core\Content\Starter\Kinds\NavigationMenuKind::class => $autowired(
                \Thallo\Core\Content\Starter\Kinds\NavigationMenuKind::class
            ),
            \Thallo\Core\Content\Starter\Kinds\HomepageEntryKind::class => $autowired(
                \Thallo\Core\Content\Starter\Kinds\HomepageEntryKind::class
            ),
            \Thallo\Core\Content\Starter\StarterProvenanceRepository::class => $autowired(
                \Thallo\Core\Content\Starter\StarterProvenanceRepository::class
            ),
            \Thallo\Core\Content\Starter\StarterTransaction::class => $autowired(
                \Thallo\Core\Content\Starter\StarterTransaction::class
            ),
            \Thallo\Core\Content\Starter\StarterDefinitions::class => [
                'factory' => [self::class, 'makeStarterDefinitions'],
                'shared' => true,
            ],
            \Thallo\Core\Content\Starter\TenantSeeder::class => $autowired(
                \Thallo\Core\Content\Starter\TenantSeeder::class
            ),
            \Thallo\Core\Content\Starter\StarterSync::class => $autowired(
                \Thallo\Core\Content\Starter\StarterSync::class
            ),
            \Thallo\Core\Content\Starter\DefaultStarterCoverageCheck::class => $autowired(
                \Thallo\Core\Content\Starter\DefaultStarterCoverageCheck::class
            ),
            \Thallo\Tenancy\Contracts\TenantSeedActivator::class => [
                'factory' => [self::class, 'makeTenantSeeder'],
                'shared' => true,
            ],
            \Thallo\Tenancy\Contracts\TenantSeedRepair::class => [
                'factory' => [self::class, 'makeTenantSeeder'],
                'shared' => true,
            ],
            \Thallo\Tenancy\Contracts\TenantStarterSync::class => [
                'factory' => [self::class, 'makeStarterSync'],
                'shared' => true,
            ],
            \Thallo\Tenancy\Contracts\StarterCoverageCheck::class => [
                'factory' => [self::class, 'makeStarterCoverageCheck'],
                'shared' => true,
            ],
            \Thallo\Core\Content\Starter\RawPdoWriteAudit::class => [
                'factory' => [self::class, 'makeRawPdoWriteAudit'],
                'shared' => true,
            ],
            \Thallo\Tenancy\Contracts\StaticWriteAudit::class => [
                'factory' => [self::class, 'makeRawPdoWriteAudit'],
                'shared' => true,
            ],
        ];
    }

    public static function makeStarterDefinitions(
        ContainerInterface $container
    ): \Thallo\Core\Content\Starter\StarterDefinitions {
        return new \Thallo\Core\Content\Starter\StarterDefinitions(
            $container->get(\Thallo\Core\Content\Starter\Kinds\ContentTypeKind::class),
            $container->get(\Thallo\Core\Content\Starter\Kinds\BlockTypeKind::class),
            $container->get(\Thallo\Core\Content\Starter\Kinds\SettingKind::class),
            $container->get(\Thallo\Core\Content\Starter\Kinds\RegionKind::class),
            $container->get(\Thallo\Core\Content\Starter\Kinds\NavigationMenuKind::class),
            $container->get(\Thallo\Core\Content\Starter\Kinds\HomepageEntryKind::class),
        );
    }

    public static function makeTenantSeeder(ContainerInterface $container): \Thallo\Core\Content\Starter\TenantSeeder
    {
        return $container->get(\Thallo\Core\Content\Starter\TenantSeeder::class);
    }

    public static function makeStarterSync(ContainerInterface $container): \Thallo\Core\Content\Starter\StarterSync
    {
        return $container->get(\Thallo\Core\Content\Starter\StarterSync::class);
    }

    public static function makeStarterCoverageCheck(
        ContainerInterface $container
    ): \Thallo\Tenancy\Contracts\StarterCoverageCheck {
        return $container->get(\Thallo\Core\Content\Starter\DefaultStarterCoverageCheck::class);
    }

    public static function makeRawPdoWriteAudit(
        ContainerInterface $container
    ): \Thallo\Core\Content\Starter\RawPdoWriteAudit {
        $context = $container->get(\Glueful\Bootstrap\ApplicationContext::class);
        return new \Thallo\Core\Content\Starter\RawPdoWriteAudit(base_path($context));
    }

    /**
     * Headless SEO/routing: path rendering, route resolution, and canonical-URL
     * projection (the factory-built services derive their config from thallo.seo.*).
     *
     * @return array<string, array<string, mixed>>
     */
    private static function seoServices(): array
    {
        return [
            PathRenderer::class => [
                'factory' => [self::class, 'makePathRenderer'],
                'shared' => true,
            ],
            CanonicalPathBuilder::class => [
                'class' => CanonicalPathBuilder::class,
                'shared' => true,
                'autowire' => true,
            ],
            RootMountGuard::class => [
                'class' => RootMountGuard::class,
                'shared' => true,
                'autowire' => true,
            ],
            RouteResolver::class => [
                'class' => RouteResolver::class,
                'shared' => true,
                'autowire' => true,
            ],
            CanonicalProjector::class => [
                'factory' => [self::class, 'makeCanonicalProjector'],
                'shared' => true,
            ],
            SeoHeadResolver::class => [
                'factory' => [self::class, 'makeSeoHeadProvider'],
                'shared' => true,
            ],
        ];
    }

    /**
     * Delivery API (published-only read path): the repository, filter/sort compilers,
     * reference resolution (the ReferenceTargetResolver contract binds to the engine's
     * ReferenceFilterResolver), field projection, ETag, the controller, and the
     * delivery-scoped middleware aliases.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function deliveryServices(): array
    {
        return [
            DeliveryRepository::class => [
                'class' => DeliveryRepository::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Content\Delivery\HomepageEligibility::class => [
                'class' => \Thallo\Core\Content\Delivery\HomepageEligibility::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Content\Blocks\StarterBlockTypeSeeder::class => [
                'class' => \Thallo\Core\Content\Blocks\StarterBlockTypeSeeder::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Content\Blocks\StarterBlockTypeSync::class => [
                'class' => \Thallo\Core\Content\Blocks\StarterBlockTypeSync::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Content\Blocks\ContributedBlockTypeReconciler::class => [
                'class' => \Thallo\Core\Content\Blocks\ContributedBlockTypeReconciler::class,
                'shared' => true,
                'autowire' => true,
            ],
            FilterCompiler::class => [
                'class' => FilterCompiler::class,
                'shared' => true,
                'autowire' => true,
            ],
            SortCompiler::class => [
                'class' => SortCompiler::class,
                'shared' => true,
                'autowire' => true,
            ],
            ReferenceResolver::class => [
                'class' => ReferenceResolver::class,
                'shared' => true,
                'autowire' => true,
            ],
            ReferenceFilterResolver::class => [
                'class' => ReferenceFilterResolver::class,
                'shared' => true,
                'autowire' => true,
            ],
            ReferenceTargetResolver::class => [
                'class' => ReferenceFilterResolver::class,
                'shared' => true,
                'autowire' => true,
            ],
            Projector::class => [
                'class' => Projector::class,
                'shared' => true,
                'autowire' => true,
            ],
            DeliveryEtag::class => [
                'class' => DeliveryEtag::class,
                'shared' => true,
                'autowire' => true,
            ],
            DeliveryController::class => [
                'class' => DeliveryController::class,
                'shared' => true,
                'autowire' => true,
            ],
            TaxonomyController::class => [
                'class' => TaxonomyController::class,
                'shared' => true,
                'autowire' => true,
            ],
            DeliveryAccessMiddleware::class => [
                'class' => DeliveryAccessMiddleware::class,
                'shared' => true,
                'autowire' => true,
                'alias' => ['delivery_access'],
            ],
            OptionalApiKeyAuthMiddleware::class => [
                'class' => OptionalApiKeyAuthMiddleware::class,
                'shared' => true,
                'autowire' => true,
                'alias' => ['optional_api_key'],
            ],
        ];
    }

    /**
     * Publish-pipeline listeners wired onto the event bus in registerEventListeners().
     * PurgeCdnListener and ReindexSearchListener are capability-gated no-ops in a lean
     * install (no glueful/cdn / content reindexer) — they self-skip at invocation.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function pipelineListenerServices(): array
    {
        return [
            PublishEventEmitter::class => [
                'class' => PublishEventEmitter::class,
                'shared' => true,
                'autowire' => true,
            ],
            PurgeBlockDefaults::class => [
                'class' => PurgeBlockDefaults::class,
                'shared' => true,
                'autowire' => true,
            ],
            InvalidateCacheTagsListener::class => [
                'class' => InvalidateCacheTagsListener::class,
                'shared' => true,
                'autowire' => true,
            ],
            PublishedReferenceRepository::class => [
                'class' => PublishedReferenceRepository::class,
                'shared' => true,
                'autowire' => true,
            ],
            ProjectPublishedReferencesListener::class => [
                'class' => ProjectPublishedReferencesListener::class,
                'shared' => true,
                'autowire' => true,
            ],
            DispatchWebhookListener::class => [
                'class' => DispatchWebhookListener::class,
                'shared' => true,
                'autowire' => true,
            ],
            PurgeCdnListener::class => [
                'class' => PurgeCdnListener::class,
                'shared' => true,
                'autowire' => true,
            ],
            SeoMetaChangedListener::class => [
                'class' => SeoMetaChangedListener::class,
                'shared' => true,
                'autowire' => true,
            ],
            ReindexSearchListener::class => [
                'class' => ReindexSearchListener::class,
                'shared' => true,
                'autowire' => true,
            ],
            CollectionAuditListener::class => [
                'class' => CollectionAuditListener::class,
                'shared' => true,
                'autowire' => true,
            ],
            ThemeAuditListener::class => [
                'class' => ThemeAuditListener::class,
                'shared' => true,
                'autowire' => true,
            ],
            AnalyticsBridgeListener::class => [
                'class' => AnalyticsBridgeListener::class,
                'shared' => true,
                'autowire' => true,
            ],
            MediaUsageProjector::class => [
                'class' => MediaUsageProjector::class,
                'shared' => true,
                'autowire' => true,
            ],
        ];
    }

    /**
     * Preview (the narrow draft door). Minter + reader derive the same APP_KEY signing
     * key; the controller wires the admin mint + public token read.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function previewServices(): array
    {
        return [
            PreviewMinter::class => [
                'class' => PreviewMinter::class,
                'shared' => true,
                'autowire' => true,
            ],
            PreviewReader::class => [
                'class' => PreviewReader::class,
                'shared' => true,
                'autowire' => true,
            ],
            PreviewSessionVerifier::class => [
                'class' => EnginePreviewSessionVerifier::class,
                'shared' => true,
                'autowire' => true,
            ],
            RichHtmlSanitizer::class => [
                'class' => TipTapHtmlSanitizer::class,
                'shared' => true,
                'autowire' => true,
            ],
            BlockEditableFieldResolver::class => [
                'class' => EngineBlockEditableFieldResolver::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Contracts\Content\BlockTypeLabels::class => [
                'class' => \Thallo\Core\Content\Blocks\DbBlockTypeLabels::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Contracts\Search\BlockTextExtractor::class => [
                'class' => \Thallo\Core\Content\Blocks\EngineBlockTextExtractor::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Contracts\Settings\SiteNameProvider::class => [
                'class'    => \Thallo\Core\Settings\EngineSiteNameProvider::class,
                'shared'   => true,
                'autowire' => true,
            ],
            SiteLogoProvider::class => [
                'class'    => EngineSiteLogoProvider::class,
                'shared'   => true,
                'autowire' => true,
            ],
            SiteFaviconProvider::class => [
                'class'    => EngineSiteFaviconProvider::class,
                'shared'   => true,
                'autowire' => true,
            ],
            // Live theme override (theme-setting spec §2): RAW-row provider —
            // the render pack's ActiveThemeSource soft-binds it.
            ThemeSettingProvider::class => [
                'class'    => EngineThemeSettingProvider::class,
                'shared'   => true,
                'autowire' => true,
            ],
            // Theme color config (theme-color-config spec §4): saved accent/neutral
            // provider — the render pack's ThemeAppearanceSource soft-binds it.
            ThemeAppearanceProvider::class => [
                'class'    => EngineThemeAppearanceProvider::class,
                'shared'   => true,
                'autowire' => true,
            ],
            // The palette (custom palette spec §2): the Custom neutral, dark base and brand slots.
            // One instance under both names, carrying the deployment's brand colour limit (spec §1).
            \Thallo\Contracts\Style\PaletteProvider::class => [
                'shared'  => true,
                'factory' => [self::class, 'makePaletteProvider'],
            ],
            \Thallo\Core\Settings\PaletteSettings::class => [
                'shared'  => true,
                'factory' => [self::class, 'makePaletteSettings'],
            ],
            // Global chrome regions (global-regions spec): storage + save
            // validation + the render-pack's soft-bound reader seam.
            RegionRepository::class => [
                'class'    => RegionRepository::class,
                'shared'   => true,
                'autowire' => true,
            ],
            RegionValidator::class => [
                'class'    => RegionValidator::class,
                'shared'   => true,
                'autowire' => true,
            ],
            RegionReader::class => [
                'class'    => EngineRegionReader::class,
                'shared'   => true,
                'autowire' => true,
            ],
            AdminUrlProvider::class => [
                'class'    => EngineAdminUrlProvider::class,
                'shared'   => true,
                'autowire' => true,
            ],
            MediaUrlResolver::class => [
                'shared' => true,
                'factory' => [self::class, 'makeMediaUrlResolver'],
            ],
            // A file's alt text and caption for rendered pages (the Image block's fallback).
            \Thallo\Contracts\Delivery\MediaTextResolver::class => [
                'shared' => true,
                'factory' => [self::class, 'makeMediaTextResolver'],
            ],
            // One object, two interfaces: the batch seam IS the single-url
            // resolver, so the servability predicate cannot drift between them.
            MediaUrlBatchResolver::class => [
                'shared' => true,
                'factory' => [self::class, 'makeMediaUrlBatchResolver'],
            ],
            MediaVariantUrlResolver::class => [
                'shared' => true,
                'factory' => [self::class, 'makeMediaVariantUrlResolver'],
            ],
            // The same object again: a product grid's images in one query, by the same rules.
            MediaVariantUrlBatchResolver::class => [
                'shared' => true,
                'factory' => [self::class, 'makeMediaVariantUrlBatchResolver'],
            ],
            // Factory (not autowire): the theme validator is a SOFT render-pack
            // binding — passed only when present, so core stays removability-clean.
            PreviewController::class => [
                'shared' => true,
                'factory' => [self::class, 'makePreviewController'],
            ],
            PreviewWorkingCopyStore::class => [
                'shared' => true,
                'factory' => [self::class, 'makePreviewWorkingCopyStore'],
            ],
            // A regions-stage session's baseline and working copy (regions-stage spec §4.2).
            \Thallo\Core\Content\Preview\RegionPreviewStore::class => [
                'shared' => true,
                'factory' => [self::class, 'makeRegionPreviewStore'],
            ],
            // The render pack reads a stage session's snapshot through the contract.
            \Thallo\Contracts\Delivery\RegionStageSnapshots::class => [
                'shared' => true,
                'factory' => [self::class, 'makeRegionStageSnapshots'],
            ],
            // The site style generation (visual builder spec §4.3): the per-site version of the
            // style-class definitions, incremented only by StyleClassRepository::write().
            \Thallo\Core\Content\Style\SiteStyleGeneration::class => [
                'class' => \Thallo\Core\Content\Style\SiteStyleGeneration::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Contracts\Style\StyleClassProvider::class => [
                'class' => \Thallo\Core\Content\Style\Classes\EngineStyleClassProvider::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Content\Style\Classes\StyleClassRepository::class => [
                'class' => \Thallo\Core\Content\Style\Classes\StyleClassRepository::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Content\Style\Classes\StyleClassReferenceGuard::class => [
                'class' => \Thallo\Core\Content\Style\Classes\StyleClassReferenceGuard::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Content\Style\Classes\StyleClassJobRepository::class => [
                'class' => \Thallo\Core\Content\Style\Classes\StyleClassJobRepository::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Content\Style\Classes\StyleClassJobRunner::class => [
                'class' => \Thallo\Core\Content\Style\Classes\StyleClassJobRunner::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Content\Style\Classes\StyleClassJobService::class => [
                'class' => \Thallo\Core\Content\Style\Classes\StyleClassJobService::class,
                'shared' => true,
                'autowire' => true,
            ],
        ];
    }

    public static function makePreviewController(ContainerInterface $container): PreviewController
    {
        return new PreviewController(
            $container->get(PreviewMinter::class),
            $container->get(PreviewReader::class),
            $container->get(ContentLocaleService::class),
            $container->get(ApplicationContext::class),
            $container->has(PreviewThemeValidator::class)
                ? $container->get(PreviewThemeValidator::class)
                : null,
            $container->get(PreviewWorkingCopyStore::class),
            $container->get(\Thallo\Core\Content\Layouts\EntryLayoutStatus::class),
            $container->get(\Thallo\Contracts\Fonts\FontLibraryReader::class),
        );
    }

    public static function makeSettingsConversion(
        ContainerInterface $container,
    ): \Thallo\Core\Content\Style\Conversion\SettingsConversion {
        $db = $container->get(Connection::class);
        $types = $container->get(\Thallo\Core\Content\Blocks\Sources\BlockContentTypes::class);
        $live = $container->get(\Thallo\Contracts\Content\LiveContentLock::class);
        return new \Thallo\Core\Content\Style\Conversion\SettingsConversion(
            // The shared sources, and the trashed entries' drafts and publications, which only the
            // conversion reads (every other walker leaves the trash alone).
            new \Thallo\Core\Content\Blocks\Sources\BlockDocumentSources(
                ...$container->get(\Thallo\Core\Content\Blocks\Sources\BlockDocumentSources::class)->all(),
                ...[
                    new \Thallo\Core\Content\Blocks\Sources\EntryDraftsSource($db, $types, true, $live),
                    new \Thallo\Core\Content\Blocks\Sources\PublishedEntriesSource(
                        $db,
                        $types,
                        $container->get(\Thallo\Core\Content\Repositories\VersionRepository::class),
                        $container->get(\Thallo\Core\Content\Repositories\ReferenceProjectionRepository::class),
                        true,
                        $live,
                    ),
                ],
            ),
            $container->get(\Thallo\Core\Content\Style\Conversion\Converter::class),
            $container->get(\Thallo\Core\Content\Blocks\Migration\BlockMigrationRepository::class),
            \Thallo\Core\Content\Style\Conversion\ConversionTables::shipped(),
            $container->get(\Thallo\Core\Content\Blocks\BlockTypeRepository::class),
            $container->has(\Glueful\Extensions\Contracts\Tenancy\TenantContextRunner::class)
                ? $container->get(\Glueful\Extensions\Contracts\Tenancy\TenantContextRunner::class)
                : null,
            $container->get(\Thallo\Tenancy\System\SystemFlags::class)->tenancyEnabled(),
            // Each workspace reads its own settings (its active theme among them).
            static fn () => $container->get(\Thallo\Core\Settings\SettingsStore::class)->clearCache(),
        );
    }

    public static function makeSettingsConverter(
        ContainerInterface $container,
    ): \Thallo\Core\Content\Style\Conversion\Converter {
        return new \Thallo\Core\Content\Style\Conversion\Converter(
            $container->get(\Thallo\Core\Content\Blocks\BlockTypeRepository::class),
            $container->get(\Thallo\Core\Content\Style\Classes\StyleClassRepository::class),
            // Without a renderer nothing is verified, and every block keeps its fields.
            $container->has(\Thallo\Contracts\Style\ShippedTemplateCheck::class)
                ? $container->get(\Thallo\Contracts\Style\ShippedTemplateCheck::class)
                : null,
        );
    }

    public static function makeLayoutReader(ContainerInterface $container): \Thallo\Contracts\Layouts\LayoutReader
    {
        return $container->get(\Thallo\Core\Content\Layouts\LayoutResolver::class);
    }

    public static function makeLayoutPreviewStore(
        ContainerInterface $container,
    ): \Thallo\Core\Content\Preview\LayoutPreviewStore {
        return new \Thallo\Core\Content\Preview\LayoutPreviewStore(
            $container->get(CacheStore::class),
            $container->get(\Thallo\Tenancy\Cache\TenantCacheSegment::class),
            $container->get(ApplicationContext::class),
        );
    }

    public static function makeEnginePublicRouteResolver(
        ContainerInterface $container,
    ): \Thallo\Core\Content\Delivery\EnginePublicRouteResolver {
        $resolver = $container->get(\Thallo\Contracts\Delivery\PublicRouteResolver::class);
        if (!$resolver instanceof \Thallo\Core\Content\Delivery\EnginePublicRouteResolver) {
            throw new \LogicException('The public route resolver is not the engine\'s.');
        }
        return $resolver;
    }

    public static function makeLayoutSaver(ContainerInterface $container): \Thallo\Core\Content\Layouts\LayoutSaver
    {
        return new \Thallo\Core\Content\Layouts\LayoutSaver(
            $container->get(Connection::class),
            $container->get(\Thallo\Core\Content\Layouts\LayoutWriteLock::class),
            $container->get(\Thallo\Core\Content\Layouts\LayoutRepository::class),
            $container->get(\Thallo\Core\Content\Layouts\LayoutValidator::class),
            $container->get(\Thallo\Core\Content\Preview\LayoutPreviewStore::class),
            $container->get(\Thallo\Core\Content\Layouts\LayoutChanges::class),
            $container->get(\Thallo\Core\Content\Palette\PaletteFence::class),
            $container->get(\Thallo\Core\Content\Palette\PaletteState::class),
            $container->get(\Thallo\Core\Content\Palette\PaletteNormalizer::class),
            $container->get(\Thallo\Contracts\Content\LiveContentLock::class),
        );
    }

    public static function makeWoff2FaceReader(): \Thallo\Core\Content\Fonts\Woff2FaceReader
    {
        return new \Thallo\Core\Content\Fonts\Woff2FaceReader(
            \Thallo\Core\Content\Fonts\Brotli\BrotliDecoders::best(),
        );
    }

    public static function makeFontLibrary(ContainerInterface $container): \Thallo\Core\Content\Fonts\FontLibrary
    {
        return new \Thallo\Core\Content\Fonts\FontLibrary(
            $container->get(\Glueful\Database\Connection::class),
            $container->get(\Thallo\Core\Content\Fonts\FontBlobFiles::class),
            $container->get(\Thallo\Core\Content\Fonts\Woff2FaceReader::class),
            $container->get(\Thallo\Tenancy\System\SystemFlags::class),
            $container->get(MediaUrlBatchResolver::class),
        );
    }

    public static function makeFontLibraryUpgradeStep(
        ContainerInterface $container,
    ): \Thallo\Core\Content\Fonts\FontLibraryUpgradeStep {
        $runner = \Glueful\Extensions\Contracts\Tenancy\TenantContextRunner::class;
        return new \Thallo\Core\Content\Fonts\FontLibraryUpgradeStep(
            $container->get(\Thallo\Core\Content\Fonts\FontLibraryUpgrade::class),
            $container->get(\Thallo\Tenancy\System\SystemFlags::class),
            $container->get(\Thallo\Core\Content\Fonts\FontLibrary::class),
            $container->has($runner) ? $container->get($runner) : null,
        );
    }

    public static function makeDocsSyncService(
        ContainerInterface $container,
    ): \Thallo\Core\Content\DocsSync\DocsSyncService {
        $opt = static fn (string $id): mixed => $container->has($id) ? $container->get($id) : null;
        $queue = $opt(\Glueful\Queue\QueueManager::class);
        $context = $opt(\Glueful\Bootstrap\ApplicationContext::class);
        $tenants = $opt(\Glueful\Extensions\Contracts\Tenancy\CurrentTenantResolver::class);
        $storage = $opt(\Glueful\Storage\StorageManager::class);
        return new \Thallo\Core\Content\DocsSync\DocsSyncService(
            $container->get(\Glueful\Database\Connection::class),
            $container->get(\Thallo\Core\Content\DocsSync\DocsSyncStore::class),
            $container->get(\Thallo\Core\Content\DocsSync\DocsSyncRunRepository::class),
            $queue instanceof \Glueful\Queue\QueueManager ? $queue : null,
            $context instanceof \Glueful\Bootstrap\ApplicationContext ? $context : null,
            $tenants instanceof \Glueful\Extensions\Contracts\Tenancy\CurrentTenantResolver ? $tenants : null,
            $storage instanceof \Glueful\Storage\StorageManager ? $storage : null,
        );
    }

    public static function makeDocsSyncRunner(
        ContainerInterface $container,
    ): \Thallo\Core\Content\DocsSync\DocsSyncRunner {
        $queue = $container->has(\Glueful\Queue\QueueManager::class)
            ? $container->get(\Glueful\Queue\QueueManager::class)
            : null;
        return new \Thallo\Core\Content\DocsSync\DocsSyncRunner(
            $container->get(\Glueful\Database\Connection::class),
            $container->get(\Thallo\Core\Content\DocsSync\DocsSyncStore::class),
            $container->get(\Thallo\Core\Content\DocsSync\DocsSyncRunRepository::class),
            new \Thallo\Core\Content\DocsSync\GithubClient(),
            $container->get(\Thallo\Importers\Markdown\MarkdownFolderImport::class),
            $container->get(\Glueful\Storage\StorageManager::class),
            $queue instanceof \Glueful\Queue\QueueManager ? $queue : null,
            $container->get(\Glueful\Bootstrap\ApplicationContext::class),
        );
    }

    public static function makeDocsSyncController(
        ContainerInterface $container,
    ): \Thallo\Core\Content\Http\Controllers\DocsSyncController {
        $cache = $container->has(\Glueful\Cache\CacheStore::class)
            ? $container->get(\Glueful\Cache\CacheStore::class)
            : null;
        return new \Thallo\Core\Content\Http\Controllers\DocsSyncController(
            $container->get(\Thallo\Core\Content\DocsSync\DocsSyncService::class),
            $container->get(\Thallo\Core\Content\DocsSync\DocsSyncStore::class),
            $container->get(\Thallo\Core\Content\DocsSync\DocsSyncRunRepository::class),
            new \Thallo\Core\Content\DocsSync\GithubClient(),
            $cache instanceof \Glueful\Cache\CacheStore ? $cache : null,
        );
    }

    public static function makeDocsSyncWorkspaces(
        ContainerInterface $container,
    ): \Thallo\Core\Content\DocsSync\DocsSyncWorkspaces {
        $runner = \Glueful\Extensions\Contracts\Tenancy\TenantContextRunner::class;
        $logger = $container->has(\Psr\Log\LoggerInterface::class)
            ? $container->get(\Psr\Log\LoggerInterface::class)
            : null;
        return new \Thallo\Core\Content\DocsSync\DocsSyncWorkspaces(
            $container->has($runner) ? $container->get($runner) : null,
            $container->get(\Thallo\Tenancy\System\SystemFlags::class)->tenancyEnabled(),
            $logger instanceof \Psr\Log\LoggerInterface ? $logger : null,
        );
    }

    public static function makeDocsSyncScheduleStep(
        ContainerInterface $container,
    ): \Thallo\Core\Content\DocsSync\DocsSyncScheduleStep {
        return new \Thallo\Core\Content\DocsSync\DocsSyncScheduleStep(
            $container->get(\Glueful\Bootstrap\ApplicationContext::class),
        );
    }

    /**
     * Never throws: without the render pack, or with a service it needs that cannot be built here, the repair
     * does nothing, so it never fails the block list, a new workspace or provision.
     */
    public static function makeThemeBlockRepairs(
        ContainerInterface $container,
    ): \Thallo\Contracts\ThemeBlocks\ThemeBlockRepairs {
        $rendered = [
            \Thallo\Contracts\Themes\ThemeActivationCheck::class,
            \Thallo\Contracts\ThemeBlocks\ThemeBlocksOfChoice::class,
            \Thallo\Contracts\Themes\ThemeChangeLock::class,
            \Thallo\Contracts\Themes\UndrawnBlocks::class,
        ];
        foreach ($rendered as $id) {
            if (!$container->has($id)) {
                return new \Thallo\Core\Content\Blocks\Theme\NoThemeBlockRepairs();
            }
        }
        $runner = \Glueful\Extensions\Contracts\Tenancy\TenantContextRunner::class;
        try {
            return new \Thallo\Core\Content\Blocks\Theme\ThemeBlockRepair(
                $container->get(\Glueful\Bootstrap\ApplicationContext::class),
                $container->get(\Thallo\Core\Settings\SettingsStore::class),
                $container->get(\Thallo\Contracts\Themes\ThemeActivationCheck::class),
                $container->get(\Thallo\Contracts\ThemeBlocks\ThemeBlocksOfChoice::class),
                $container->get(\Thallo\Contracts\Themes\ThemeChangeLock::class),
                $container->get(\Glueful\Database\Connection::class),
                $container->get(\Thallo\Core\Content\Blocks\BlockTypeRepository::class),
                $container->get(\Thallo\Core\Content\Blocks\Migration\BlockMigrationRepository::class),
                $container->get(\Thallo\Tenancy\Cache\TenantCacheSegment::class),
                $container->get(\Glueful\Cache\CacheStore::class),
                $container->get(\Thallo\Contracts\Themes\UndrawnBlocks::class),
                $container->has($runner) ? $container->get($runner) : null,
            );
        } catch (\Throwable $e) {
            return new \Thallo\Core\Content\Blocks\Theme\NoThemeBlockRepairs(
                "A theme's blocks cannot be repaired here: " . $e->getMessage(),
            );
        }
    }

    public static function makeThemeBlocksScheduleStep(
        ContainerInterface $container,
    ): \Thallo\Core\Content\Blocks\Theme\ThemeBlocksScheduleStep {
        return new \Thallo\Core\Content\Blocks\Theme\ThemeBlocksScheduleStep(
            $container->get(\Glueful\Bootstrap\ApplicationContext::class),
        );
    }

    public static function makeFontLibraryReader(
        ContainerInterface $container,
    ): \Thallo\Contracts\Fonts\FontLibraryReader {
        return $container->get(\Thallo\Core\Content\Fonts\FontLibrary::class);
    }

    public static function makeLayoutChanges(ContainerInterface $container): \Thallo\Core\Content\Layouts\LayoutChanges
    {
        return new \Thallo\Core\Content\Layouts\LayoutChanges(
            $container->get(\Thallo\Core\Content\Layouts\LayoutResolver::class),
            $container->get(\Thallo\Contracts\Layouts\LayoutSurfaceRegistry::class),
            $container->has(\Thallo\Contracts\Delivery\RenderedPageCachePurge::class)
                ? $container->get(\Thallo\Contracts\Delivery\RenderedPageCachePurge::class)
                : null,
            $container->has(\Glueful\Events\EventService::class)
                ? $container->get(\Glueful\Events\EventService::class)
                : null,
            $container->has(\Thallo\Tenancy\System\SystemFlags::class)
                ? $container->get(\Thallo\Tenancy\System\SystemFlags::class)
                : null,
            $container->has(\Glueful\Extensions\Contracts\Tenancy\CurrentTenantResolver::class)
                ? $container->get(\Glueful\Extensions\Contracts\Tenancy\CurrentTenantResolver::class)
                : null,
            $container->get(ApplicationContext::class),
        );
    }

    public static function makeLayoutStageSnapshots(
        ContainerInterface $container,
    ): \Thallo\Contracts\Layouts\LayoutStageSnapshots {
        return $container->get(\Thallo\Core\Content\Preview\LayoutPreviewStore::class);
    }

    public static function makeLayoutSurfaceRegistry(
        ContainerInterface $container,
    ): \Thallo\Contracts\Layouts\LayoutSurfaceRegistry {
        return $container->get(\Thallo\Core\Content\Layouts\LayoutSurfaces::class);
    }

    public static function makeBlockDocumentSources(
        ContainerInterface $container,
    ): \Thallo\Core\Content\Blocks\Sources\BlockDocumentSources {
        return new \Thallo\Core\Content\Blocks\Sources\BlockDocumentSources(
            $container->get(\Thallo\Core\Content\Blocks\Sources\EntryDraftsSource::class),
            $container->get(\Thallo\Core\Content\Blocks\Sources\PublishedEntriesSource::class),
            $container->get(\Thallo\Core\Content\Blocks\Sources\EntryVersionsSource::class),
            $container->get(\Thallo\Core\Content\Blocks\Sources\RegionsSource::class),
            $container->get(\Thallo\Core\Content\Blocks\Sources\SavedSectionsSource::class),
            $container->get(\Thallo\Core\Content\Blocks\Sources\LayoutsSource::class),
        );
    }

    public static function makeLayoutsSource(
        ContainerInterface $container,
    ): \Thallo\Core\Content\Blocks\Sources\LayoutsSource {
        return new \Thallo\Core\Content\Blocks\Sources\LayoutsSource(
            $container->get(Connection::class),
            $container->get(\Thallo\Core\Content\Layouts\LayoutRepository::class),
            $container->get(\Thallo\Core\Content\Layouts\LayoutChanges::class),
        );
    }

    public static function makeLayoutBindings(
        ContainerInterface $container,
    ): \Thallo\Core\Content\Layouts\LayoutBindings {
        return new \Thallo\Core\Content\Layouts\LayoutBindings(
            $container->get(Connection::class),
            $container->get(\Thallo\Core\Content\Layouts\LayoutRepository::class),
            $container->get(\Thallo\Core\Content\Layouts\LayoutWriteLock::class),
            $container->get(\Thallo\Contracts\Layouts\LayoutSurfaceRegistry::class),
            $container->get(\Thallo\Core\Content\Layouts\LayoutChanges::class),
        );
    }

    public static function makeBlockBackfillRunner(ContainerInterface $container): BlockBackfillRunner
    {
        return new BlockBackfillRunner(
            $container->get(\Glueful\Database\Connection::class),
            $container->get(\Thallo\Core\Content\Blocks\Migration\BlockMigrationRepository::class),
            $container->get(\Thallo\Core\Content\Blocks\BlockTypeRepository::class),
            $container->get(\Thallo\Core\Content\Blocks\Migration\BlockInstanceWalker::class),
            $container,
            $container->get(\Thallo\Core\Content\Blocks\Sources\BlockDocumentSources::class),
            $container->has(\Thallo\Contracts\Tenancy\WriteBarrier::class)
                ? $container->get(\Thallo\Contracts\Tenancy\WriteBarrier::class)
                : null,
            $container->get(\Thallo\Contracts\Content\LiveContentLock::class),
        );
    }

    public static function makePreviewWorkingCopyStore(ContainerInterface $container): PreviewWorkingCopyStore
    {
        return new PreviewWorkingCopyStore(
            $container->get(CacheStore::class),
            $container->get(\Thallo\Tenancy\Cache\TenantCacheSegment::class),
            $container->get(ApplicationContext::class),
        );
    }

    public static function makeRegionPreviewStore(
        ContainerInterface $container,
    ): \Thallo\Core\Content\Preview\RegionPreviewStore {
        return new \Thallo\Core\Content\Preview\RegionPreviewStore(
            $container->get(CacheStore::class),
            $container->get(\Thallo\Tenancy\Cache\TenantCacheSegment::class),
            $container->get(ApplicationContext::class),
        );
    }

    public static function makeRegionStageSnapshots(
        ContainerInterface $container,
    ): \Thallo\Contracts\Delivery\RegionStageSnapshots {
        return $container->get(\Thallo\Core\Content\Preview\RegionPreviewStore::class);
    }

    public static function makeSystemKeyReconciler(ContainerInterface $container): SystemKeyReconcilerContract
    {
        return $container->get(SystemKeyReconciler::class);
    }

    public static function makeTenantBlobPolicy(ContainerInterface $container): TenantBlobPolicy
    {
        $resolver = $container->has(CurrentTenantResolver::class)
            ? $container->get(CurrentTenantResolver::class)
            : null;

        return new TenantBlobPolicy(
            $container->get(ApplicationContext::class),
            $container->get(Connection::class),
            $container->get(SystemFlags::class),
            $container->get(TenantRuntimeReadiness::class),
            $container->get(WriteBarrier::class),
            $resolver,
            $container->has(\Thallo\Contracts\Tenancy\TenantWriteScope::class)
                ? $container->get(\Thallo\Contracts\Tenancy\TenantWriteScope::class)
                : null,
        );
    }

    public static function makeBlobCreatedHook(ContainerInterface $container): BlobCreatedHook
    {
        return $container->get(TenantBlobPolicy::class);
    }

    public static function makeBlobAccessPolicy(ContainerInterface $container): BlobAccessPolicy
    {
        return $container->get(TenantBlobPolicy::class);
    }

    public static function makeBlobPublicUrlProvider(ContainerInterface $container): BlobPublicUrlProvider
    {
        return new TenantBlobPublicUrlProvider(
            $container->get(ApplicationContext::class),
            $container->get(Connection::class),
            $container->get(SystemFlags::class),
            $container->has(FullTenantResolutionReadiness::class)
                ? $container->get(FullTenantResolutionReadiness::class)
                : null,
            $container->has(TenantAdministration::class)
                ? $container->get(TenantAdministration::class)
                : null,
            $container->has(TenantDomainAdministration::class)
                ? $container->get(TenantDomainAdministration::class)
                : null,
        );
    }

    public static function makeCanonicalPublicOriginResolver(
        ContainerInterface $container
    ): CanonicalPublicOriginResolver {
        return new ThalloCanonicalPublicOriginResolver(
            $container->get(SystemFlags::class),
            $container->has(CurrentTenantResolver::class)
                ? $container->get(CurrentTenantResolver::class)
                : null,
            $container->has(TenantAdministration::class)
                ? $container->get(TenantAdministration::class)
                : null,
            $container->has(TenantDomainAdministration::class)
                ? $container->get(TenantDomainAdministration::class)
                : null,
        );
    }

    public static function makeBlobRouteMiddlewareProvider(
        ContainerInterface $container
    ): BlobRouteMiddlewareProvider {
        return new TenantBlobRouteMiddlewareProvider();
    }

    public static function makeMediaUrlResolver(ContainerInterface $container): EngineMediaUrlResolver
    {
        $context = $container->get(ApplicationContext::class);
        return new EngineMediaUrlResolver(
            $container->get(Connection::class),
            api_prefix($context) . '/blobs',
            (bool) config($context, 'uploads.enabled', true),
            config($context, 'uploads.access', 'private'),
        );
    }

    /** The batch interface resolves to the SHARED MediaUrlResolver instance. */
    public static function makeMediaUrlBatchResolver(ContainerInterface $container): EngineMediaUrlResolver
    {
        return $container->get(MediaUrlResolver::class);
    }

    public static function makeMediaVariantUrlResolver(ContainerInterface $container): EngineMediaVariantUrlResolver
    {
        $context = $container->get(ApplicationContext::class);
        // Candidate-generation gate mirrors UploadController::serveBlob's own check
        // (spec §3): a processor is bound AND uploads.image_processing.enabled. The resolver
        // itself stays bound so its MIME gate still omits invalid media. Incapable → valid
        // images degrade to {src, srcset: null}; never fabricate ?width= URLs.
        $capable = $container->has(MediaProcessorInterface::class)
            && (bool) config($context, 'uploads.image_processing.enabled', true);

        // WebP copies: the serve endpoint must accept the format and the image driver encode it.
        $webp = $capable
            && in_array('webp', (array) config($context, 'uploads.image_processing.allowed_formats', []), true)
            && self::canEncodeWebp((string) config($context, 'image.driver', 'gd'));

        return new EngineMediaVariantUrlResolver(
            $container->get(Connection::class),
            api_prefix($context) . '/blobs',
            (bool) config($context, 'uploads.enabled', true),
            config($context, 'uploads.access', 'private'),
            (int) config($context, 'uploads.image_processing.max_width', 2048),
            $capable,
            $webp,
        );
    }

    /** The batch interface resolves to the SHARED MediaVariantUrlResolver instance. */
    public static function makeMediaVariantUrlBatchResolver(
        ContainerInterface $container,
    ): EngineMediaVariantUrlResolver {
        return $container->get(MediaVariantUrlResolver::class);
    }

    /**
     * Whether the image driver glueful/media builds can write WebP: Imagick when it is chosen
     * and installed (glueful/media falls back to GD otherwise), else GD's imagewebp().
     */
    public static function canEncodeWebp(string $driver): bool
    {
        if ($driver === 'imagick' && class_exists(\Imagick::class)) {
            return \Imagick::queryFormats('WEBP') !== [];
        }
        return function_exists('imagewebp');
    }

    /**
     * Full-graph snapshot export/import (the core `thallo.content` engine, tagged for the
     * import-export adapter registry) plus the admin import/export controller.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function importExportServices(): array
    {
        return [
            ContentExporter::class => [
                'class' => ContentExporter::class,
                'shared' => true,
                'autowire' => true,
                'tags' => ['import_export.exporter'],
            ],
            ContentImporter::class => [
                'class' => ContentImporter::class,
                'shared' => true,
                'autowire' => true,
                'tags' => ['import_export.importer'],
            ],
            ImportExportController::class => [
                'class' => ImportExportController::class,
                'shared' => true,
                'autowire' => true,
            ],
        ];
    }

    /**
     * Background maintenance services: version retention pruning, destructive-schema
     * backfill, and the scheduled publish/unpublish runner.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function maintenanceServices(): array
    {
        return [
            VersionPruner::class => [
                'class' => VersionPruner::class,
                'shared' => true,
                'autowire' => true,
            ],
            BackfillRunner::class => [
                'class' => BackfillRunner::class,
                'shared' => true,
                'autowire' => true,
            ],
            FilterIndexJobDispatcher::class => [
                'class' => FilterIndexJobDispatcher::class,
                'shared' => true,
                'autowire' => true,
            ],
            ScheduleRunner::class => [
                'class' => ScheduleRunner::class,
                'shared' => true,
                'autowire' => true,
            ],
        ];
    }

    /**
     * Content-domain HTTP controllers, plus RequirePermission under the
     * `content_permission` container alias — how `->middleware('content_permission:...')`
     * resolves (Router::resolveMiddleware() does container->get('content_permission')).
     *
     * @return array<string, array<string, mixed>>
     */
    private static function contentControllerServices(): array
    {
        return [
            \Thallo\Core\Content\Http\Controllers\DocsSetupController::class => [
                'class' => \Thallo\Core\Content\Http\Controllers\DocsSetupController::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Content\Http\Controllers\PatternController::class => [
                'class' => \Thallo\Core\Content\Http\Controllers\PatternController::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Content\Http\Controllers\SavedSectionController::class => [
                'class' => \Thallo\Core\Content\Http\Controllers\SavedSectionController::class,
                'shared' => true,
                'autowire' => true,
            ],
            // The font library (block typeface spec §2.3): faces read from WOFF2 files with Thallo's
            // bounded Brotli port; the library is also the render pack's FontLibraryReader.
            \Thallo\Core\Content\Fonts\Woff2FaceReader::class => [
                'factory' => [self::class, 'makeWoff2FaceReader'],
                'shared' => true,
            ],
            \Thallo\Core\Content\Fonts\FontBlobCheck::class => [
                'class' => \Thallo\Core\Content\Fonts\FontBlobCheck::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Content\Fonts\FontBlobFiles::class => [
                'class' => \Thallo\Core\Content\Fonts\StorageFontBlobFiles::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Content\Fonts\FontLibrary::class => [
                'factory' => [self::class, 'makeFontLibrary'],
                'shared' => true,
            ],
            \Thallo\Contracts\Fonts\FontLibraryReader::class => [
                'factory' => [self::class, 'makeFontLibraryReader'],
                'shared' => true,
            ],
            // Appearance's Custom from the library (spec §2.7–§2.8): the lock every assignment
            // writer takes, and provision's one-time upgrade of the old uploads.
            \Thallo\Core\Content\Fonts\FontUsage::class => [
                'class' => \Thallo\Core\Content\Fonts\FontUsage::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Content\Palette\ColorTokenWalker::class => [
                'class' => \Thallo\Core\Content\Palette\ColorTokenWalker::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Content\Palette\PaletteResponseFields::class => [
                'class' => \Thallo\Core\Content\Palette\PaletteResponseFields::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Content\Services\DraftRestore::class => [
                'class' => \Thallo\Core\Content\Services\DraftRestore::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Content\Palette\PaletteReplacements::class => [
                'class' => \Thallo\Core\Content\Palette\PaletteReplacements::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Content\Palette\PaletteNormalizer::class => [
                'class' => \Thallo\Core\Content\Palette\PaletteNormalizer::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Content\Palette\PaletteFence::class => [
                'class' => \Thallo\Core\Content\Palette\PaletteFence::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Content\Palette\PaletteState::class => [
                'class' => \Thallo\Core\Content\Palette\PaletteState::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Content\Palette\PaletteJobRepository::class => [
                'class' => \Thallo\Core\Content\Palette\PaletteJobRepository::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Content\DocsSync\DocsSyncStore::class => [
                'class' => \Thallo\Core\Content\DocsSync\DocsSyncStore::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Content\DocsSync\DocsSyncRunRepository::class => [
                'class' => \Thallo\Core\Content\DocsSync\DocsSyncRunRepository::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Content\DocsSync\DocsSyncService::class => [
                'factory' => [self::class, 'makeDocsSyncService'],
                'shared' => true,
            ],
            \Thallo\Core\Content\Http\Controllers\DocsSyncController::class => [
                'factory' => [self::class, 'makeDocsSyncController'],
                'shared' => true,
            ],
            \Thallo\Core\Content\DocsSync\DocsSyncRunner::class => [
                'factory' => [self::class, 'makeDocsSyncRunner'],
                'shared' => false,
            ],
            \Thallo\Core\Content\DocsSync\DocsSyncWorkspaces::class => [
                'factory' => [self::class, 'makeDocsSyncWorkspaces'],
                'shared' => false,
            ],
            \Thallo\Core\Content\DocsSync\DocsSyncScheduleStep::class => [
                'factory' => [self::class, 'makeDocsSyncScheduleStep'],
                'shared' => true,
            ],
            \Thallo\Contracts\Style\PaletteStatusReader::class => [
                'class' => \Thallo\Core\Content\Palette\EnginePaletteStatusReader::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Contracts\Style\PaletteHistoryReader::class => [
                'class' => \Thallo\Core\Content\Palette\EnginePaletteHistoryReader::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Content\Palette\BrandColorUsage::class => [
                'class' => \Thallo\Core\Content\Palette\BrandColorUsage::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Content\Palette\Http\PaletteController::class => [
                'class' => \Thallo\Core\Content\Palette\Http\PaletteController::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Content\Palette\PaletteMutations::class => [
                'shared' => true,
                'factory' => [self::class, 'makePaletteMutations'],
            ],
            // Replace with… (custom palette spec §4.4): the documents it rewrites, the job and its runner.
            \Thallo\Core\Content\Palette\Sources\RegionSettingsSource::class => [
                'class' => \Thallo\Core\Content\Palette\Sources\RegionSettingsSource::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Content\Palette\Sources\LayoutSettingsSource::class => [
                'class' => \Thallo\Core\Content\Palette\Sources\LayoutSettingsSource::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Content\Palette\Sources\StyleClassesSource::class => [
                'class' => \Thallo\Core\Content\Palette\Sources\StyleClassesSource::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Content\Palette\PaletteDocumentSources::class => [
                'shared' => true,
                'factory' => [self::class, 'makePaletteDocumentSources'],
            ],
            \Thallo\Core\Content\Palette\PaletteCacheEffects::class => [
                'class' => \Thallo\Core\Content\Palette\PaletteCacheEffects::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Content\Palette\PaletteReplaceService::class => [
                'class' => \Thallo\Core\Content\Palette\PaletteReplaceService::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Content\Palette\PaletteReplaceRunner::class => [
                'shared' => true,
                'factory' => [self::class, 'makePaletteReplaceRunner'],
            ],
            \Thallo\Core\Content\Fonts\Http\FontLibraryController::class => [
                'class' => \Thallo\Core\Content\Fonts\Http\FontLibraryController::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Settings\AppearanceLock::class => [
                'class' => \Thallo\Core\Settings\AppearanceLock::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Content\Fonts\FontLibraryUpgrade::class => [
                'class' => \Thallo\Core\Content\Fonts\FontLibraryUpgrade::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Content\Fonts\FontLibraryUpgradeStep::class => [
                'factory' => [self::class, 'makeFontLibraryUpgradeStep'],
                'shared' => true,
            ],
            \Thallo\Contracts\Content\LiveContentLock::class => [
                'class' => \Thallo\Core\Content\Live\PgLiveContentLock::class,
                'shared' => true,
                'arguments' => ['@' . Connection::class],
            ],
            \Thallo\Core\Content\Layouts\LayoutWriteLock::class => [
                'class' => \Thallo\Core\Content\Layouts\LayoutWriteLock::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Content\Layouts\LayoutRepository::class => [
                'class' => \Thallo\Core\Content\Layouts\LayoutRepository::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Content\Layouts\LayoutResolver::class => [
                'class' => \Thallo\Core\Content\Layouts\LayoutResolver::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Content\Layouts\LayoutChanges::class => [
                'factory' => [self::class, 'makeLayoutChanges'],
                'shared' => true,
            ],
            \Thallo\Contracts\Layouts\LayoutReader::class => [
                'shared' => true,
                'factory' => [self::class, 'makeLayoutReader'],
            ],
            \Thallo\Core\Content\Layouts\EntrySurface::class => [
                'class' => \Thallo\Core\Content\Layouts\EntrySurface::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Content\Layouts\ListingSurface::class => [
                'class' => \Thallo\Core\Content\Layouts\ListingSurface::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Content\Layouts\ArchiveSurface::class => [
                'class' => \Thallo\Core\Content\Layouts\ArchiveSurface::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Content\Layouts\LayoutSurfaces::class => [
                'class' => \Thallo\Core\Content\Layouts\LayoutSurfaces::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Contracts\Layouts\LayoutSurfaceRegistry::class => [
                'shared' => true,
                'factory' => [self::class, 'makeLayoutSurfaceRegistry'],
            ],
            \Thallo\Core\Content\Preview\LayoutPreviewStore::class => [
                'shared' => true,
                'factory' => [self::class, 'makeLayoutPreviewStore'],
            ],
            \Thallo\Contracts\Layouts\LayoutStageSnapshots::class => [
                'shared' => true,
                'factory' => [self::class, 'makeLayoutStageSnapshots'],
            ],
            \Thallo\Core\Content\Layouts\LayoutSaver::class => [
                'shared' => true,
                'factory' => [self::class, 'makeLayoutSaver'],
            ],
            \Thallo\Core\Http\Controllers\LayoutAdminController::class => [
                'class' => \Thallo\Core\Http\Controllers\LayoutAdminController::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Http\Controllers\LayoutPreviewController::class => [
                'class' => \Thallo\Core\Http\Controllers\LayoutPreviewController::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Content\Layouts\EntryLayoutStatus::class => [
                'class' => \Thallo\Core\Content\Layouts\EntryLayoutStatus::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Content\Layouts\RequiredBlockClassGuard::class => [
                'class' => \Thallo\Core\Content\Layouts\RequiredBlockClassGuard::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Content\Layouts\LayoutTargets::class => [
                'class' => \Thallo\Core\Content\Layouts\LayoutTargets::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Content\Layouts\LayoutFieldLabels::class => [
                'class' => \Thallo\Core\Content\Layouts\LayoutFieldLabels::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Content\Layouts\LayoutValidator::class => [
                'class' => \Thallo\Core\Content\Layouts\LayoutValidator::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Content\Patterns\SavedSectionRepository::class => [
                'class' => \Thallo\Core\Content\Patterns\SavedSectionRepository::class,
                'shared' => true,
                'autowire' => true,
            ],
            BlockTypeController::class => [
                'class' => BlockTypeController::class,
                'shared' => true,
                'autowire' => true,
            ],
            BlockMigrationController::class => [
                'class' => BlockMigrationController::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Content\Http\Controllers\StyleClassController::class => [
                'class' => \Thallo\Core\Content\Http\Controllers\StyleClassController::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Content\Style\Classes\StyleClassUsage::class => [
                'class' => \Thallo\Core\Content\Style\Classes\StyleClassUsage::class,
                'shared' => true,
                'autowire' => true,
            ],
            ContentTypeController::class => [
                'class' => ContentTypeController::class,
                'shared' => true,
                'autowire' => true,
            ],
            MigrationController::class => [
                'class' => MigrationController::class,
                'shared' => true,
                'autowire' => true,
            ],
            EntryController::class => [
                'class' => EntryController::class,
                'shared' => true,
                'autowire' => true,
            ],
            PublicationController::class => [
                'class' => PublicationController::class,
                'shared' => true,
                'autowire' => true,
            ],
            RedirectController::class => [
                'class' => RedirectController::class,
                'shared' => true,
                'autowire' => true,
            ],
            ScheduleController::class => [
                'class' => ScheduleController::class,
                'shared' => true,
                'autowire' => true,
            ],
            LocaleAdminController::class => [
                'class' => LocaleAdminController::class,
                'shared' => true,
                'autowire' => true,
            ],
            RequirePermission::class => [
                'factory' => [self::class, 'makeRequirePermission'],
                'shared' => true,
                'alias' => ['content_permission'],
            ],
            \Thallo\Core\Content\Fonts\Http\FontLibraryBlobGuard::class => [
                'class' => \Thallo\Core\Content\Fonts\Http\FontLibraryBlobGuard::class,
                'shared' => true,
                'autowire' => true,
                'alias' => ['font_library_blob_guard'],
            ],
            PermissionRequirementAuthority::class => [
                'factory' => [self::class, 'makePermissionRequirementAuthority'],
                'shared' => true,
                // Task 8 (admin-commerce-area plan, slice 3): aliased to the neutral
                // Thallo\Contracts\Authorization\PermissionRequirementAuthority contract so a
                // first-party pack (e.g. thallo-commerce's `/meta` endpoint) can depend on the
                // SAME shared instance without referencing this `Thallo\Core\` namespace directly — packs
                // may not depend on the engine app. The alias belongs on THIS (the concrete)
                // definition, not a separate binding for the contract — mirrors
                // packSlugLifecycleAuthorityDefinition()'s identical reasoning in
                // CommerceIntegrationServiceProvider.
                'alias' => [PermissionRequirementAuthorityContract::class],
            ],
            AdminTenantBindingMiddleware::class => [
                'factory' => [self::class, 'makeAdminTenantBinding'],
                'shared' => true,
                'alias' => ['admin_tenant_binding'],
            ],
            RoleMatrix::class => [
                'class' => RoleMatrix::class,
                'shared' => true,
                'autowire' => true,
            ],
            CapabilityCatalog::class => [
                'class' => CapabilityCatalog::class,
                'shared' => true,
                'autowire' => true,
            ],
            // The catalog IS the production PermissionImplicationSource (its `implies`
            // vocabulary drives satisfiersFor()) — bind through a factory that resolves
            // the SAME shared CapabilityCatalog instance rather than a second one.
            PermissionImplicationSource::class => [
                'factory' => [self::class, 'makePermissionImplicationSource'],
                'shared' => true,
            ],
            PolicyManifest::class => [
                'class' => PolicyManifest::class,
                'shared' => true,
                'autowire' => true,
            ],
            TenantRoleOverrideRepository::class => [
                'class' => TenantRoleOverrideRepository::class,
                'shared' => true,
                'autowire' => true,
            ],
            TenantRoleRepository::class => [
                'class' => TenantRoleRepository::class,
                'shared' => true,
                'autowire' => true,
            ],
            BuiltinRoleAvailabilityRepository::class => [
                'class' => BuiltinRoleAvailabilityRepository::class,
                'shared' => true,
                'autowire' => true,
            ],
            TenantRoleLifecycle::class => [
                'class' => TenantRoleLifecycle::class,
                'shared' => true,
                'autowire' => true,
            ],
            ThalloMembershipRoleAuthority::class => [
                'class' => ThalloMembershipRoleAuthority::class,
                'shared' => true,
                'autowire' => true,
            ],
            EffectiveRoleEvaluator::class => [
                'class' => EffectiveRoleEvaluator::class,
                'shared' => true,
                'autowire' => true,
            ],
            EffectiveRoleMatrix::class => [
                'class' => EffectiveRoleMatrix::class,
                'shared' => true,
                'autowire' => true,
            ],
            TenantRolePolicyMutator::class => [
                'class' => TenantRolePolicyMutator::class,
                'shared' => true,
                'autowire' => true,
            ],
            RolePolicyDiagnostics::class => [
                'class' => RolePolicyDiagnostics::class,
                'shared' => true,
                'autowire' => true,
            ],
            RolePolicyDiagnosticsContract::class => [
                'class' => RolePolicyDiagnostics::class,
                'shared' => true,
                'autowire' => true,
            ],
            TenantMembershipRoleReader::class => [
                'factory' => [self::class, 'makeMembershipRoleReader'],
                'shared' => true,
            ],
            OperatorBypass::class => [
                'factory' => [self::class, 'makeOperatorBypass'],
                'shared' => true,
            ],
            AuthenticatedPrincipalResolver::class => [
                'class' => AuthenticatedPrincipalResolver::class,
                'shared' => true,
                'autowire' => true,
            ],
            PermissionAuthority::class => [
                'class' => PermissionAuthority::class,
                'shared' => true,
                'autowire' => true,
            ],
            ThemeChangeAuthority::class => [
                'class' => WorkspaceThemeAuthority::class,
                'shared' => true,
                'autowire' => true,
            ],
        ];
    }

    public static function makeMembershipRoleReader(ContainerInterface $container): TenantMembershipRoleReader
    {
        return new TenantMembershipRoleReader(
            $container->get(ApplicationContext::class),
            $container->has(CurrentTenantResolver::class)
                ? $container->get(CurrentTenantResolver::class)
                : null,
        );
    }

    public static function makeOperatorBypass(ContainerInterface $container): OperatorBypass
    {
        $permissions = $container->has(PermissionManager::class)
            ? $container->get(PermissionManager::class)
            : ($container->has('permission.manager') ? $container->get('permission.manager') : null);
        return new OperatorBypass(
            $container->get(ApplicationContext::class),
            $permissions instanceof PermissionManager ? $permissions : null,
            $container->has(AuditRecorderInterface::class)
                ? $container->get(AuditRecorderInterface::class)
                : null,
        );
    }

    /** What Replace rewrites (custom palette spec §4.4): every current document, never history. */
    public static function makePaletteDocumentSources(
        ContainerInterface $container,
    ): \Thallo\Core\Content\Palette\PaletteDocumentSources {
        return new \Thallo\Core\Content\Palette\PaletteDocumentSources(
            $container->get(\Thallo\Core\Content\Blocks\Sources\EntryDraftsSource::class),
            $container->get(\Thallo\Core\Content\Blocks\Sources\PublishedEntriesSource::class),
            $container->get(\Thallo\Core\Content\Blocks\Sources\RegionsSource::class),
            $container->get(\Thallo\Core\Content\Blocks\Sources\SavedSectionsSource::class),
            $container->get(\Thallo\Core\Content\Blocks\Sources\LayoutsSource::class),
            $container->get(\Thallo\Core\Content\Palette\Sources\RegionSettingsSource::class),
            $container->get(\Thallo\Core\Content\Palette\Sources\LayoutSettingsSource::class),
            $container->get(\Thallo\Core\Content\Palette\Sources\StyleClassesSource::class),
        );
    }

    /** The replace job's runner (custom palette spec §4.4); its audit entry and event are optional. */
    public static function makePaletteReplaceRunner(
        ContainerInterface $container,
    ): \Thallo\Core\Content\Palette\PaletteReplaceRunner {
        return new \Thallo\Core\Content\Palette\PaletteReplaceRunner(
            $container->get(\Glueful\Database\Connection::class),
            $container->get(\Thallo\Core\Content\Palette\PaletteJobRepository::class),
            $container->get(\Thallo\Core\Content\Palette\PaletteDocumentSources::class),
            $container->get(\Thallo\Core\Content\Palette\PaletteFence::class),
            $container->get(\Thallo\Core\Content\Palette\PaletteState::class),
            $container->get(\Thallo\Core\Content\Palette\PaletteNormalizer::class),
            $container->get(\Thallo\Core\Content\Palette\ColorTokenWalker::class),
            $container->get(\Thallo\Core\Content\Palette\BrandColorUsage::class),
            $container->get(\Thallo\Core\Settings\GeneralSettings::class),
            $container->get(\Thallo\Core\Content\Palette\PaletteCacheEffects::class),
            $container->has(EventService::class) ? $container->get(EventService::class) : null,
            $container->has(AuditRecorderInterface::class)
                ? $container->get(AuditRecorderInterface::class)
                : null,
            $container->get(\Thallo\Core\Content\Blocks\BlockTypeRepository::class),
            $container->get(\Thallo\Contracts\Style\BlockStyleRegistry::class),
            $container->get(\Thallo\Core\Content\Repositories\VersionRepository::class),
        );
    }

    /** The palette from general settings, under the deployment's brand colour limit (custom palette spec §1). */
    public static function makePaletteSettings(ContainerInterface $container): \Thallo\Core\Settings\PaletteSettings
    {
        return new \Thallo\Core\Settings\PaletteSettings(
            $container->get(\Thallo\Core\Settings\GeneralSettings::class),
            \Thallo\Core\Settings\PaletteSettings::limitFrom(
                config(
                    $container->get(ApplicationContext::class),
                    'theme.brand_colors.max',
                    \Thallo\Contracts\Style\Palette::DEFAULT_LIMIT,
                ),
            ),
        );
    }

    public static function makePaletteProvider(ContainerInterface $container): \Thallo\Contracts\Style\PaletteProvider
    {
        return $container->get(\Thallo\Core\Settings\PaletteSettings::class);
    }

    /** Every palette change (custom palette spec §4.3); its audit entry and event are optional. */
    public static function makePaletteMutations(
        ContainerInterface $container,
    ): \Thallo\Core\Content\Palette\PaletteMutations {
        return new \Thallo\Core\Content\Palette\PaletteMutations(
            $container->get(\Glueful\Database\Connection::class),
            $container->get(\Thallo\Core\Content\Palette\PaletteFence::class),
            $container->get(\Thallo\Core\Content\Palette\PaletteState::class),
            $container->get(\Thallo\Core\Settings\GeneralSettings::class),
            $container->get(\Thallo\Core\Content\Palette\BrandColorUsage::class),
            $container->has(EventService::class) ? $container->get(EventService::class) : null,
            $container->has(AuditRecorderInterface::class)
                ? $container->get(AuditRecorderInterface::class)
                : null,
        );
    }

    public static function makeAuthorityAudit(ContainerInterface $container): AuthorityAudit
    {
        return new AuthorityAudit(
            $container->has(AuditRecorderInterface::class)
                ? $container->get(AuditRecorderInterface::class)
                : null,
        );
    }

    public static function makeTenancyLifecycleAudit(ContainerInterface $container): TenancyLifecycleAuditContract
    {
        return new TenancyLifecycleAudit(
            $container->has(AuditRecorderInterface::class)
                ? $container->get(AuditRecorderInterface::class)
                : null,
        );
    }

    public static function makeRequirePermission(ContainerInterface $container): RequirePermission
    {
        return new RequirePermission(
            $container->get(ApplicationContext::class),
            $container->get(PermissionRequirementAuthority::class),
        );
    }

    public static function makePermissionRequirementAuthority(
        ContainerInterface $container,
    ): PermissionRequirementAuthority {
        return new PermissionRequirementAuthority(
            $container->get(ApplicationContext::class),
            // Identity implications until a declarative source is bound (the capability
            // catalog becomes the production PermissionImplicationSource).
            $container->has(PermissionImplicationSource::class)
                ? $container->get(PermissionImplicationSource::class)
                : null,
            $container->get(TenantMembershipRoleReader::class),
            $container->get(EffectiveRoleMatrix::class),
            $container->get(OperatorBypass::class),
            $container->get(AuthenticatedPrincipalResolver::class),
            $container->get(PermissionAuthority::class),
        );
    }

    public static function makeAdminTenantBinding(ContainerInterface $container): AdminTenantBindingMiddleware
    {
        return new AdminTenantBindingMiddleware(
            $container->get(ApplicationContext::class),
            $container->get(AuthenticatedPrincipalResolver::class),
            $container->get(PermissionAuthority::class),
            $container->has(TenantAdministration::class)
                ? $container->get(TenantAdministration::class)
                : null,
            $container->has(TenantContextRunner::class)
                ? $container->get(TenantContextRunner::class)
                : null,
            $container->has(FullTenantResolutionReadiness::class)
                ? $container->get(FullTenantResolutionReadiness::class)
                : null,
        );
    }

    public static function makeTenancyAccessController(ContainerInterface $container): TenancyAccessController
    {
        return new TenancyAccessController(
            $container->get(AuthenticatedPrincipalResolver::class),
            $container->get(PermissionAuthority::class),
            $container->has(EffectiveRoleMatrix::class)
                ? $container->get(EffectiveRoleMatrix::class)
                : null,
            $container->has(TenantMembershipRoleReader::class)
                ? $container->get(TenantMembershipRoleReader::class)
                : null,
            $container->has(OperatorBypass::class) ? $container->get(OperatorBypass::class) : null,
        );
    }

    /**
     * Platform/admin HTTP controllers (config, users, extensions, media, API keys,
     * settings, cache, health, capabilities, scheduled tasks, setup) and the settings
     * stores they read.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function platformControllerServices(): array
    {
        return [
            AdminConfigController::class => [
                'class' => AdminConfigController::class,
                'shared' => true,
                'autowire' => true,
            ],
            UserAdminController::class => [
                'class' => UserAdminController::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Http\Controllers\AccountAdminController::class => [
                'class' => \Thallo\Core\Http\Controllers\AccountAdminController::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Http\Controllers\AdminUiSettingsController::class => [
                'class' => \Thallo\Core\Http\Controllers\AdminUiSettingsController::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Settings\AdminUiSettings::class => [
                'class' => \Thallo\Core\Settings\AdminUiSettings::class,
                'shared' => true,
                'autowire' => true,
            ],
            AssignableRolesController::class => [
                'class' => AssignableRolesController::class,
                'shared' => true,
                'autowire' => true,
            ],
            UserRoleAssignmentPolicy::class => [
                'class' => UserRoleAssignmentPolicy::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Support\RbacChangePolicy::class => [
                'class' => \Thallo\Core\Support\RbacChangePolicy::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Http\Controllers\WebhookAdminController::class => [
                'class' => \Thallo\Core\Http\Controllers\WebhookAdminController::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Http\Controllers\RbacAdminController::class => [
                'class' => \Thallo\Core\Http\Controllers\RbacAdminController::class,
                'shared' => true,
                'autowire' => true,
            ],
            RoleAuthority::class => [
                'class' => RoleAuthority::class,
                'shared' => true,
                'autowire' => true,
            ],
            AuthorityAudit::class => [
                'factory' => [self::class, 'makeAuthorityAudit'],
                'shared' => true,
            ],
            TenancyLifecycleAuditContract::class => [
                'factory' => [self::class, 'makeTenancyLifecycleAudit'],
                'shared' => true,
            ],
            TenantHostCooldownController::class => [
                'class' => TenantHostCooldownController::class,
                'shared' => true,
                'autowire' => true,
            ],
            TenantRolesController::class => [
                'class' => TenantRolesController::class,
                'shared' => true,
                'autowire' => true,
            ],
            AuthorityContinuityGuard::class => [
                'class' => AuthorityContinuityGuard::class,
                'shared' => true,
                'autowire' => true,
            ],
            AuthorityMutator::class => [
                'class' => AuthorityMutator::class,
                'shared' => true,
                'autowire' => true,
            ],
            ExtensionAdminController::class => [
                'class' => ExtensionAdminController::class,
                'shared' => true,
                'autowire' => true,
            ],
            MediaAdminController::class => [
                'class' => MediaAdminController::class,
                'shared' => true,
                'autowire' => true,
            ],
            TenantBlobPolicy::class => [
                'factory' => [self::class, 'makeTenantBlobPolicy'],
                'shared' => true,
            ],
            BlobCreatedHook::class => [
                'factory' => [self::class, 'makeBlobCreatedHook'],
                'shared' => true,
            ],
            BlobAccessPolicy::class => [
                'factory' => [self::class, 'makeBlobAccessPolicy'],
                'shared' => true,
            ],
            BlobPublicUrlProvider::class => [
                'factory' => [self::class, 'makeBlobPublicUrlProvider'],
                'shared' => true,
            ],
            CanonicalPublicOriginResolver::class => [
                'factory' => [self::class, 'makeCanonicalPublicOriginResolver'],
                'shared' => true,
            ],
            BlobRouteMiddlewareProvider::class => [
                'factory' => [self::class, 'makeBlobRouteMiddlewareProvider'],
                'shared' => true,
            ],
            ApiKeyAdminController::class => [
                'class' => ApiKeyAdminController::class,
                'shared' => true,
                'autowire' => true,
            ],
            GeneralSettingsController::class => [
                'class' => GeneralSettingsController::class,
                'shared' => true,
                'autowire' => true,
            ],
            // Fenced region saves (custom palette spec §4.3): the controller receives a wired saver.
            \Thallo\Core\Content\Regions\RegionSaver::class => [
                'class' => \Thallo\Core\Content\Regions\RegionSaver::class,
                'shared' => true,
                'autowire' => true,
            ],
            RegionAdminController::class => [
                'class' => RegionAdminController::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Http\Controllers\RegionPreviewController::class => [
                'class' => \Thallo\Core\Http\Controllers\RegionPreviewController::class,
                'shared' => true,
                'autowire' => true,
            ],
            IconInventoryController::class => [
                'class' => IconInventoryController::class,
                'shared' => true,
                'autowire' => true,
            ],
            SettingsStore::class => [
                'class' => SettingsStore::class,
                'shared' => true,
                'autowire' => true,
            ],
            CapabilityStateStore::class => [
                'class' => CapabilityStateStore::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Capabilities\Activation\CapabilityBlockSeeder::class => [
                'class' => \Thallo\Core\Capabilities\Activation\CapabilityBlockSeeder::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Capabilities\FeatureManagementPolicy::class => [
                'class' => \Thallo\Core\Capabilities\FeatureManagementPolicy::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Capabilities\Declarations\DeclarationSet::class => [
                'factory' => [self::class, 'makeDeclarationSet'],
                'shared' => true,
            ],
            \Thallo\Core\Setup\CapabilityAdoption::class => [
                'class' => \Thallo\Core\Setup\CapabilityAdoption::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Capabilities\RequiredPackages::class => [
                'class' => \Thallo\Core\Capabilities\RequiredPackages::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Capabilities\Activation\ActivationStore::class => [
                'class' => \Thallo\Core\Capabilities\Activation\ActivationStore::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Capabilities\Activation\EngineActivation::class => [
                'factory' => [self::class, 'makeEngineActivation'],
                'shared' => true,
            ],
            \Thallo\Core\Capabilities\Activation\ActivationRunner::class => [
                'factory' => [self::class, 'makeActivationRunner'],
                'shared' => true,
            ],
            \Thallo\Contracts\Extensions\ExtensionStateCoordinator::class => [
                'class' => \Thallo\Core\Capabilities\Activation\ExtensionStateLock::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Capabilities\CapabilityStateVersion::class => [
                'class' => \Thallo\Core\Capabilities\CapabilityStateVersion::class,
                'shared' => true,
                'autowire' => true,
            ],
            // One snapshot of the switches and the state version per container (context): the
            // registry decides from it, and the route-signature input is its version.
            \Thallo\Core\Capabilities\CapabilityStateSnapshot::class => [
                'factory' => [self::class, 'makeCapabilityStateSnapshot'],
                'shared' => true,
            ],
            // The router loads the compiled route table when it is built, which happens at the first
            // provider that registers a route — before this provider boots. Building it here keys
            // the table by the capability state first, whichever provider asks for it.
            \Glueful\Routing\Router::class => [
                'factory' => [self::class, 'makeRouter'],
                'shared' => true,
            ],
            // The update notice (decision 11): Packagist's public metadata behind the ReleaseFeed
            // seam, the checker wired from config and Composer's installed-version registry.
            ReleaseFeed::class => [
                'class' => PackagistReleaseFeed::class,
                'shared' => true,
            ],
            UpdateChecker::class => [
                'factory' => [self::class, 'makeUpdateChecker'],
                'shared' => true,
            ],
            SchedulerHeartbeat::class => [
                'class' => SchedulerHeartbeat::class,
                'shared' => true,
                'autowire' => true,
            ],
            // Each scheduled task's latest outcome (scheduler failures design, "Recording"): the
            // serialized store and the listener on the framework's outcome events.
            SchedulerOutcomeStore::class => [
                'class' => SchedulerOutcomeStore::class,
                'shared' => true,
                'autowire' => true,
            ],
            ScheduledTasksHealthCheck::class => [
                'class' => ScheduledTasksHealthCheck::class,
                'shared' => true,
                'autowire' => true,
            ],
            SchedulerOutcomeRecorder::class => [
                'class' => SchedulerOutcomeRecorder::class,
                'shared' => true,
                'autowire' => true,
            ],
            // Platform-payments-settings spec Task 2: the encrypted write/read surface over the
            // unscoped SystemChannel for payvia.* gateway credentials — SystemChannel and
            // EncryptionService both autowire (constructor injection only, no container lookups
            // inside the class itself).
            \Thallo\Core\Settings\PlatformPaymentSettingsStore::class => [
                'class' => \Thallo\Core\Settings\PlatformPaymentSettingsStore::class,
                'shared' => true,
                'autowire' => true,
            ],
            // Platform-payments-settings spec Task 3: the TEMPORARY read-only compatibility path
            // over the OLD tenant `settings` table — Task 4's override falls back to it until a
            // migration marker is written, Task 5's migration command drives it for
            // enumeration/verification/pruning. $table is left at its 'settings' default here
            // (autowiring never supplies a scalar); tests that need an isolated temporary table
            // construct the repository directly instead of resolving it from the container.
            \Thallo\Core\Settings\LegacyPlatformPaymentSettingsRepository::class => [
                'class' => \Thallo\Core\Settings\LegacyPlatformPaymentSettingsRepository::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Settings\LegacyPlatformPaymentSettingsReader::class => [
                'class' => \Thallo\Core\Settings\LegacyPlatformPaymentSettingsReader::class,
                'shared' => true,
                'autowire' => true,
            ],
            // Platform-payments-settings spec §2 (Task 4): payvia's host settings seam, now
            // APP-owned — this replaces thallo-commerce's retired SettingsStorePayviaOverride
            // (deleted in the same change, so no first-wins ambiguity ever existed). Gateway
            // credentials are installation-level infrastructure: the override reads the unscoped
            // system channel first, the temporary legacy compatibility path only while the
            // `payments.platform_credentials_migrated` marker is absent, and has ZERO capability
            // gates.
            //
            // WHY services() AND NOT register(): ExtensionManager::discover() returns early on an
            // extensions-cache hit, so registerProviders() — the only caller of any provider's
            // register() — never runs on the boot mode production is REQUIRED to use, app-level
            // providers included (ProviderClassResolver folds this class into the same list).
            // ContainerFactory::loadExtensionDefinitions() instead re-resolves that list itself
            // while building the container and reads each provider's STATIC services(), which runs
            // identically in both boot modes. Pinned by
            // tests/Integration/Settings/PlatformPayviaOverrideCachedBootTest.
            //
            // Unconditional (unlike the pack's old interface_exists() guard): glueful/payvia is a
            // hard composer requirement of this app, so its interface always autoloads. Disabling
            // the payvia EXTENSION only stops payvia's code from running — it never consults an
            // override it isn't there to read.
            \Glueful\Extensions\Payvia\Support\PayviaSettingsOverride::class => [
                'class' => \Thallo\Core\Settings\PlatformPayviaSettingsOverride::class,
                'shared' => true,
                'autowire' => true,
            ],
            // Payment-tenancy fix: payments resolve their workspace from the same three-mode policy
            // as commerce, replacing payvia's resolver, which failed closed in every mode once a
            // shared resolver was bound. In services() for the same cached-boot reason as the
            // override above; PaymentTenantResolverTest pins that this binding wins over payvia's.
            \Glueful\Extensions\Payvia\Tenancy\PayviaTenantResolver::class => [
                'factory' => [self::class, 'makePayviaTenantResolver'],
                'shared' => true,
            ],
            // Payments off is a contract (spec §7.7): the one initiation question, and the payment
            // collector Commerce's checkout resolves, gated on it (wins over payvia's binding, like
            // the resolver above).
            \Thallo\Contracts\Payments\OnlinePaymentInitiation::class => [
                'class' => \Thallo\Core\Payments\CapabilityOnlinePaymentInitiation::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Glueful\Extensions\Contracts\Payments\PaymentCollector::class => [
                'factory' => [self::class, 'makePaymentCollector'],
                'shared' => true,
            ],
            \Thallo\Core\Payments\Tenancy\PaymentTenancyAdoption::class => [
                'class' => \Thallo\Core\Payments\Tenancy\PaymentTenancyAdoption::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Payments\Tenancy\PaymentAdoptionContributor::class => [
                'class' => \Thallo\Core\Payments\Tenancy\PaymentAdoptionContributor::class,
                'shared' => true,
                'autowire' => true,
            ],
            PaymentAdoptionGateWrapper::class => [
                'class' => PaymentAdoptionGateWrapper::class,
                'shared' => true,
                'autowire' => true,
            ],
            // Platform-payments-settings spec §2 (Task 6): the neutral Settings -> Payments API
            // (GET/PUT /v1/admin/settings/payments — see routes/admin.php), replacing
            // thallo-commerce's retired PaymentsSettingsController. Autowired — the constructor's
            // PayviaSettingsOverride param resolves to the SAME shared override bound above, and
            // PlatformPaymentSettingsStore/CanonicalPublicOriginResolver are both already bound.
            PlatformPaymentsSettingsController::class => [
                'class' => PlatformPaymentsSettingsController::class,
                'shared' => true,
                'autowire' => true,
            ],
            // Store-settings spec §3.3: thallo-commerce's pack-owned storage contract, satisfied
            // by SettingsStore rows (pack-defines/app-provides — the EngineMediaUrlResolver shape).
            \Thallo\Commerce\Settings\CommerceSettingsStore::class => [
                'class' => \Thallo\Core\Settings\CommerceSettingsBridge::class,
                'shared' => true,
                'autowire' => true,
            ],
            // Public-account-surface plan Task 3: thallo-account's redirect-settings contract,
            // satisfied by SettingsStore rows (same pack-defines/app-provides shape as commerce).
            \Thallo\Account\Settings\AccountSettingsStore::class => [
                'class' => \Thallo\Core\Settings\AccountSettingsBridge::class,
                'shared' => true,
                'autowire' => true,
            ],
            // Checkout-ui plan Task 3: signed-in email resolution for uncached storefront pages
            // (JWT claims carry no email) — a thin read over the users extension's
            // UserProviderInterface binding; fail-soft to anonymous on any lookup failure.
            \Thallo\Contracts\Account\StorefrontAccountIdentityReader::class => [
                'class' => \Thallo\Core\Account\AppStorefrontAccountIdentityReader::class,
                'shared' => true,
                'autowire' => true,
            ],
            // Published site pages as convenience redirect targets (public-account-surface plan
            // Task 4, phase 2): pack-defines / app-provides over the delivery layer.
            \Thallo\Contracts\Delivery\PublishedPageDirectory::class => [
                'class' => \Thallo\Core\Content\Delivery\PublishedPageDirectoryBridge::class,
                'shared' => true,
                'autowire' => true,
            ],
            GeneralSettings::class => [
                'class' => GeneralSettings::class,
                'shared' => true,
                'autowire' => true,
            ],
            SystemKeyReconciler::class => [
                'class' => SystemKeyReconciler::class,
                'shared' => true,
                'autowire' => true,
            ],
            SystemKeyReconcilerContract::class => [
                'factory' => [self::class, 'makeSystemKeyReconciler'],
                'shared' => true,
            ],
            CacheAdminController::class => [
                'class' => CacheAdminController::class,
                'shared' => true,
                'autowire' => true,
            ],
            HealthAdminController::class => [
                'class' => HealthAdminController::class,
                'shared' => true,
                'autowire' => true,
            ],
            UpdateStatusController::class => [
                'class' => UpdateStatusController::class,
                'shared' => true,
                'autowire' => true,
            ],
            AdminUpdateController::class => [
                'class' => AdminUpdateController::class,
                'shared' => true,
                'autowire' => true,
            ],
            UpdatePreflight::class => [
                'factory' => [self::class, 'makeUpdatePreflight'],
                'shared' => false,
            ],
            UpdaterPaths::class => [
                'factory' => [self::class, 'makeUpdaterPaths'],
                'shared' => true,
            ],
            CapabilityAdminController::class => [
                'class' => CapabilityAdminController::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Http\Controllers\CapabilityActivationController::class => [
                'class' => \Thallo\Core\Http\Controllers\CapabilityActivationController::class,
                'shared' => true,
                'autowire' => true,
            ],
            ScheduledTasksController::class => [
                'class' => ScheduledTasksController::class,
                'shared' => true,
                'autowire' => true,
            ],
            TenancyAccessController::class => [
                'factory' => [self::class, 'makeTenancyAccessController'],
                'shared' => true,
            ],
            SetupController::class => [
                'class' => SetupController::class,
                'shared' => true,
                'autowire' => true,
            ],
        ];
    }

    /**
     * Console commands (also registered via commands() in boot()). Autowire fills each
     * command's BaseCommand (ContainerInterface, ApplicationContext) constructor.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function consoleCommandServices(): array
    {
        return [
            ResyncCommand::class => [
                'class' => ResyncCommand::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Content\Docs\DocsSetup::class => [
                'class' => \Thallo\Core\Content\Docs\DocsSetup::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Content\Console\DocsSetupCommand::class => [
                'class' => \Thallo\Core\Content\Console\DocsSetupCommand::class,
                'shared' => true,
                'autowire' => true,
            ],
            PruneVersionsCommand::class => [
                'class' => PruneVersionsCommand::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Content\Console\PrunePaletteHistoryCommand::class => [
                'class' => \Thallo\Core\Content\Console\PrunePaletteHistoryCommand::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Content\Palette\PaletteHistoryPruner::class => [
                'class' => \Thallo\Core\Content\Palette\PaletteHistoryPruner::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Content\Console\PruneFormSubmissionsCommand::class => [
                'class' => \Thallo\Core\Content\Console\PruneFormSubmissionsCommand::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Content\Console\ListBlockTypesCommand::class => [
                'class' => \Thallo\Core\Content\Console\ListBlockTypesCommand::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Capabilities\Console\CapabilitiesCommand::class => [
                'class' => \Thallo\Core\Capabilities\Console\CapabilitiesCommand::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Capabilities\Console\CapabilitiesEnableCommand::class => [
                'class' => \Thallo\Core\Capabilities\Console\CapabilitiesEnableCommand::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Capabilities\Console\CapabilitiesResumeCommand::class => [
                'class' => \Thallo\Core\Capabilities\Console\CapabilitiesResumeCommand::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Capabilities\Console\CapabilitiesStatusCommand::class => [
                'class' => \Thallo\Core\Capabilities\Console\CapabilitiesStatusCommand::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Capabilities\Console\AvailabilityPurgeCommand::class => [
                'class' => \Thallo\Core\Capabilities\Console\AvailabilityPurgeCommand::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Capabilities\AvailabilityPurge::class => [
                'factory' => [self::class, 'makeAvailabilityPurge'],
                'shared' => true,
            ],
            \Thallo\Core\Capabilities\Console\FreshProcess::class => [
                'class' => \Thallo\Core\Capabilities\Console\FreshProcess::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Setup\CapabilityProvisioning::class => [
                'class' => \Thallo\Core\Setup\CapabilityProvisioning::class,
                'shared' => true,
                'autowire' => true,
            ],
            PolicyManifestCommand::class => [
                'class' => PolicyManifestCommand::class,
                'shared' => true,
                'autowire' => true,
            ],
            SeedBlockTypesCommand::class => [
                'class' => SeedBlockTypesCommand::class,
                'shared' => true,
                'autowire' => true,
            ],
            SyncBlockTypesCommand::class => [
                'class' => SyncBlockTypesCommand::class,
                'shared' => true,
                'autowire' => true,
            ],
            RetireAccountLinkCommand::class => [
                'class' => RetireAccountLinkCommand::class,
                'shared' => true,
                'autowire' => true,
            ],
            RunBlockBackfillCommand::class => [
                'class' => RunBlockBackfillCommand::class,
                'shared' => true,
                'autowire' => true,
            ],
            \Thallo\Core\Content\Console\RunStyleClassJobCommand::class => [
                'class' => \Thallo\Core\Content\Console\RunStyleClassJobCommand::class,
                'shared' => true,
                'autowire' => true,
            ],
            RunBackfillCommand::class => [
                'class' => RunBackfillCommand::class,
                'shared' => true,
                'autowire' => true,
            ],
            RunDueSchedulesCommand::class => [
                'class' => RunDueSchedulesCommand::class,
                'shared' => true,
                'autowire' => true,
            ],
            UpdateCheckCommand::class => [
                'class' => UpdateCheckCommand::class,
                'shared' => true,
                'autowire' => true,
            ],
            UpdateVerifyCommand::class => [
                'class' => UpdateVerifyCommand::class,
                'shared' => true,
                'autowire' => true,
            ],
            UpdateBackupCommand::class => [
                'class' => UpdateBackupCommand::class,
                'shared' => true,
                'autowire' => true,
            ],
            UpdateClearCachesCommand::class => [
                'class' => UpdateClearCachesCommand::class,
                'shared' => true,
                'autowire' => true,
            ],
            DoctorCommand::class => [
                'class' => DoctorCommand::class,
                'shared' => true,
                'autowire' => true,
            ],
            ProvisionCommand::class => [
                'class' => ProvisionCommand::class,
                'shared' => true,
                'autowire' => true,
            ],
            CreateAdminCommand::class => [
                'class' => CreateAdminCommand::class,
                'shared' => true,
                'autowire' => true,
            ],
            SuperuserGrantCommand::class => [
                'class' => SuperuserGrantCommand::class,
                'shared' => true,
                'autowire' => true,
            ],
            SuperuserTransferCommand::class => [
                'class' => SuperuserTransferCommand::class,
                'shared' => true,
                'autowire' => true,
            ],
            // Platform-payments-settings spec §2 "Migration" (Task 5): the conservative cutover of
            // payvia.* credentials from the legacy tenant `settings` table to the unscoped platform
            // system channel. Unlike its neighbours this command declares an EXPLICIT constructor
            // (the platform store, the legacy reader + its repository, and the SystemChannel) so
            // the migration's collaborators are injected rather than looked up — autowiring fills
            // all six parameters, and tests point the legacy repository at an isolated table.
            MigratePlatformPaymentCredentialsCommand::class => [
                // Explicit factory, NOT autowire: its collaborators need the encryption service,
                // which cannot exist before first run; the command resolves them when it runs.
                'factory' => [self::class, 'makeMigratePlatformPaymentCredentialsCommand'],
                'shared' => true,
            ],
        ];
    }

    /** Config files that ship as core/config DEFAULTS (merged below; the root config/ overrides). */
    private const CORE_CONFIG = ['thallo', 'forms', 'signup', 'theme', 'import_export', 'permissions'];

    /**
     * The admin's import upload writes to the `uploads` storage disk, and an import job reads its
     * file back through `import_export.source_roots.uploads`. The core config file cannot name that
     * root — it lives under vendor/ on an install, and a path built from it pointed there, so every
     * admin-started import failed to find its file — but the disk's own root is known here. A site
     * that sets the root itself still wins: defaults merge under the site's config.
     *
     * @param array<string,mixed> $defaults
     * @return array<string,mixed>
     */
    private static function withUploadsRoot(array $defaults, ApplicationContext $context): array
    {
        $root = config($context, 'storage.disks.uploads.root');
        if (is_string($root) && $root !== '') {
            $defaults['source_roots'] = ['uploads' => rtrim($root, '/')] + (array) ($defaults['source_roots'] ?? []);
        }
        return $defaults;
    }

    /**
     * Payments (feature activation spec §7.7): online payments through glueful/payvia, prepared by
     * the activation flow. While it is off, every place that starts an online payment answers as
     * manual collection; payments already started still settle.
     */
    public function capabilities(): array
    {
        return [
            new \Thallo\Contracts\Capability\Capability(
                'thallo.payments',
                label: 'Payments',
                description: 'Online payments for orders and plans, through the gateways in Settings › Payments.',
                owningPackage: 'glueful/payvia',
                management: \Thallo\Contracts\Capability\ManagementMode::Activation,
                copy: new \Thallo\Contracts\Capability\ActivationCopy(
                    turnOn: 'This prepares online payments: Payvia and its gateways, configured in '
                        . 'Settings › Payments. Your orders and plans are kept.',
                    turnOff: 'New online payments stop, and customers pay by manual collection. Payments '
                        . 'already started still settle, refunds still work, and subscriptions already '
                        . "billed by your payment provider keep renewing; turning Payments off doesn't "
                        . 'cancel them.',
                    links: [['label' => 'Settings › Payments', 'to' => '/settings/payments']],
                ),
            ),
        ];
    }

    public function register(ApplicationContext $context): void
    {
        // Thallo's configuration ships as DEFAULTS from core/config: the operator's config/
        // directory holds only overrides, so a new key in a new release reaches every install
        // without touching their files. Root files and environment overlays still win key by
        // key. (tenancy.php and i18n.php stay root files: the framework's tenancy and i18n
        // providers read them before this provider registers.)
        foreach (self::CORE_CONFIG as $name) {
            /** @var array<string,mixed> $defaults */
            $defaults = require self::corePath("config/{$name}.php");
            if ($name === 'import_export') {
                $defaults = self::withUploadsRoot($defaults, $context);
            }
            $this->mergeConfig($name, $defaults);
        }

        // Extension route surfaces Thallo neither uses nor gates (aegis's /rbac, /v1/data, Meilisearch's
        // search API, Payvia's billing API) are off unless a site turns them on: see RouteSwitchDefaults.
        \Thallo\Core\Support\RouteSwitchDefaults::apply($context);

        // Resized copies of an uploaded image are made at upload, on every install: see
        // ImagePregeneration for why it is an override rather than a default.
        \Thallo\Core\Content\Media\ImagePregeneration::apply($context);

        // Export results are recorded on the `local` disk (import_export.result_disk) and read
        // back through it, but no storage config defined one, so every Download failed. A site's
        // own `local` disk, or another result_disk, still wins: defaults merge under its config.
        $this->mergeConfig('storage', [
            'disks' => [
                'local' => [
                    'driver' => 'local',
                    'root' => rtrim($context->getBasePath(), '/') . '/storage',
                    'visibility' => 'private',
                ],
            ],
        ]);

        // DI bindings are contributed declaratively via services(). The first-run commands
        // register HERE, not in boot(): boot() needs a reachable database, and in production a
        // provider boot failure is logged and skipped — commands registered there vanish exactly
        // when the operator needs doctor/provision to say what is wrong. commands() is a
        // console-only no-op in the HTTP phase.
        $this->commands([
            DoctorCommand::class,
            ProvisionCommand::class,
            CreateAdminCommand::class,
        ]);
    }

    public static function makeCapabilityRegistry(ContainerInterface $container): DefaultCapabilityRegistry
    {
        $context = $container->get(ApplicationContext::class);
        // Requested state comes LIVE from the one system-scoped switchboard
        // (CapabilityStateStore: canonical key → legacy search row → config map → null, and the
        // registry lets an untouched switch follow its engine),
        // memoized inside the registry for this boot — a switchboard write lands on the next
        // request, after the per-boot memo is gone. The store itself fails soft to config on
        // pre-provision boots, so this factory stays safe during CLI boots before the system
        // table exists.
        $switchboard = $container->get(CapabilityStateStore::class);
        $snapshot = $container->get(\Thallo\Core\Capabilities\CapabilityStateSnapshot::class);

        $declarations = $container->get(\Thallo\Core\Capabilities\Declarations\DeclarationSet::class);
        $policy = $container->get(\Thallo\Core\Capabilities\FeatureManagementPolicy::class);
        $misconfigured = [];
        foreach (array_keys($declarations->misconfigured()) as $id) {
            $misconfigured[$id] = (string) $policy->misconfiguration($id);
        }
        $registry = new DefaultCapabilityRegistry(
            [],
            new ExtensionCapabilityAvailabilityResolver($context),
            static fn (string $id): ?bool => $switchboard->explicitFrom($snapshot->rows, $id),
            $misconfigured,
            static fn (string $id): ?bool => $switchboard->storedFrom($snapshot->rows, $id),
        );
        // Every declaration, collected before any provider booted (the first capability decision
        // happens inside some provider's boot(), after every register()), then sealed.
        foreach ($declarations->capabilities() as $capability) {
            $registry->register($capability);
        }
        $registry->seal($context->getEnvironment() === 'production'
            ? static function (\Thallo\Contracts\Capability\Capability $late) use ($container): void {
                if ($container->has(LoggerInterface::class)) {
                    $container->get(LoggerInterface::class)->warning(
                        "Capability {$late->id} registered after the capability set was sealed; ignored.",
                    );
                }
            }
            : null);
        return $registry;
    }

    /**
     * The declaration set, collected once per container. Building it also makes the required,
     * managed and misconfigured providers `extensions.protected` defaults (under the operator's own
     * entries, which win), before any refusal path reads them.
     */
    public static function makeDeclarationSet(
        ContainerInterface $container,
    ): \Thallo\Core\Capabilities\Declarations\DeclarationSet {
        $context = $container->get(ApplicationContext::class);
        $required = $container->get(\Thallo\Core\Capabilities\RequiredPackages::class);
        $set = (new \Thallo\Core\Capabilities\Declarations\DeclarationCollector(
            $context,
            new \Thallo\Core\Capabilities\Declarations\PackageCapabilityDeclarations($context),
            $required->packages(),
        ))->collect();
        $policy = new \Thallo\Core\Capabilities\FeatureManagementPolicy($set, $required);
        $context->mergeConfigDefaults('extensions', ['protected' => $policy->protectedProviders()]);
        return $set;
    }

    public static function makeEngineActivation(
        ContainerInterface $container,
    ): \Thallo\Core\Capabilities\Activation\EngineActivation {
        $context = $container->get(ApplicationContext::class);
        $config = $writable = $writeCache = null;
        // Test seams for the CLI tests' `php glueful` processes, honoured only under APP_ENV=testing:
        // a temp enabled list, read-only application files, and no extension cache rebuild.
        if ($context->getEnvironment() === 'testing') {
            $config = getenv('THALLO_TEST_EXTENSIONS_CONFIG') ?: null;
            if (getenv('THALLO_TEST_APP_FILES_READONLY') === '1') {
                $writable = static fn (): bool => false;
            }
            if (getenv('THALLO_TEST_SKIP_CACHE_REBUILD') === '1') {
                $writeCache = static function (): void {
                };
            }
        }
        return new \Thallo\Core\Capabilities\Activation\EngineActivation(
            $context,
            $container->get(\Thallo\Contracts\Extensions\ExtensionStateCoordinator::class),
            $config,
            $writable,
            $writeCache,
        );
    }

    public static function makeActivationRunner(
        ContainerInterface $container,
    ): \Thallo\Core\Capabilities\Activation\ActivationRunner {
        return new \Thallo\Core\Capabilities\Activation\ActivationRunner(
            $container->get(\Thallo\Core\Capabilities\Activation\ActivationStore::class),
            $container->get(CapabilityStateStore::class),
            $container->get(\Thallo\Core\Capabilities\FeatureManagementPolicy::class),
            $container->get(\Thallo\Core\Capabilities\Activation\CapabilityBlockSeeder::class),
            $container->get(\Thallo\Core\Setup\InstallRoleGrants::class),
            $container->get(\Thallo\Core\Capabilities\Activation\EngineActivation::class),
            $container,
        );
    }

    /**
     * The compiled route table is keyed by the capability-state snapshot the registry decides from
     * (feature activation spec §3.2, §3.6): a table compiled under one capability state is rejected by
     * a context booted under another, so turning a capability off removes its routes on the next
     * request. A snapshot that can't be taken keys it with a value no other context will ever have:
     * its routes may still be registered from a state read later, so no context may reuse that table.
     */
    public static function keyRouteTableByCapabilityState(
        ApplicationContext $context,
        ?ContainerInterface $container = null,
    ): void {
        try {
            $version = ($container ?? $context->getContainer())
                ->get(\Thallo\Core\Capabilities\CapabilityStateSnapshot::class)->version;
        } catch (\Throwable) {
            $version = \Thallo\Core\Capabilities\CapabilityStateSnapshot::UNAVAILABLE . ':' . bin2hex(random_bytes(8));
        }
        $context->setRouteSignatureInput('thallo.capability_state', $version);
    }

    public static function makeRouter(ContainerInterface $container): \Glueful\Routing\Router
    {
        self::keyRouteTableByCapabilityState($container->get(ApplicationContext::class), $container);
        // As the framework's own Router factory does: resolve every route switch before the Router
        // loads the compiled table, so their values are in the signature it checks. Left to the first
        // whenEnabled() instead, they joined only the signature the table was SAVED under, and no
        // later context ever matched it: every boot recompiled the route table.
        if ($container->has(\Glueful\Routing\RouteSwitches::class)) {
            $container->get(\Glueful\Routing\RouteSwitches::class)->freeze();
        }
        return new \Glueful\Routing\Router($container);
    }

    public static function makeAvailabilityPurge(
        ContainerInterface $container,
    ): \Thallo\Core\Capabilities\AvailabilityPurge {
        $context = $container->get(ApplicationContext::class);
        $pages = $container->has(\Thallo\Contracts\Delivery\RenderedPageCachePurge::class)
            ? $container->get(\Thallo\Contracts\Delivery\RenderedPageCachePurge::class)
            : null;
        $edge = $container->has(\Glueful\Cache\Contracts\EdgeCacheInterface::class)
            ? $container->get(\Glueful\Cache\Contracts\EdgeCacheInterface::class)
            : null;

        return new \Thallo\Core\Capabilities\AvailabilityPurge(
            $container->get(\Thallo\Contracts\Capability\AvailabilityFingerprint::class),
            $container->get(\Thallo\Contracts\Settings\SystemChannel::class),
            $container->get(Connection::class),
            $container->get(\Glueful\Cache\CacheStore::class),
            (int) config($context, 'render.availability_edge_grace', 300),
            $pages instanceof \Thallo\Contracts\Delivery\RenderedPageCachePurge ? $pages : null,
            $edge instanceof \Glueful\Cache\Contracts\EdgeCacheInterface ? $edge : null,
        );
    }

    public static function makeCapabilityStateSnapshot(
        ContainerInterface $container,
    ): \Thallo\Core\Capabilities\CapabilityStateSnapshot {
        if (\Thallo\Contracts\Settings\SampleDatabaseSettings::inUse($container->get(ApplicationContext::class))) {
            return \Thallo\Core\Capabilities\CapabilityStateSnapshot::unavailable();
        }

        return \Thallo\Core\Capabilities\CapabilityStateSnapshot::resolve(
            static fn (): \Glueful\Database\Connection => $container->get(\Glueful\Database\Connection::class),
            PHP_SAPI === 'cli',
        );
    }

    public static function makePathRenderer(ContainerInterface $container): PathRenderer
    {
        $context = $container->get(ApplicationContext::class);

        return new PathRenderer(
            (string) config($context, 'thallo.seo.route_template', '/{locale}/{type}/{slug}'),
            config($context, 'thallo.seo.public_url_base') === null
                ? null
                : (string) config($context, 'thallo.seo.public_url_base'),
            (string) config($context, 'i18n.default_locale', 'en')
        );
    }

    public static function makePublishService(ContainerInterface $c): PublishService
    {
        $gates = $c->has('thallo.publish_gate') ? $c->get('thallo.publish_gate') : [];
        if ($gates instanceof \Traversable) {
            $gates = iterator_to_array($gates);
        }
        return new PublishService(
            $c->get(ApplicationContext::class),
            $c->get(EntryRepository::class),
            $c->get(VersionRepository::class),
            $c->get(ContentTypeRepository::class),
            $c->get(FieldValidator::class),
            $c->get(ReferenceProjectionRepository::class),
            $c->has(PublishEventEmitter::class) ? $c->get(PublishEventEmitter::class) : null,
            $c->has(SchemaProjector::class) ? $c->get(SchemaProjector::class) : null,
            array_values(array_filter((array) $gates, static fn($g): bool => $g instanceof PublishGate)),
            $c->has(BlockMigrationGate::class) ? $c->get(BlockMigrationGate::class) : null,
            $c->has(BlockRestoreProjector::class) ? $c->get(BlockRestoreProjector::class) : null,
            $c->has(\Thallo\Core\Content\Style\Classes\StyleClassReferenceGuard::class)
                ? $c->get(\Thallo\Core\Content\Style\Classes\StyleClassReferenceGuard::class)
                : null,
            // The palette fence (custom palette spec §4.3): publish and rollback normalise under it.
            $c->get(\Thallo\Core\Content\Palette\PaletteFence::class),
            $c->get(\Thallo\Core\Content\Palette\PaletteNormalizer::class),
            $c->get(\Thallo\Contracts\Content\LiveContentLock::class),
        );
    }

    public static function makeContentDeliveryReader(ContainerInterface $container): EngineContentDeliveryReader
    {
        return new EngineContentDeliveryReader(
            $container->get(DeliveryRepository::class),
            $container->get(CanonicalPathBuilder::class),
            $container->get(CanonicalProjector::class),
            $container->get(ContentTypeRepository::class),
        );
    }

    public static function makeIndexableContentReader(ContainerInterface $container): EngineIndexableContentReader
    {
        return new EngineIndexableContentReader(
            $container->get(DeliveryRepository::class),
            $container->get(CanonicalPathBuilder::class),
        );
    }

    public static function makeCanonicalProjector(ContainerInterface $container): CanonicalProjector
    {
        return new CanonicalProjector(
            $container->get(DeliveryRepository::class),
            $container->get(RouteRepository::class),
            $container->get(ContentTypeRepository::class),
            $container->get(CanonicalPathBuilder::class),
            (string) config($container->get(ApplicationContext::class), 'i18n.default_locale', 'en')
        );
    }

    public static function makeSeoHeadProvider(ContainerInterface $container): EngineSeoHeadProvider
    {
        return new EngineSeoHeadProvider(
            $container->get(ApplicationContext::class),
            $container->get(SeoMetaResolver::class),
            $container->get(CanonicalProjector::class),
            $container->get(CanonicalPublicOriginResolver::class),
            $container->get(HomepageEntryProvider::class),
            $container->get(RouteRepository::class),
            $container->get(ContentTypeRepository::class),
        );
    }

    /**
     * Thallo's capability catalog, declared to the framework's permission registry so
     * `permissions:sync` (and {@see InstallRoleGrants}) persist it into the RBAC provider.
     * Without this, content.manage and friends existed only in {@see CapabilityCatalog} and a
     * route gated on them was a hard 403 for every user, superuser included.
     *
     * @return list<Permission>
     */
    public function permissions(): array
    {
        $declared = [];
        foreach ((new CapabilityCatalog())->all() as $slug => $meta) {
            $declared[] = Permission::define($slug)
                ->label($meta['label'])
                ->description($meta['label'])
                ->category($meta['group'])
                ->resource(explode('.', $slug)[0])
                ->managedBy('glueful/thallo');
        }

        return $declared;
    }

    /**
     * The default language as stored (Settings › Languages), or null when none is: config/i18n.php
     * is only the seed an install starts from. Read at boot so every `i18n.default_locale` reader
     * agrees with the admin.
     */
    public static function storedDefaultLocale(ContainerInterface $container): ?string
    {
        $manager = \Glueful\Extensions\I18n\Contracts\LocaleManagerInterface::class;
        if (!$container->has($manager)) {
            return null;
        }
        foreach ($container->get($manager)->all() as $row) {
            if (is_array($row) && (bool) ($row['is_default'] ?? false) && is_string($row['code'] ?? null)) {
                return $row['code'];
            }
        }
        return null;
    }

    public function boot(ApplicationContext $context): void
    {
        // The media extension caps an original at 2048px on either side before it makes a resized
        // copy — a guard against decompression bombs that also refused ordinary banners and every
        // phone photo, breaking their thumbnails, srcsets and backgrounds. Thallo's default is
        // 6000px (36 MP); IMAGE_MAX_WIDTH/HEIGHT or the site's config/image.php still win. Set at
        // boot, after every provider's register(), so it lands over the extension's own default.
        $context->mergeConfigDefaults('image', ['limits' => [
            'max_width' => (int) env('IMAGE_MAX_WIDTH', 6000),
            'max_height' => (int) env('IMAGE_MAX_HEIGHT', 6000),
        ]]);

        // The capability declaration set, and with it the extensions.protected defaults, exists
        // from here on even if no provider has made a capability decision yet.
        $context->getContainer()->get(\Thallo\Core\Capabilities\Declarations\DeclarationSet::class);

        try {
            $stored = self::storedDefaultLocale($context->getContainer());
            if ($stored !== null && $stored !== config($context, 'i18n.default_locale')) {
                $context->overrideConfig('i18n.default_locale', $stored);
            }
        } catch (\Throwable) {
            // No database yet (first run, provisioning): the config seed stands.
        }

        // Thallo's own migrations are declared by core/composer.json's manifest (two lanes,
        // `glueful/thallo-core` and `glueful/thallo-core:dependent`, each naming the source every
        // earlier database recorded its files under as previous_sources), so provision sees them
        // in its first pass and no ledger ever looks pending. The root database/migrations is the
        // operator's own lane — the framework's main path — and needs nothing from here.

        $container = $context->getContainer();
        try {
            $enabled = $container->has(SystemFlags::class)
                && $container->get(SystemFlags::class)->tenancyEnabled();
        } catch (\Throwable) {
            // Pre-provision / unreachable database: tenancy cannot be on, and boot must not
            // die here — the rest of boot (routes, listeners, commands) is still needed.
            $enabled = false;
        }
        self::assertBlobPolicyReady($container, $enabled);
        self::registerPaymentAdoption($container);
        QueryExecutor::addExecutionWrapper($container->get(PaymentAdoptionGateWrapper::class));

        // Mount the compiled admin SPA at /admin via the framework seam: secure asset serving
        // + index.html deep-link fallback + cache split. No-ops (with a warning) if the bundle
        // is unbuilt. The /admin/config + /admin/setup static routes (routes/admin_spa.php)
        // keep precedence over the SPA catch-all via the router's static-first lookup.
        // Gated by thallo.admin.enabled so an operator can disable the default admin and bring
        // their own (the admin is a replaceable client of the /v1/admin API).
        if ((bool) config($context, 'thallo.admin.enabled', true)) {
            $this->serveFrontend(
                '/admin',
                (string) config($context, 'thallo.admin.bundle_path', self::corePath('resources/admin')),
                ['name' => 'Thallo Admin'],
            );
        }

        // Thallo's routes live under core/ and are loaded here; the root routes/ directory is
        // the operator's and is still auto-discovered by RouteManifest. (Loading a file from
        // BOTH mechanisms would register duplicates and the Router throws — which is why the
        // product's files no longer sit in the discovered directory.)
        foreach (['admin', 'admin_spa', 'content', 'forms', 'preview', 'signup'] as $file) {
            $this->loadRoutesFrom(self::corePath("routes/{$file}.php"));
        }

        $this->registerEventListeners($context);

        // A pack's starter block types appear on the first request after its capability turns
        // on — no provision or seed command. Hooked per request rather than run here: the packs
        // declare their contributions in their OWN boot, which may come after this one. Never
        // fails a request: seeding is a convenience, and `thallo:provision` remains the repair.
        if ($container->has(RequestLifecycle::class)) {
            $container->get(RequestLifecycle::class)->onBeginRequest(
                static function () use ($container): void {
                    try {
                        $container->get(\Thallo\Core\Content\Blocks\ContributedBlockTypeReconciler::class)->reconcile();
                    } catch (\Throwable $e) {
                        if ($container->has(LoggerInterface::class)) {
                            $container->get(LoggerInterface::class)->warning(
                                'Starter block types not reconciled: ' . $e->getMessage(),
                            );
                        }
                    }
                },
            );
            // Cached pages from before a change in the features in use are purged on the next
            // request (search block spec §3.6) — configuration-only changes included. Never fails a
            // request: the origin is already protected by the availability fingerprint in each key,
            // and `thallo:availability:purge` (scheduled) repeats it.
            $container->get(RequestLifecycle::class)->onBeginRequest(
                static function () use ($container): void {
                    try {
                        $container->get(\Thallo\Core\Capabilities\AvailabilityPurge::class)->reconcile();
                    } catch (\Throwable $e) {
                        if ($container->has(LoggerInterface::class)) {
                            $container->get(LoggerInterface::class)->warning(
                                'Cached pages not purged after a feature change: ' . $e->getMessage(),
                            );
                        }
                    }
                },
            );
        }

        EditorialFieldTypes::register(app($context, FieldTypeRegistry::class));

        // Console: register Thallo's app commands (the first-run set is in register()).
        // commands() is a console-only no-op in the HTTP phase (runningInConsole() guards it).
        $this->commands([
            ResyncCommand::class,
            \Thallo\Core\Content\Console\MediaUsageRebuildCommand::class,
            PruneVersionsCommand::class,
            \Thallo\Core\Content\Console\PrunePaletteHistoryCommand::class,
            \Thallo\Core\Content\Console\ListBlockTypesCommand::class,
            \Thallo\Core\Content\Console\PruneFormSubmissionsCommand::class,
            \Thallo\Core\Capabilities\Console\CapabilitiesCommand::class,
            \Thallo\Core\Capabilities\Console\CapabilitiesEnableCommand::class,
            \Thallo\Core\Capabilities\Console\CapabilitiesResumeCommand::class,
            \Thallo\Core\Capabilities\Console\CapabilitiesStatusCommand::class,
            \Thallo\Core\Capabilities\Console\AvailabilityPurgeCommand::class,
            \Thallo\Core\Content\Console\DocsSetupCommand::class,
            PolicyManifestCommand::class,
            SeedBlockTypesCommand::class,
            SyncBlockTypesCommand::class,
            \Thallo\Core\Content\Console\ConvertSettingsCommand::class,
            RetireAccountLinkCommand::class,
            RunBlockBackfillCommand::class,
            \Thallo\Core\Content\Console\RunStyleClassJobCommand::class,
            RunBackfillCommand::class,
            RunDueSchedulesCommand::class,
            UpdateCheckCommand::class,
            UpdateVerifyCommand::class,
            UpdateBackupCommand::class,
            UpdateClearCachesCommand::class,
            SuperuserGrantCommand::class,
            SuperuserTransferCommand::class,
            MigratePlatformPaymentCredentialsCommand::class,
            \Thallo\Core\Payments\Console\RepairPaymentTenancyCommand::class,
        ]);
    }

    public static function assertBlobPolicyReady(ContainerInterface $container, bool $tenancyEnabled): void
    {
        if (!$tenancyEnabled) {
            return;
        }

        if (
            !$container->has(BlobCreatedHook::class)
            || !$container->get(BlobCreatedHook::class) instanceof TenantBlobPolicy
            || !$container->has(BlobAccessPolicy::class)
            || !$container->get(BlobAccessPolicy::class) instanceof TenantBlobPolicy
        ) {
            throw new \RuntimeException('Tenancy is enabled without the tenant blob policy.');
        }
    }

    /**
     * Wire content-pipeline listeners onto the PSR-14 EventService.
     *
     * Listeners are registered lazily by service id ('@' . Listener::class): the
     * dispatcher resolves them from the container on first dispatch and invokes them as
     * callables (so each listener exposes __invoke($event)). This is the shared pattern
     * for every pipeline listener — extend $listeners with [eventClass => [...listeners]].
     */
    private function registerEventListeners(ApplicationContext $context): void
    {
        // addListener() appends with no dedup, so re-running this would double-fire every
        // listener — duplicate webhook deliveries. Refuse to register twice.
        if ($this->listenersRegistered) {
            return;
        }
        $this->listenersRegistered = true;

        $events = app($context, EventService::class);

        // event class => list of listener service ids (lazy '@' form).
        //
        // PurgeCdnListener and ReindexSearchListener are CAPABILITY-GATED no-ops in a lean
        // install (no glueful/cdn / content reindexer): they self-skip at invocation, so wiring
        // them broadly is safe. PurgeCdnListener mirrors the cache listener's tag scope (entry
        // + model events, since both move thallo:type:{slug}). ReindexSearchListener is wired to
        // entry LIFECYCLE events only (publish/unpublish/update/delete) — the ones that change a
        // single entry's published index document; model/asset events don't.
        $listeners = [
            // Cache-tag invalidation (V1_DESIGN §5). Entry events drop the entry + type
            // tags; model events drop the type tag. ProjectPublishedReferencesListener
            // runs FIRST (listeners run in array order): the cache purge must see a
            // CURRENT published-reference projection, or a request racing the purge
            // could re-cache stale facet counts until the next event.
            EntryPublished::class => [
                ProjectPublishedReferencesListener::class,
                InvalidateCacheTagsListener::class,
                DispatchWebhookListener::class,
                PurgeCdnListener::class,
                ReindexSearchListener::class,
            ],
            EntryUnpublished::class => [
                ProjectPublishedReferencesListener::class,
                InvalidateCacheTagsListener::class,
                DispatchWebhookListener::class,
                PurgeCdnListener::class,
                ReindexSearchListener::class,
            ],
            EntryDeleted::class => [
                ProjectPublishedReferencesListener::class,
                InvalidateCacheTagsListener::class,
                DispatchWebhookListener::class,
                PurgeCdnListener::class,
                ReindexSearchListener::class,
            ],
            EntryUpdated::class => [
                InvalidateCacheTagsListener::class,
                DispatchWebhookListener::class,
                PurgeCdnListener::class,
                ReindexSearchListener::class,
            ],
            EntryCreated::class => [
                InvalidateCacheTagsListener::class,
                DispatchWebhookListener::class,
                PurgeCdnListener::class,
            ],
            ModelCreated::class => [
                InvalidateCacheTagsListener::class,
                DispatchWebhookListener::class,
                PurgeCdnListener::class,
            ],
            BlockTypeDefaultsChanged::class => [PurgeBlockDefaults::class],
            ModelUpdated::class => [
                InvalidateCacheTagsListener::class,
                DispatchWebhookListener::class,
                PurgeCdnListener::class,
            ],
            ModelDeleted::class => [
                InvalidateCacheTagsListener::class,
                DispatchWebhookListener::class,
                PurgeCdnListener::class,
            ],
            // Asset delta events (V1_DESIGN §8) are meaningful to external receivers
            // ("where is this asset used") but carry no cache tags — webhook only.
            AssetAttached::class => [DispatchWebhookListener::class, MediaUsageProjector::class],
            AssetDetached::class => [DispatchWebhookListener::class, MediaUsageProjector::class],
            // SEO override upserts (a clear included) → local + edge purge of the entry's
            // rendered pages (seo-head spec §5). Entry tag only — never type-level tags.
            SeoMetaChanged::class => [
                SeoMetaChangedListener::class,
            ],
        ];

        // Collection row CRUD → audit log + analytics facts. Gated on the pack being INSTALLED
        // (class_exists) so removing the pack drops this wiring cleanly with no dangling reference.
        // CollectionAuditListener is unconditional (installed-gated only): a disabled-but-installed
        // analytics pack must still audit programmatic row mutations. AnalyticsBridgeListener is
        // always wired and ENABLED-gated per event (it reads the live switchboard itself): disabling
        // thallo.analytics, in the admin or the config map, hard-stops collection ingestion,
        // consistent with the pack's auth listeners and the read API (spec §7).
        if (class_exists(CollectionRowCreated::class)) {
            $listeners[CollectionRowCreated::class] = [CollectionAuditListener::class];
            $listeners[CollectionRowUpdated::class] = [CollectionAuditListener::class];
            $listeners[CollectionRowDeleted::class] = [CollectionAuditListener::class];
            $listeners[CollectionCreated::class] = [CollectionAuditListener::class];
            $listeners[CollectionUpdated::class] = [CollectionAuditListener::class];
            $listeners[CollectionDropped::class] = [CollectionAuditListener::class];

            $listeners[CollectionRowCreated::class][] = AnalyticsBridgeListener::class;
            $listeners[CollectionRowUpdated::class][] = AnalyticsBridgeListener::class;
            $listeners[CollectionRowDeleted::class][] = AnalyticsBridgeListener::class;
            $listeners[CollectionCreated::class][] = AnalyticsBridgeListener::class;
            $listeners[CollectionUpdated::class][] = AnalyticsBridgeListener::class;
            $listeners[CollectionDropped::class][] = AnalyticsBridgeListener::class;
        }

        // Content entry events → analytics facts. The bridge gates itself per event on the live
        // switchboard (see AnalyticsBridgeListener), so an admin switch-off stops content ingestion
        // on the next event. The audit bridge (CollectionAuditListener) is unaffected.
        $listeners[EntryCreated::class][]    = AnalyticsBridgeListener::class;
        $listeners[EntryUpdated::class][]    = AnalyticsBridgeListener::class;
        $listeners[EntryDeleted::class][]    = AnalyticsBridgeListener::class;
        $listeners[EntryPublished::class][]  = AnalyticsBridgeListener::class;
        $listeners[EntryUnpublished::class][] = AnalyticsBridgeListener::class;

        $listeners[DomainReverificationFailed::class][] = DomainReverificationAuditListener::class;
        $listeners[DomainRevoked::class][] = DomainReverificationAuditListener::class;
        $listeners[DomainReverified::class][] = DomainReverificationAuditListener::class;

        $listeners[ThemeFilesChanged::class][] = ThemeAuditListener::class;

        // Scheduled-task outcomes (framework 1.107) → each task's latest outcome, for Health.
        $listeners[ScheduledJobSucceeded::class][] = SchedulerOutcomeRecorder::class;
        $listeners[ScheduledJobFailed::class][] = SchedulerOutcomeRecorder::class;

        foreach ($listeners as $eventClass => $serviceIds) {
            foreach ($serviceIds as $serviceId) {
                $events->addListener($eventClass, '@' . $serviceId);
            }
        }
    }
}
