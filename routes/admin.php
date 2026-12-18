<?php

declare(strict_types=1);

use Thallo\Core\Content\Http\Controllers\BlockMigrationController;
use Thallo\Core\Content\Http\Controllers\BlockTypeController;
use Thallo\Core\Content\Http\Controllers\DocsSetupController;
use Thallo\Core\Content\Http\Controllers\PatternController;
use Thallo\Core\Content\Http\Controllers\StyleClassController;
use Thallo\Core\Content\Http\Controllers\ContentLossController;
use Thallo\Core\Content\Http\Controllers\ContentTypeController;
use Thallo\Core\Content\Http\Controllers\EntryController;
use Thallo\Core\Content\Http\Controllers\LocaleAdminController;
use Thallo\Core\Content\Http\Controllers\MigrationController;
use Thallo\Core\Content\Http\Controllers\PreviewController;
use Thallo\Core\Content\Http\Controllers\PublicationController;
use Thallo\Core\Content\Http\Controllers\RedirectController;
use Thallo\Core\Content\Http\Controllers\ScheduleController;
use Thallo\Core\Http\Controllers\ApiKeyAdminController;
use Thallo\Core\Http\Controllers\AssignableRolesController;
use Thallo\Core\Http\Controllers\CacheAdminController;
use Thallo\Core\Http\Controllers\CapabilityAdminController;
use Thallo\Core\Http\Controllers\CapabilityActivationController;
use Thallo\Core\Http\Controllers\ExtensionAdminController;
use Thallo\Core\Http\Controllers\FormSubmissionsController;
use Thallo\Core\Http\Controllers\GeneralSettingsController;
use Thallo\Core\Http\Controllers\HealthAdminController;
use Thallo\Core\Http\Controllers\UpdateStatusController;
use Thallo\Core\Http\Controllers\AdminUpdateController;
use Thallo\Core\Http\Controllers\IconInventoryController;
use Thallo\Core\Http\Controllers\ImportExportController;
use Thallo\Core\Http\Controllers\MediaAdminController;
use Thallo\Core\Http\Controllers\PlatformPaymentsSettingsController;
use Thallo\Core\Http\Controllers\RbacAdminController;
use Thallo\Core\Http\Controllers\RegionAdminController;
use Thallo\Core\Http\Controllers\LayoutAdminController;
use Thallo\Core\Http\Controllers\LayoutPreviewController;
use Thallo\Core\Http\Controllers\RegionPreviewController;
use Thallo\Core\Http\Controllers\ScheduledTasksController;
use Thallo\Core\Http\Controllers\TenancyAccessController;
use Thallo\Core\Http\Controllers\AdminUiSettingsController;
use Thallo\Core\Http\Controllers\UserAdminController;
use Thallo\Core\Http\Controllers\TenantHostCooldownController;
use Thallo\Core\Http\Controllers\TenantRolesController;
use Thallo\Core\Http\Controllers\SignupController;
use Thallo\Core\Http\Controllers\WebhookAdminController;
use Glueful\Extensions\Aegis\Controllers\PermissionController as AegisPermissionController;
use Glueful\Extensions\Aegis\Controllers\RoleController as AegisRoleController;
use Glueful\Extensions\Aegis\Controllers\UserRoleController as AegisUserRoleController;
use Glueful\Routing\Router;

/** @var Router $router */

/*
 * Admin authoring API. Every route is gated by the `auth` middleware (a Bearer JWT or an
 * API key resolves the principal) PLUS a `content_permission:<permission>` RBAC check. The
 * required permission is named per route in its @description. Auto-discovered by
 * RouteManifest; the provider must NOT loadRoutesFrom() this file.
 */
$router->group(['prefix' => '/v1/admin'], function (Router $router): void {
    $router->group([
        'middleware' => ['auth', 'tenant_profile:admin', 'tenant_bootstrap', 'admin_tenant_binding'],
    ], function (Router $router): void {
        $router->get('/tenancy/signup/members', [SignupController::class, 'memberSettings'])
            ->middleware('content_permission:tenant.members.manage');
        $router->put('/tenancy/signup/members', [SignupController::class, 'updateMemberSettings'])
            ->middleware('content_permission:tenant.members.manage');
        $router->get('/tenancy/roles', [TenantRolesController::class, 'index'])
            ->middleware('content_permission:tenant.roles.manage');
        $router->put('/tenancy/roles/{slug}/overrides', [TenantRolesController::class, 'overrides'])
            ->middleware('content_permission:tenant.roles.manage');
        $router->post('/tenancy/roles/preview', [TenantRolesController::class, 'preview'])
            ->middleware('content_permission:tenant.roles.manage');
        $router->get('/tenancy/roles/assignable', [TenantRolesController::class, 'assignable'])
            ->middleware('content_permission:tenant.members.manage');
        $router->post('/tenancy/roles', [TenantRolesController::class, 'create'])
            ->middleware('content_permission:tenant.roles.manage');
        $router->patch('/tenancy/roles/{slug}', [TenantRolesController::class, 'update'])
            ->middleware('content_permission:tenant.roles.manage');
        $router->delete('/tenancy/roles/{slug}', [TenantRolesController::class, 'delete'])
            ->middleware('content_permission:tenant.roles.manage');
    // Content type (model) management.
        $router->get('/content-types', [ContentTypeController::class, 'index'])
        ->middleware('content_permission:content.view');

        $router->post('/content-types', [ContentTypeController::class, 'store'])
        ->middleware('content_permission:content.manage');

        $router->get('/content-types/{slug}', [ContentTypeController::class, 'show'])
        ->middleware('content_permission:content.view');

        $router->patch('/content-types/{slug}', [ContentTypeController::class, 'update'])
        ->middleware('content_permission:content.manage');

        $router->patch('/content-types/{slug}/schema', [ContentTypeController::class, 'updateSchema'])
        ->middleware('content_permission:content.manage');

    // Destructive schema migrations: POST body is {ops:[{op:"rename",from,to}|{op:"delete",name}]};
    // responses wrap migration rows with status/progress/failure_report for polling.
        $router->post('/content-types/{slug}/migrations', [MigrationController::class, 'store'])
        ->middleware('content_permission:content.manage');

        $router->get('/content-types/{slug}/migrations', [MigrationController::class, 'index'])
        ->middleware('content_permission:content.view');

        $router->get('/content-types/{slug}/migrations/{migrationUuid}', [MigrationController::class, 'show'])
        ->middleware('content_permission:content.view');

        $router->delete('/content-types/{slug}', [ContentTypeController::class, 'destroy'])
        ->middleware('content_permission:content.manage');

    // Block-type registry (block-builder spec §1): the reusable block schemas that
    // `blocks` fields compose. Same permissions as content-type schema management.
        $router->get('/block-types', [BlockTypeController::class, 'index'])
        ->middleware('content_permission:content.view');

        $router->post('/block-types', [BlockTypeController::class, 'store'])
        ->middleware('content_permission:content.manage');

        // Before {slug}: what keeps the live theme from bringing its blocks, for whoever can solve it.
        $router->get('/block-types/theme-warning', [BlockTypeController::class, 'themeWarning'])
        ->middleware('content_permission:content.manage,templates.manage');

        $router->get('/block-types/{slug}', [BlockTypeController::class, 'show'])
        ->middleware('content_permission:content.view');

        $router->patch('/block-types/{slug}', [BlockTypeController::class, 'update'])
        ->middleware('content_permission:content.manage');

        $router->post('/block-types/{slug}/activate', [BlockTypeController::class, 'activate'])
        ->middleware('content_permission:content.manage');

        $router->post('/block-types/{slug}/deactivate', [BlockTypeController::class, 'deactivate'])
        ->middleware('content_permission:content.manage');

    // The server block factory (visual builder spec §5.5): a fresh block's canonical structure
    // and starter content, for anyone who may edit content.
        // The section and page library (the designer's Blocks tab): read with the right to see
        // content; inserting a pattern is an ordinary page edit.
        $router->get('/patterns', [PatternController::class, 'index'])
        ->middleware('content_permission:content.view');

        // A theme's starter page, ready to insert: its pictures copied into the media library. It saves no
        // entry, so the right to edit content is enough; whether the pictures come is the upload's own rule.
        // Limited as the upload route is: one ask may copy several pictures.
        $router->post('/patterns/{slug}/insert', [PatternController::class, 'insert'])
        ->middleware('content_permission:content.edit')
        ->rateLimit(30, 1)
        ->middleware('rate_limit');

        // Saved sections: a block saved from the stage into that library, reused as a copy. Any editor
        // reaches them; the controller decides by the section's scope (sections and templates design §5)
        // — a layout's needs templates.manage, a page's or region's content.manage — reading a rename's
        // or delete's scope from the stored section, not the request.
        $router->post('/saved-sections', [\Thallo\Core\Content\Http\Controllers\SavedSectionController::class, 'store'])
            ->middleware('content_permission:content.view');
        $router->patch(
            '/saved-sections/{id}',
            [\Thallo\Core\Content\Http\Controllers\SavedSectionController::class, 'update'],
        )
            ->middleware('content_permission:content.view');
        $router->delete(
            '/saved-sections/{id}',
            [\Thallo\Core\Content\Http\Controllers\SavedSectionController::class, 'destroy'],
        )
            ->middleware('content_permission:content.view');

        // "Set up documentation" (Settings › Import / Export): makes a content type and changes a
        // site setting, so it asks for what both of those ask for.
        $router->post('/docs/setup', [DocsSetupController::class, 'store'])
        ->middleware('content_permission:content.manage');

        $router->post('/block-types/{slug}/instance', [BlockTypeController::class, 'instance'])
        ->middleware('content_permission:content.edit');

    // Block-type schema migrations (block-migrations spec §2): declared rename/delete
    // ops with an eager queued backfill; one active migration per type.
        $router->post('/block-types/{slug}/migrations', [BlockMigrationController::class, 'store'])
        ->middleware('content_permission:content.manage');

        $router->get('/block-types/{slug}/migrations', [BlockMigrationController::class, 'index'])
        ->middleware('content_permission:content.view');

        $router->get('/block-types/{slug}/migrations/{migrationUuid}', [BlockMigrationController::class, 'show'])
        ->middleware('content_permission:content.view');

    // Usage scan + zero-usage hard delete (block-migrations spec §6).
        $router->get('/block-types/{slug}/usage', [BlockTypeController::class, 'usage'])
        ->middleware('content_permission:content.view');

        $router->delete('/block-types/{slug}', [BlockTypeController::class, 'destroy'])
        ->middleware('content_permission:content.manage');

    // Style classes (visual builder spec §4): site-owned records blocks compose through
    // settings.classes. Reads need content.view; writes need their own styles.manage.
        $router->get('/style-classes', [StyleClassController::class, 'index'])
        ->middleware('content_permission:content.view');

        $router->post('/style-classes', [StyleClassController::class, 'store'])
        ->middleware('content_permission:styles.manage');

        $router->get('/style-classes/{id}', [StyleClassController::class, 'show'])
        ->middleware('content_permission:content.view');

        $router->patch('/style-classes/{id}', [StyleClassController::class, 'update'])
        ->middleware('content_permission:styles.manage');

        $router->delete('/style-classes/{id}', [StyleClassController::class, 'destroy'])
        ->middleware('content_permission:styles.manage');

        $router->get('/style-classes/{id}/usage', [StyleClassController::class, 'usage'])
        ->middleware('content_permission:content.view');

        $router->post('/style-classes/{id}/jobs', [StyleClassController::class, 'queueJob'])
        ->middleware('content_permission:styles.manage');

        $router->get('/style-classes/{id}/jobs/{job}', [StyleClassController::class, 'showJob'])
        ->middleware('content_permission:content.view');

    // The palette (custom palette spec §4): usage, clearing and replacing a brand colour (by its permanent
    // id) need content.manage.
        $router->get('/appearance/palette/brand/{id}/usage', [\Thallo\Core\Content\Palette\Http\PaletteController::class, 'usage'])
        ->where('id', '[1-9][0-9]{0,3}')
        ->middleware('content_permission:content.manage');
    // The completed replacements an editor is missing (custom palette spec §5.3): the style schema's read rule.
        $router->get('/appearance/palette/replacements', [\Thallo\Core\Content\Palette\Http\PaletteController::class, 'replacements'])
        ->middleware('content_permission:content.edit,content.manage,templates.manage,styles.manage');
        $router->delete('/appearance/palette/brand/{id}', [\Thallo\Core\Content\Palette\Http\PaletteController::class, 'clear'])
        ->where('id', '[1-9][0-9]{0,3}')
        ->middleware('content_permission:content.manage');
        $router->post('/appearance/palette/preview', [\Thallo\Core\Content\Palette\Http\PaletteController::class, 'preview'])
        ->middleware('content_permission:content.manage');
        $router->post('/appearance/palette/brand/{id}/replace', [\Thallo\Core\Content\Palette\Http\PaletteController::class, 'replace'])
        ->where('id', '[1-9][0-9]{0,3}')
        ->middleware('content_permission:content.manage');
        $router->get('/appearance/palette/jobs', [\Thallo\Core\Content\Palette\Http\PaletteController::class, 'jobs'])
        ->middleware('content_permission:content.manage');
        $router->get('/appearance/palette/jobs/{id}', [\Thallo\Core\Content\Palette\Http\PaletteController::class, 'job'])
        ->middleware('content_permission:content.manage');
        $router->post('/appearance/palette/jobs/{id}/cancel', [\Thallo\Core\Content\Palette\Http\PaletteController::class, 'cancel'])
        ->middleware('content_permission:content.manage');
        $router->post('/appearance/palette/jobs/{id}/resume', [\Thallo\Core\Content\Palette\Http\PaletteController::class, 'resume'])
        ->middleware('content_permission:content.manage');

    // The font library (block typeface spec §2, §4.6): any editor reads the picker; usage and every
    // change need content.manage.
        $router->get('/fonts', [\Thallo\Core\Content\Fonts\Http\FontLibraryController::class, 'index'])
        ->middleware('content_permission:content.edit,content.manage,templates.manage,styles.manage');

        $router->get('/fonts/usage-counts', [\Thallo\Core\Content\Fonts\Http\FontLibraryController::class, 'usageCounts'])
        ->middleware('content_permission:content.manage');
        $router->get('/fonts/{id}/usage', [\Thallo\Core\Content\Fonts\Http\FontLibraryController::class, 'usage'])
        ->middleware('content_permission:content.manage');

        $router->post('/fonts', [\Thallo\Core\Content\Fonts\Http\FontLibraryController::class, 'store'])
        ->middleware('content_permission:content.manage');

        $router->patch('/fonts/{id}', [\Thallo\Core\Content\Fonts\Http\FontLibraryController::class, 'update'])
        ->middleware('content_permission:content.manage');

        $router->post('/fonts/{id}/faces', [\Thallo\Core\Content\Fonts\Http\FontLibraryController::class, 'addFace'])
        ->middleware('content_permission:content.manage');

        $router->delete('/fonts/{id}/faces/{blob_uuid}', [\Thallo\Core\Content\Fonts\Http\FontLibraryController::class, 'removeFace'])
        ->middleware('content_permission:content.manage');

        $router->delete('/fonts/{id}', [\Thallo\Core\Content\Fonts\Http\FontLibraryController::class, 'destroy'])
        ->middleware('content_permission:content.manage');

        $router->post('/fonts/{id}/restore', [\Thallo\Core\Content\Fonts\Http\FontLibraryController::class, 'restore'])
        ->middleware('content_permission:content.manage');

        $router->delete('/fonts/{id}/permanent', [\Thallo\Core\Content\Fonts\Http\FontLibraryController::class, 'purge'])
        ->middleware('content_permission:content.manage');

        $router->post('/fonts/{id}/read-again', [\Thallo\Core\Content\Fonts\Http\FontLibraryController::class, 'readAgain'])
        ->middleware('content_permission:content.manage');

    // Entry authoring (identity, drafts, preview).
        $router->get('/entries', [EntryController::class, 'index'])
        ->middleware('content_permission:content.view');

        $router->post('/entries', [EntryController::class, 'store'])
        ->middleware('content_permission:content.create');

        $router->get('/entries/{uuid}', [EntryController::class, 'show'])
        ->middleware('content_permission:content.view');

        $router->get('/entries/{uuid}/draft/{locale}', [EntryController::class, 'getDraft'])
        ->middleware('content_permission:content.view');

        $router->put('/entries/{uuid}/draft/{locale}', [EntryController::class, 'saveDraft'])
        ->middleware('content_permission:content.edit');

        $router->delete('/entries/{uuid}/draft/{locale}', [EntryController::class, 'discardDraft'])
        ->middleware('content_permission:content.edit');

        // Restore a retained version into the draft on the server (custom palette spec §4.5).
        $router->post('/entries/{uuid}/draft/{locale}/restore', [EntryController::class, 'restoreDraft'])
        ->middleware('content_permission:content.edit');

        $router->delete('/entries/{uuid}', [EntryController::class, 'destroy'])
        ->middleware('content_permission:content.delete');

        $router->get('/entries/{uuid}/locales', [EntryController::class, 'locales'])
        ->middleware('content_permission:content.view');

        $router->post('/entries/{uuid}/locales/{locale}', [EntryController::class, 'createLocaleDraft'])
        ->middleware('content_permission:content.create');

    // Per-locale content usage counts — used to warn before disabling a language.
        $router->get('/locales/{locale}/usage', [LocaleAdminController::class, 'usage'])
        ->middleware('content_permission:content.manage');

        $router->get('/entries/{uuid}/versions/{locale}', [PublicationController::class, 'versions'])
        ->middleware('content_permission:content.view');

        $router->get('/entries/{uuid}/routes', [EntryController::class, 'routes'])
        ->middleware('content_permission:content.view');

        $router->put('/entries/{uuid}/routes/{locale}', [EntryController::class, 'assignRoute'])
        ->middleware('content_permission:content.edit');

        $router->delete('/entries/{uuid}/routes/{locale}', [EntryController::class, 'removeRoute'])
        ->middleware('content_permission:content.edit');

    // SEO redirects: POST body is {locale, source_slug, target:{url|entry_uuid, content_type?, locale?}, status};
    // responses wrap redirect rows and their computed target_state (live|broken).
        $router->post('/content-types/{slug}/redirects', [RedirectController::class, 'store'])
        ->middleware('content_permission:content.routes');

        $router->get('/content-types/{slug}/redirects', [RedirectController::class, 'index'])
        ->middleware('content_permission:content.routes');

        $router->delete('/redirects/{uuid}', [RedirectController::class, 'destroy'])
        ->middleware('content_permission:content.routes');

        $router->post('/entries/{uuid}/preview/{locale}', [PreviewController::class, 'mint'])
        ->middleware('content_permission:content.view');

    // Loop C: apply the CURRENT working fields as an ephemeral preview. Reveals
    // UNSAVED edits through the preview token, so it takes the editor's permission.
        $router->post('/entries/{uuid}/preview/{locale}/apply', [EntryController::class, 'applyPreview'])
        ->middleware('content_permission:content.edit');

    // Scheduled publication: POST body is {action:"publish"|"unpublish", run_at:<absolute ISO-8601 with timezone>};
    // response wraps {schedule:{...row,replaced:bool}}. GET returns {schedules:[...history]}.
        $router->post('/entries/{uuid}/schedules/{locale}', [ScheduleController::class, 'store'])
        ->middleware('content_permission:content.publish');

        $router->get('/entries/{uuid}/schedules', [ScheduleController::class, 'index'])
        ->middleware('content_permission:content.view');

        $router->delete('/entries/{uuid}/schedules/{scheduleUuid}', [ScheduleController::class, 'destroy'])
        ->middleware('content_permission:content.publish');

    // Publication lifecycle.
        $router->post('/entries/{uuid}/publish/{locale}', [PublicationController::class, 'publish'])
        ->middleware('content_permission:content.publish');

        $router->post('/entries/{uuid}/unpublish/{locale}', [PublicationController::class, 'unpublish'])
        ->middleware('content_permission:content.publish');

        $router->post('/entries/{uuid}/rollback/{locale}', [PublicationController::class, 'rollback'])
        ->middleware('content_permission:content.publish');

    // Email settings + templates moved to the glueful/email-notification extension's own
    // API (/email/settings, /email/templates — root-mounted, gated email.templates.manage).
    // The old .env-writing controller retired with the DB-backed settings store.
    });

    $router->group(['middleware' => ['tenant_system', 'auth']], function (Router $router): void {
        // Vendored icon inventory for the admin icon picker.
        $router->get('/icons', [IconInventoryController::class, 'index'])
            ->middleware('content_permission:content.view');
    });

    $router->group([
        'middleware' => ['auth', 'tenant_profile:admin', 'tenant_bootstrap', 'admin_tenant_binding'],
    ], function (Router $router): void {
        // Global chrome regions (header/footer block lists) — chrome is content policy.
        $router->get('/regions', [RegionAdminController::class, 'index'])
            ->middleware('content_permission:content.view');

    // The header & footer stage (regions-stage spec §4.1, §4.3): a session pins both saved regions;
    // an apply builds that session's own working copy. Neither writes a region.
        $router->post('/regions/preview/session', [RegionPreviewController::class, 'session'])
        ->middleware('content_permission:content.view');
        $router->post('/regions/preview/apply', [RegionPreviewController::class, 'apply'])
        ->middleware('content_permission:content.manage');

        // Layouts (type layouts spec §5.5, §6.1): the list, a layout's samples, Save and Remove.
        $router->get('/layouts', [LayoutAdminController::class, 'index'])
            ->middleware('content_permission:content.view');
        $router->get('/layouts/{surface}/{target}/samples', [LayoutAdminController::class, 'samples'])
            ->middleware('content_permission:templates.manage');
        $router->put('/layouts/{surface}/{target}', [LayoutAdminController::class, 'save'])
            ->middleware('content_permission:templates.manage');
        $router->delete('/layouts/{surface}/{target}', [LayoutAdminController::class, 'destroy'])
            ->middleware('content_permission:templates.manage');

        // A layout's stage (type layouts spec §5.2, §5.3): a session pins the saved layout (or the
        // starter); an apply builds that session's own working copy. Neither writes a layout.
        $router->post('/layouts/preview/session', [LayoutPreviewController::class, 'session'])
            ->middleware('content_permission:templates.manage');
        $router->post('/layouts/preview/apply', [LayoutPreviewController::class, 'apply'])
            ->middleware('content_permission:templates.manage');

        // One batch save for both regions (regions-stage spec §4.5).
        $router->put('/regions', [RegionAdminController::class, 'saveAll'])
        ->middleware('content_permission:content.manage');

        $router->put('/regions/{slug}', [RegionAdminController::class, 'update'])
        ->middleware('content_permission:content.manage');

    // Form submissions triage (form-block spec §11). Static routes (unread-count,
    // export.csv) precede the {uuid} routes; the router resolves static first anyway.
        $router->get('/form-submissions', [FormSubmissionsController::class, 'index'])
        ->middleware('content_permission:content.manage');

        $router->get('/form-submissions/unread-count', [FormSubmissionsController::class, 'unreadCount'])
        ->middleware('content_permission:content.manage');

        $router->get('/form-submissions/export.csv', [FormSubmissionsController::class, 'export'])
        ->middleware('content_permission:content.manage');

        $router->get('/form-submissions/forms', [FormSubmissionsController::class, 'forms'])
        ->middleware('content_permission:content.manage');

        $router->post('/form-submissions/delete', [FormSubmissionsController::class, 'destroyMany'])
        ->middleware('content_permission:content.manage');

        $router->get('/form-submissions/{uuid}', [FormSubmissionsController::class, 'show'])
        ->middleware('content_permission:content.manage');

        $router->patch('/form-submissions/{uuid}/read', [FormSubmissionsController::class, 'read'])
        ->middleware('content_permission:content.manage');

        $router->delete('/form-submissions/{uuid}', [FormSubmissionsController::class, 'destroy'])
        ->middleware('content_permission:content.manage');

    // A block field's server-provided choices (search block spec §3.9). The route needs
    // content.edit (an author can load a field's choices); each source then checks its own
    // permission. GET /field-options/{source} — permission: content.edit.
        $router->get('/field-options/{source}', [\Thallo\Core\Content\Fields\FieldOptionsController::class, 'show'])
        ->middleware('content_permission:content.edit');

    // Instance General settings — site identity, default locale, delivery defaults, feature toggles
    // (persisted as env keys in .env).
        $router->get('/settings/general', [GeneralSettingsController::class, 'show'])
        ->middleware('content_permission:content.manage');

        $router->put('/settings/general', [GeneralSettingsController::class, 'update'])
            ->middleware('content_permission:content.manage');

        // What a change of theme would hide. The save above refuses with such a search.
        $router->post('/content-loss/{search}/continue', [ContentLossController::class, 'advance'])
            ->middleware('content_permission:content.manage,templates.manage');
        $router->get('/content-loss/{search}', [ContentLossController::class, 'show'])
            ->middleware('content_permission:content.manage,templates.manage');
    });

    $router->group(['middleware' => ['tenant_system', 'auth']], function (Router $router): void {
        // The signed-in user's own account (Profile and Security): only ever the caller's, so being
        // signed in is the whole gate.
        $router->get('/account', [\Thallo\Core\Http\Controllers\AccountAdminController::class, 'show']);
        $router->patch('/account', [\Thallo\Core\Http\Controllers\AccountAdminController::class, 'update']);
        $router->post('/account/password', [\Thallo\Core\Http\Controllers\AccountAdminController::class, 'password'])
            ->rateLimit(5, 1)
            ->middleware('rate_limit');

        // The admin's menus and landing page per role and per user: tidying, not access.
        $router->get('/ui-settings/roles/{uuid}', [AdminUiSettingsController::class, 'showRole'])
            ->middleware('content_permission:users.roles.manage');
        $router->put('/ui-settings/roles/{uuid}', [AdminUiSettingsController::class, 'updateRole'])
            ->middleware('content_permission:users.roles.manage');
        $router->get('/ui-settings/users/{uuid}', [AdminUiSettingsController::class, 'showUser'])
            ->middleware('content_permission:users.edit');
        $router->put('/ui-settings/users/{uuid}', [AdminUiSettingsController::class, 'updateUser'])
            ->middleware('content_permission:users.edit');

        // Admin user management (app-owned policy over glueful/users' store primitives). The list/read
        // lives in glueful/users (`GET /v1/users`); creating and removing users is product policy.
        $router->get('/users/assignable-roles', [AssignableRolesController::class, 'index'])
            ->middleware('content_permission:users.roles.manage');

        $router->post('/users', [UserAdminController::class, 'store'])
            ->middleware('content_permission:users.create');

        $router->patch('/users/{uuid}', [UserAdminController::class, 'update'])
        ->middleware('content_permission:users.edit');

        $router->delete('/users/{uuid}', [UserAdminController::class, 'destroy'])
        ->middleware('content_permission:users.delete');

        // Roles and permissions. Reads are glueful/aegis's own; every write goes through
        // RbacAdminController's escalation checks. Aegis's /rbac routes are off (rbac.routes.enabled).
        $router->get('/rbac/roles', [AegisRoleController::class, 'index'])
            ->middleware('content_permission:roles.view');
        $router->post('/rbac/roles', [RbacAdminController::class, 'createRole'])
            ->middleware('content_permission:roles.create');
        $router->put('/rbac/roles/{uuid}', [RbacAdminController::class, 'updateRole'])
            ->middleware('content_permission:roles.edit');
        $router->delete('/rbac/roles/{uuid}', [RbacAdminController::class, 'deleteRole'])
            ->middleware('content_permission:roles.delete');
        $router->get('/rbac/roles/{uuid}/permissions', [AegisRoleController::class, 'getPermissions'])
            ->middleware('content_permission:roles.view');
        $router->put('/rbac/roles/{uuid}/permissions', [RbacAdminController::class, 'replaceRolePermissions'])
            ->middleware('content_permission:roles.edit');
        $router->get('/rbac/permissions', [AegisPermissionController::class, 'index'])
            ->middleware('content_permission:roles.view');
        $router->post('/rbac/permissions/batch-assign', [RbacAdminController::class, 'grantUserPermissions'])
            ->middleware('content_permission:users.edit');
        $router->post('/rbac/permissions/batch-revoke', [RbacAdminController::class, 'revokeUserPermissions'])
            ->middleware('content_permission:users.edit');
        $router->get('/rbac/users/{user_uuid}/roles', [AegisUserRoleController::class, 'getUserRoles'])
            ->middleware('content_permission:users.view');
        $router->get('/rbac/users/{user_uuid}/permissions', [AegisPermissionController::class, 'getUserDirectPermissions'])
            ->middleware('content_permission:users.view');

    // Extensions — list/toggle installed glueful-extension packages.
    // Enable/disable rewrites config/extensions.php (dev only). All gated by system.access.
        $router->get('/extensions', [ExtensionAdminController::class, 'index'])
        ->middleware('content_permission:system.access');

        $router->post('/extensions/enable', [ExtensionAdminController::class, 'enable'])
        ->middleware('content_permission:system.access');

        $router->post('/extensions/disable', [ExtensionAdminController::class, 'disable'])
        ->middleware('content_permission:system.access');

        $router->get('/extensions/{vendor}/{name}/readme', [ExtensionAdminController::class, 'readme'])
            ->middleware('content_permission:system.access');
    });

    $router->group([
        'middleware' => ['auth', 'tenant_profile:admin', 'tenant_bootstrap', 'admin_tenant_binding'],
    ], function (Router $router): void {
        // Media library — list/search over blobs + CMS metadata (alt/caption/tags) + usage.
        $router->get('/media', [MediaAdminController::class, 'index'])
            ->middleware('content_permission:content.view');

        $router->get('/media/{uuid}', [MediaAdminController::class, 'show'])
        ->middleware('content_permission:content.view');

        $router->get('/media/{uuid}/usage', [MediaAdminController::class, 'usage'])
        ->middleware('content_permission:content.view');

        $router->post('/media/{uuid}/optimize', [MediaAdminController::class, 'optimize'])
        ->middleware('content_permission:content.manage');

        $router->patch('/media/{uuid}', [MediaAdminController::class, 'update'])
        ->middleware('content_permission:content.manage');

        $router->delete('/media/{uuid}', [MediaAdminController::class, 'destroy'])
            ->middleware('content_permission:content.manage');
    });

    $router->group(['middleware' => ['tenant_system', 'auth']], function (Router $router): void {
        $router->get('/settings/signup', [SignupController::class, 'singleStoreMemberSettings'])
            ->middleware('content_permission:users.roles.manage');
        $router->put('/settings/signup', [SignupController::class, 'updateSingleStoreMemberSettings'])
            ->middleware('content_permission:users.roles.manage');
        $router->get('/settings/signup/roles', [TenantRolesController::class, 'index'])
            ->middleware('content_permission:users.roles.manage');
        $router->put('/settings/signup/roles/{slug}/overrides', [TenantRolesController::class, 'overrides'])
            ->middleware('content_permission:users.roles.manage');
        $router->post('/settings/signup/roles/preview', [TenantRolesController::class, 'preview'])
            ->middleware('content_permission:users.roles.manage');
        $router->post('/settings/signup/roles', [TenantRolesController::class, 'create'])
            ->middleware('content_permission:users.roles.manage');
        $router->patch('/settings/signup/roles/{slug}', [TenantRolesController::class, 'update'])
            ->middleware('content_permission:users.roles.manage');
        $router->delete('/settings/signup/roles/{slug}', [TenantRolesController::class, 'delete'])
            ->middleware('content_permission:users.roles.manage');

        // API keys — system-wide list/create/rotate/revoke over the framework `api_keys` store. The
        // plaintext key is returned only on create/rotate. All gated by system.access.
        $router->get('/api-keys', [ApiKeyAdminController::class, 'index'])
            ->middleware('content_permission:system.access');

        $router->post('/api-keys', [ApiKeyAdminController::class, 'store'])
        ->middleware('content_permission:system.access');

        $router->get('/api-keys/{uuid}', [ApiKeyAdminController::class, 'show'])
        ->middleware('content_permission:system.access');

        $router->post('/api-keys/{uuid}/rotate', [ApiKeyAdminController::class, 'rotate'])
        ->middleware('content_permission:system.access');

        $router->patch('/api-keys/{uuid}/scopes', [ApiKeyAdminController::class, 'updateScopes'])
        ->middleware('content_permission:system.access');

        // A key's workspace is set when it is created and never changes: no route changes it.

        $router->delete('/api-keys/{uuid}', [ApiKeyAdminController::class, 'destroy'])
            ->middleware('content_permission:system.access');
    });

    $router->group([
        'middleware' => ['auth', 'tenant_profile:admin', 'tenant_bootstrap', 'admin_tenant_binding'],
    ], function (Router $router): void {
        // Webhooks — the framework's webhook engine (subscriptions + deliveries) in the admin, all
        // through WebhookAdminController. Gated by webhooks.view / webhooks.manage (workspace
        // capabilities: the workspace role with workspaces on, the global role with them off), not
        // the framework's system.config.*, which also gates the extension manager. With workspaces
        // on, a caller without tenancy.manage works only with the selected workspace's webhooks.
        $router->get('/webhooks/subscriptions', [WebhookAdminController::class, 'listSubscriptions'])
            ->middleware('content_permission:webhooks.view');
        $router->post('/webhooks/subscriptions', [WebhookAdminController::class, 'createSubscription'])
            ->middleware('content_permission:webhooks.manage');
        $router->get('/webhooks/subscriptions/{id}', [WebhookAdminController::class, 'getSubscription'])
            ->middleware('content_permission:webhooks.view');
        $router->patch('/webhooks/subscriptions/{id}', [WebhookAdminController::class, 'updateSubscription'])
            ->middleware('content_permission:webhooks.manage');
        $router->delete('/webhooks/subscriptions/{id}', [WebhookAdminController::class, 'deleteSubscription'])
            ->middleware('content_permission:webhooks.manage');
        $router->post('/webhooks/subscriptions/{id}/rotate-secret', [WebhookAdminController::class, 'rotateSecret'])
            ->middleware('content_permission:webhooks.manage');
        $router->post('/webhooks/subscriptions/{id}/test', [WebhookAdminController::class, 'testSubscription'])
            ->middleware('content_permission:webhooks.manage');
        $router->get('/webhooks/subscriptions/{id}/stats', [WebhookAdminController::class, 'getSubscriptionStats'])
            ->middleware('content_permission:webhooks.view');
        $router->get('/webhooks/deliveries', [WebhookAdminController::class, 'listDeliveries'])
            ->middleware('content_permission:webhooks.view');
        $router->get('/webhooks/deliveries/{id}', [WebhookAdminController::class, 'getDelivery'])
            ->middleware('content_permission:webhooks.view');
        $router->post('/webhooks/deliveries/{id}/retry', [WebhookAdminController::class, 'retryDelivery'])
            ->middleware('content_permission:webhooks.manage');
    });

    $router->group(['middleware' => ['tenant_system', 'auth']], function (Router $router): void {
        // Capabilities — reports installed packs whose capability is enabled by the switchboard.
        // Read-only DISCOVERY for the admin SPA (which modules exist), deliberately gated by
        // auth alone — NOT `system.access`: a workspace owner with e.g. `navigation.manage`
        // must be able to discover the Navigation module without system-operator rights.
        // It leaks only pack availability, never data; every actual feature endpoint keeps
        // its own `content_permission:*` gate.
        $router->get('/capabilities', [CapabilityAdminController::class, 'index']);

        // The operator switchboard (schema program Task 7): every registered capability with
        // requested/availability/effective state, and the requested-state flip. Operator-only —
        // unlike the discovery feed above, these carry `system.access`. The PUT is pure
        // bearer-auth like every admin mutation (no cookie, no CSRF surface).
        $router->get('/capabilities/manage', [CapabilityAdminController::class, 'manage'])
            ->middleware('content_permission:system.access');
        $router->put('/capabilities/{id}', [CapabilityAdminController::class, 'update'])
            ->middleware('content_permission:system.access');
        // Turning on a feature with an activation flow (Commerce, Subscriptions): start, continue
        // in a freshly booted request, or cancel a generation.
        $router->post('/capabilities/{id}/activation', [CapabilityActivationController::class, 'start'])
            ->middleware('content_permission:system.access');
        $router->post('/capabilities/{id}/activation/continue', [CapabilityActivationController::class, 'continue'])
            ->middleware('content_permission:system.access');
        $router->delete('/capabilities/{id}/activation', [CapabilityActivationController::class, 'cancel'])
            ->middleware('content_permission:system.access');

    // Utilities — system ops tools (Health, Cache, Scheduled tasks). All gated by system.access.
        $router->get('/health', [HealthAdminController::class, 'show'])
        ->middleware('content_permission:system.access');

        // Any signed-in admin user may read it (the version shows in the user menu); never anonymous.
        $router->get('/update-status', [UpdateStatusController::class, 'show']);
        // Health's "Check now": asks Packagist without waiting for the daily check.
        $router->post('/update-status/check', [UpdateStatusController::class, 'check'])
            ->middleware('content_permission:system.access')
            ->rateLimit(6, 1, by: 'user')
            ->middleware('rate_limit');
        // Updating from the admin (docs/upgrading.md): owner only. PHP-FPM checks, files and cancels a
        // request; the update runner, scheduled by the owner as the code owner, does the update.
        $router->get('/updates/preflight', [AdminUpdateController::class, 'preflight'])
            ->middleware('content_permission:system.config');
        $router->post('/updates', [AdminUpdateController::class, 'start'])
            ->middleware('content_permission:system.config');
        $router->delete('/updates/current', [AdminUpdateController::class, 'cancel'])
            ->middleware('content_permission:system.config');

        $router->get('/cache', [CacheAdminController::class, 'show'])
        ->middleware('content_permission:system.access');

        $router->post('/cache/clear', [CacheAdminController::class, 'clear'])
        ->middleware('content_permission:system.access');

        $router->get('/scheduled-tasks', [ScheduledTasksController::class, 'index'])
        ->middleware('content_permission:system.access');

        $router->post('/scheduled-tasks/{name}/run', [ScheduledTasksController::class, 'run'])
            ->middleware('content_permission:system.access');
    });

    $router->group([
        'middleware' => ['auth', 'tenant_profile:admin', 'tenant_bootstrap', 'admin_tenant_binding'],
    ], function (Router $router): void {
        // Import/Export: the glueful/import-export extension owns the job API (under /import-export), but
        // ships no route to download an export result or upload an import file — these Thallo routes fill
        // both gaps (the importer reads from the uploads disk; see config/import_export.php source_roots).
        $router->get('/import-export/jobs/{uuid}/download', [ImportExportController::class, 'download'])
            ->where('uuid', '[A-Za-z0-9_-]+')
            ->middleware('content_permission:content.manage');

        $router->post('/import-export/upload', [ImportExportController::class, 'upload'])
            ->middleware('content_permission:content.manage');

        // Documentation from GitHub (docs sync design §6, §9): what a manual zip import needs,
        // both permissions, to change anything; import_export.view to read the card.
        $docsSync = \Thallo\Core\Content\Http\Controllers\DocsSyncController::class;
        $write = static function ($route): void {
            $route->middleware('content_permission:content.manage')
                ->middleware('import_export_permission:import_export.run_import');
        };
        $router->get('/docs-sync', [$docsSync, 'show'])
            ->middleware('import_export_permission:import_export.view');
        $router->get('/docs-sync/runs/{run}', [$docsSync, 'runPages'])
            ->where('run', '[A-Za-z0-9_-]+')
            ->middleware('import_export_permission:import_export.view');
        $write($router->put('/docs-sync/source', [$docsSync, 'saveSource']));
        $write($router->delete('/docs-sync/source', [$docsSync, 'deleteSource']));
        $write($router->post('/docs-sync/run', [$docsSync, 'start']));
        $write($router->post('/docs-sync/runs/{run}/cancel', [$docsSync, 'cancel'])->where('run', '[A-Za-z0-9_-]+'));
        $write($router->post('/docs-sync/runs/{run}/release', [$docsSync, 'release'])->where('run', '[A-Za-z0-9_-]+'));
    });

    $router->get('/tenancy/access', [TenancyAccessController::class, 'access'])
        ->middleware('auth')
        ->middleware('tenant_profile:admin,soft')
        ->middleware('tenant_bootstrap:optional');

    $router->post('/tenancy/hosts/cooldown/override', [TenantHostCooldownController::class, 'override'])
        ->middleware('auth')
        ->middleware('tenant_system')
        ->middleware('content_permission:tenancy.manage');

    $router->post('/tenancy/roles/{tenant}/reset', [TenantRolesController::class, 'reset'])
        ->middleware('auth')
        ->middleware('tenant_system')
        ->middleware('content_permission:tenancy.manage');

    $router->get('/tenancy/signup/workspaces', [SignupController::class, 'workspaceSettings'])
        ->middleware('auth')
        ->middleware('tenant_system')
        ->middleware('content_permission:tenancy.manage');
    $router->put('/tenancy/signup/workspaces', [SignupController::class, 'updateWorkspaceSettings'])
        ->middleware('auth')
        ->middleware('tenant_system')
        ->middleware('content_permission:tenancy.manage');

    // Platform-payments-settings spec §2 (Task 6): the neutral Settings -> Payments API,
    // replacing thallo-commerce's retired `/v1/admin/commerce/payments` (commerce-owned
    // SettingsStore -> app-owned PlatformPaymentSettingsStore, commerce.manage ->
    // tenancy.manage). Gateway credentials are platform/installation-level infrastructure
    // (see Thallo\Core\Settings\PlatformPaymentSettingsStore's own docblock), so this sits at the
    // platform-operator authority tier — the same `['auth', 'tenant_system',
    // 'content_permission:tenancy.manage']` group thallo-subscriptions' admin surface uses —
    // never gated by any pack capability.
    $router->group([
        'middleware' => ['auth', 'tenant_system', 'content_permission:tenancy.manage'],
    ], function (Router $router): void {
        $router->get('/settings/payments', [PlatformPaymentsSettingsController::class, 'show'])
            ->name('thallo.settings.payments.show');
        $router->put('/settings/payments', [PlatformPaymentsSettingsController::class, 'update'])
            ->name('thallo.settings.payments.update');
    });
});
