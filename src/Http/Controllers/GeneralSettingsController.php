<?php

declare(strict_types=1);

namespace Thallo\Core\Http\Controllers;

use Thallo\Core\Http\DTOs\Responses\GeneralSettingsResultData;
use Thallo\Core\Http\DTOs\UpdateGeneralSettingsData;
use Thallo\Core\Settings\GeneralSettings;
use Glueful\Bootstrap\ApplicationContext;
use Glueful\Events\EventService;
use Glueful\Http\Response;
use Glueful\Routing\RouteCache;
use Glueful\Routing\RouteManifest;
use Symfony\Component\HttpFoundation\Request;
use Thallo\Contracts\Content\LiveContentBusy;
use Thallo\Contracts\Content\LiveContentLock;
use Thallo\Contracts\Delivery\PreviewThemeValidator;
use Thallo\Contracts\Settings\ThemeAppearanceChanged;
use Thallo\Contracts\Style\StyleArtifactCompiler;
use Thallo\Contracts\Style\StyleCompileFailed;
use Thallo\Contracts\Settings\ThemeChanged;
use Thallo\Contracts\Themes\ContentLoss;
use Thallo\Contracts\Themes\ContentLossSearch;
use Thallo\Contracts\Themes\ContentLossTitles;
use Thallo\Contracts\Themes\ContentLossUnavailable;
use Thallo\Contracts\Themes\ContentWouldDisappear;
use Thallo\Contracts\Themes\ThemeActivationCheck;
use Thallo\Contracts\Themes\ThemeBlockLoss;
use Thallo\Contracts\Themes\ThemeChangeBlocked;
use Thallo\Contracts\Themes\ThemeChangeBusy;
use Thallo\Contracts\ThemeBlocks\BlocksChangedMeanwhile;
use Thallo\Contracts\ThemeBlocks\ThemeChoicePlan;
use Thallo\Contracts\Themes\ThemeChangeLockLost;
use Thallo\Contracts\ThemeBlocks\ThemeBlocksOfChoice;
use Thallo\Contracts\Themes\ThemeChangeLock;
use Thallo\Contracts\Themes\ThemeChangeLockUnavailable;
use Thallo\Core\Content\Blocks\Loss\LossWorkspaces;
use Thallo\Core\Settings\PaletteSettings;
use Thallo\Core\Support\ActorHelper;
use Thallo\Render\Theme\ThemeColors;
use Thallo\Render\Theme\ThemeDesign;
use Glueful\Routing\Attributes\ApiOperation;
use Glueful\Routing\Attributes\ApiResponse;

/**
 * Read/write the instance "General" settings — site identity, default locale, content-delivery
 * defaults, and feature toggles.
 *
 * Backed by the `settings` table via {@see GeneralSettings}: a stored row overrides the
 * deploy-time config/.env default, so a save takes effect on the next request across every instance
 * with no restart (unlike the `.env`-backed email settings). Gated by `content.manage` — see
 * routes/admin.php.
 */
final class GeneralSettingsController
{
    private const PER_PAGE_CAP = 1000;

    /** The most templates a refused theme is refused with by name. */
    private const NAMED_PROBLEMS = 5;

    /**
     * For tests: told when a chosen theme is about to be stored (`found`), and in the transaction when the last
     * look has been made and the theme is written. A save with blocks also reports their write and the commit.
     */
    private readonly ?\Closure $step;

    public function __construct(
        private readonly GeneralSettings $settings,
        private readonly ApplicationContext $context,
        private readonly ?\Thallo\Contracts\Delivery\PublicRouteResolver $resolver = null,
        private readonly ?\Thallo\Core\Content\Repositories\ContentTypeRepository $contentTypes = null,
        /** Soft-bound (theme-setting spec §1): null = render pack absent, theme is inert. */
        private readonly ?PreviewThemeValidator $themeValidator = null,
        private readonly ?EventService $events = null,
        /** Names the failing homepage condition; the resolver above stays the authority. */
        private readonly ?\Thallo\Core\Content\Delivery\HomepageEligibility $homepageEligibility = null,
        /** Soft-bound (visual builder spec §2.4): a theme switch compiles its artifact before activating. */
        private readonly ?StyleArtifactCompiler $styleCompiler = null,
        /** The font library (block typeface spec §2.8): Custom's families must be in it. */
        private readonly ?\Thallo\Contracts\Fonts\FontLibraryReader $fonts = null,
        /** Taken around every write of Custom's assignments (spec §2.7), as the upgrade takes it. */
        private readonly ?\Thallo\Core\Settings\AppearanceLock $appearanceLock = null,
        /** The palette's keys (custom palette spec §2): validation and their stored spelling. */
        private readonly ?\Thallo\Core\Settings\PaletteSettings $palette = null,
        /** Palette keys are written under the palette row, checked against running replacements (§4.3). */
        private readonly ?\Thallo\Core\Content\Palette\PaletteMutations $paletteMutations = null,
        /** The palette row, taken first so the palette keys and the default locale commit together. */
        private readonly ?\Thallo\Core\Content\Palette\PaletteFence $paletteFence = null,
        /** Soft-bound, as is the check: taken around a save that chooses another theme. */
        private readonly ?ThemeChangeLock $themeLock = null,
        /** Whether a theme works with what was edited for it in the Theme editor. */
        private readonly ?ThemeActivationCheck $themeActivation = null,
        /** Which blocks a choice takes away, soft-bound with the render pack; then where they are. */
        private readonly ?ThemeBlockLoss $blockLoss = null,
        private readonly ?ContentLossSearch $contentLoss = null,
        private readonly ?ContentLossTitles $lossTitles = null,
        private readonly ?LossWorkspaces $workspaces = null,
        /** Keeps a page from being published between the last look at the content and the new theme. */
        private readonly ?LiveContentLock $liveContent = null,
        ?callable $step = null,
        private readonly ?ThemeBlocksOfChoice $themeBlocks = null,
    ) {
        $this->step = $step === null ? null : $step(...);
    }

    /** GET /v1/admin/settings/general */
    #[ApiOperation(
        summary: 'Get general settings',
        description: 'Effective instance settings (site identity, default locale, delivery defaults, '
            . 'feature toggles): a settings override, else the config/.env default. Requires '
            . '`content.manage`.',
        tags: ['Thallo Settings'],
    )]
    #[ApiResponse(200, schema: GeneralSettingsResultData::class, description: 'Current general settings.')]
    public function show(): Response
    {
        return Response::success(['settings' => $this->settings->all()], 'General settings retrieved.');
    }

    /**
     * The colour mode to store: what was sent, except a site that never chose keeps following the
     * install default (THALLO_COLOR_MODE_ENABLED) when the page sends back the value it was shown.
     */
    private function colorModeToStore(?string $mode): ?string
    {
        if ($mode === null) {
            return null;
        }
        $unchosen = $this->settings->storedValue('theme_color_mode') === null;
        return $unchosen && $mode === $this->settings->themeColorMode() ? null : $mode;
    }

    /**
     * The site's identity as every rendered page shows it.
     *
     * @return list<string>
     */
    private function identity(): array
    {
        return [
            $this->settings->siteLogo(),
            $this->settings->siteLogoDark(),
            $this->settings->siteFavicon(),
            $this->settings->siteName(),
        ];
    }

    /** PUT /v1/admin/settings/general */
    #[ApiOperation(
        summary: 'Update general settings',
        description: 'Persists the submitted settings to settings (only supplied fields change). '
            . 'Applies on the next request — no restart. A theme that would hide content that visitors see is '
            . 'refused until `hide_blocks` confirms the complete list. Requires `content.manage`.',
        tags: ['Thallo Settings'],
    )]
    #[ApiResponse(200, schema: GeneralSettingsResultData::class, description: 'Settings saved.')]
    #[ApiResponse(409, description: 'Nothing was saved. Either a theme or content is being changed just now: try '
        . 'again. Or the server has to be put right first, and the message says how. Or '
        . '`error.details.code` is `CONTENT_WOULD_DISAPPEAR`, and `error.details.loss` is what the '
        . 'chosen theme would hide, as the content-loss routes answer it: go on with its `search` until it is '
        . 'complete, then send the same settings with it as `hide_blocks`.')]
    #[ApiResponse(422, description: 'Invalid value (non-positive page size, max < default, …).')]
    public function update(UpdateGeneralSettingsData $input, ?Request $request = null): Response
    {
        try {
            $answer = $this->tryToStore($input, $request);
            if ($answer instanceof ContentLoss && $answer->complete && !$answer->asks) {
                // Visitors lose nothing. The lock was let go of for the search, so everything is worked out again,
                // and only once: what changes again meanwhile is for the next save.
                $this->settings->clearStoreCache();
                $answer = $this->tryToStore($input, $request, $answer);
            }
        } catch (ContentLossUnavailable $e) {
            return Response::error($e->getMessage(), 409);
        }
        return $answer instanceof ContentLoss ? $this->wouldDisappear($answer, $request) : $answer;
    }

    /**
     * @param ?ContentLoss $found what was found for this save, with nothing in it to ask about
     * @return Response|ContentLoss what the theme would hide, and then nothing is stored
     */
    private function tryToStore(
        UpdateGeneralSettingsData $input,
        ?Request $request,
        ?ContentLoss $found = null,
    ): Response|ContentLoss {
        $theme = $this->themeToStore($input->theme);
        if ($theme === null || $this->themeLock === null) {
            $done = $this->store($input, $theme, $request, $found, false);
        } else {
            // Until it is stored, nobody deletes or replaces the theme or edits its templates.
            $store = function (bool $isLocked = true) use ($input, $theme, $request, $found): Response|\Closure {
                $this->settings->clearStoreCache(); // what was read before the wait may have changed
                return $this->store($input, $theme, $request, $found, $isLocked);
            };
            try {
                $done = $this->themeLock->exclusive($store);
            } catch (ThemeChangeBusy | ThemeChangeBlocked $e) {
                return Response::error($e->getMessage(), 409);
            } catch (ThemeChangeLockUnavailable) {
                // The host has no connection left for it: saved as it was before there was a lock, unless
                // visitors would lose a block. What that risks is a theme deleted in the same moment, and then
                // RENDER_THEME is served.
                $done = $store(false);
                $done = $done instanceof Response ? $done : $done();
                return $done instanceof ContentLoss && $done->asks
                    ? Response::error(ThemeChangeLockUnavailable::MESSAGE, 409)
                    : $done;
            }
        }
        return $done instanceof Response ? $done : $done();
    }

    /**
     * The choice to store; null when the save does not change it. The Appearance page sends the theme it
     * shows with every save, so that one is no choice: the stored one, or a RENDER_THEME that does not
     * work (one that works is stored). Neither keeps the other settings from being saved.
     */
    private function themeToStore(?string $sent): ?string
    {
        if ($sent === null) {
            return null;
        }
        $stored = $this->settings->storedValue('theme') ?? '';
        if ($sent === $stored) {
            return null;
        }
        $isShown = $stored === '' && $sent === $this->settings->theme();
        return $isShown && $this->themeValidator?->isValidTheme($sent) === false ? null : $sent;
    }

    /**
     * @param ?string $theme the choice to store: '' = clear it, null = leave it
     * @param bool $isLocked false = the host has no connection left for the lock on theme changes
     * @return Response|\Closure(): (Response|ContentLoss) a refusal, with nothing stored; or what is left to
     *         do without the lock: telling who listens once all is stored, or looking for what would be lost
     */
    private function store(
        UpdateGeneralSettingsData $input,
        ?string $theme,
        ?Request $request,
        ?ContentLoss $found = null,
        bool $isLocked = true,
    ): Response|\Closure {
        $errors = $this->validate($input, $theme);
        if ($errors !== []) {
            return Response::validation($errors);
        }
        $refusal = $theme === null ? null : $this->refusalOf($theme);
        if ($refusal !== null) {
            return Response::validation(['theme' => $refusal], $refusal);
        }
        $plan = null;
        if ($theme !== null && $this->themeBlocks !== null) {
            $old = $this->settings->themeOverride() ?? '';
            $before = $this->themeActivation?->inEffect($old) ?? $old;
            $after = $this->themeActivation?->inEffect($theme) ?? $theme;
            if (!$isLocked) {
                foreach (array_unique([$old, $before, $after]) as $name) {
                    if ($name !== '' && $this->themeBlocks->concerns($name)) {
                        return Response::error(ThemeBlocksOfChoice::UNSAFE, 409);
                    }
                }
            } else {
                $plan = $this->themeBlocks->plan($after, strcasecmp($before, $after) !== 0);
                $label = ($this->workspaces?->here() ?? '') === '' ? 'This site' : 'This workspace';
                $conflicts = $plan->conflicts($label);
                if ($conflicts !== []) {
                    return Response::error(
                        implode(' ', array_map(ThemeChoicePlan::explain(...), $conflicts)),
                        409,
                        ['conflicts' => $conflicts],
                    );
                }
            }
        }
        $lost = $theme === null ? [] : $this->blocksLost($theme);
        $user = ($request === null ? null : ActorHelper::uuidFromRequest($request)) ?? '';
        $isConfirmed = false;
        if ($lost !== [] && $found === null) {
            $about = $this->about($theme, $lost);
            $shown = $input->hide_blocks === null ? null : $this->contentLoss->find($input->hide_blocks, $user);
            $shown = $shown?->about === $about ? $shown : null;
            if ($shown?->complete !== true) {
                return fn (): ContentLoss
                    => ($shown === null ? null : $this->contentLoss->resume($shown->search, $user))
                        ?? $this->contentLoss->start($user, $about, ['' => $lost]);
            }
            if (!$isLocked && $shown->asks) {
                return Response::error(ThemeChangeLockUnavailable::MESSAGE, 409);
            }
            [$found, $isConfirmed] = [$shown, $isLocked];
        }

        $themeBefore = $this->settings->themeOverride();
        $accentBefore = $this->settings->themeAccent();
        $neutralBefore = $this->settings->themeNeutral();
        $designBefore = [
            $this->settings->themeRadius(),
            $this->settings->themeFont(),
            $this->settings->themeBackground(),
            $this->settings->themeFontTextFamily(),
            $this->settings->themeFontHeadingsFamily(),
            $this->settings->themeColorMode(),
        ];
        $identityBefore = $this->identity();
        $paletteBefore = $this->palette?->palette()->fingerprint();
        $searchBefore = $this->settings->searchEnabled();

        // The palette's keys and the default locale first, in one transaction that takes the palette
        // row (custom palette spec §4.3): a slot a running replacement replaces cannot be renamed or
        // re-coloured (409), a language that cannot be the default is refused (422), and either way
        // nothing of this save is written. Then the theme, which may be refused as well. Without the
        // other two the palette row is left alone: the theme may wait for content that is being
        // published, and whoever uses a brand colour would wait for the row meanwhile.
        $paletteKeys = array_filter([
            'theme_neutral_custom' => $input->theme_neutral_custom === null
                ? null
                : PaletteSettings::encodeNeutral($input->theme_neutral_custom),
            'theme_dark_base' => $input->theme_dark_base,
        ], static fn (?string $v): bool => $v !== null);
        if ($input->theme_brand_colors !== null) {
            $paletteKeys['theme_brand_colors'] = $input->theme_brand_colors; // resolved under the palette row
        }
        // Choosing Custom with no dark base: dark mode stays the family the site had (spec §2.2).
        $currentNeutral = $this->settings->themeNeutral();
        if (
            $input->theme_neutral === 'custom' && $currentNeutral !== 'custom' && $input->theme_dark_base === null
            && ($this->settings->stored('theme_dark_base') ?? '') === ''
        ) {
            $paletteKeys['theme_dark_base'] = $currentNeutral;
        }
        $locale = $input->default_locale !== null && $input->default_locale !== $this->settings->defaultLocale()
            ? $input->default_locale
            : null;
        $saved = null;
        $search = $lost === [] ? null : $found?->search;
        $write = fn () => $this->chooseTheme((string) $theme, $search, $isConfirmed, $user, $plan);
        $choose = match (true) {
            $theme === null => null,
            $this->liveContent === null => $write,
            $lost !== [] => fn () => $this->liveContent->whileNobodyWrites($write),
            default => fn () => $this->liveContent->whileWriting($write),
        };
        $theme === null || $this->step('found');
        $first = function () use ($paletteKeys, $locale, $choose, &$saved): void {
            // A retried attempt overwrites $saved, so it holds the committed one (plan ruling 13).
            if ($this->paletteMutations !== null) {
                $saved = $this->paletteMutations->save($paletteKeys, null);
            } else {
                $this->settings->save($paletteKeys);
            }
            if ($locale !== null) {
                $this->settings->save(['default_locale' => $locale]);
            }
            $choose === null || $choose();
        };
        try {
            $isFenced = $this->paletteFence !== null && ($paletteKeys !== [] || $locale !== null);
            $isFenced ? $this->paletteFence->within($first, seesOthers: $lost !== []) : $first();
            $plan?->result === null || $this->step('committed');
        } catch (BlocksChangedMeanwhile | ThemeChangeLockLost $e) {
            $this->settings->clearStoreCache();
            return Response::error($e->getMessage(), 409);
        } catch (LiveContentBusy) {
            $this->settings->clearStoreCache();
            return Response::error('Content is being published just now. Nothing was saved; try again.', 409);
        } catch (ContentWouldDisappear $refusal) {
            $this->settings->clearStoreCache();
            // What it found is stored now that the transaction has ended, and looked through without any lock.
            return $isLocked
                ? fn (): ContentLoss => $this->contentLoss->keep($refusal)
                : Response::error(ThemeChangeLockUnavailable::MESSAGE, 409);
        } catch (\Thallo\Core\Content\Palette\PaletteConflict $e) {
            $this->settings->clearStoreCache();
            return Response::error($e->getMessage(), 409, ['conflict' => $e->getMessage()]);
        } catch (\Thallo\Core\Content\Palette\BrandColorsRefused $e) {
            $this->settings->clearStoreCache(); // the transaction rolled the palette keys back
            return Response::validation(['theme_brand_colors' => $e->getMessage()]);
        } catch (\InvalidArgumentException $e) {
            $this->settings->clearStoreCache(); // the transaction rolled the palette keys back too
            return Response::validation(['default_locale' => $e->getMessage()]);
        }

        // Custom's assignments under the appearance lock, so the one-time upgrade never refills one
        // this save is writing (or has just cleared).
        // The page sends every key it shows, an unset family as '': that is no change, and storing it
        // would read to the upgrade as a deliberate clear. Only clearing a stored family clears it.
        $families = array_filter([
            'theme_font_text_family' => $input->theme_font_text_family,
            'theme_font_headings_family' => $input->theme_font_headings_family,
        ], fn (?string $v, string $key): bool => $v !== null
            && ($v !== '' || $this->settings->storedValue($key) !== null), ARRAY_FILTER_USE_BOTH);
        if ($families !== []) {
            $write = fn () => $this->settings->save($families);
            $this->appearanceLock !== null ? $this->appearanceLock->within($write) : $write();
        }

        $this->settings->save([
            // The one spelling the stylesheet writes (#ABC → #aabbcc); validated above.
            'theme_accent' => $input->theme_accent === null
                ? null
                : ThemeColors::normalizeSiteAccent($input->theme_accent),
            'theme_neutral' => $input->theme_neutral,
            'theme_radius' => $input->theme_radius,
            'theme_font' => $input->theme_font,
            'theme_background' => $input->theme_background,
            'theme_color_mode' => $this->colorModeToStore($input->theme_color_mode),
            'site_name' => $input->site_name,
            'site_preview_url' => $input->site_preview_url,
            'default_per_page' => $input->default_per_page,
            'max_per_page' => $input->max_per_page,
            'cache_ttl' => $input->cache_ttl,
            'scheduler_enabled' => $input->scheduler_enabled,
            'webhooks_enabled' => $input->webhooks_enabled,
            'search_enabled' => $input->search_enabled,
            'homepage_entry' => $input->homepage_entry,
            'site_logo' => $input->site_logo,
            'site_logo_dark' => $input->site_logo_dark,
            'site_favicon' => $input->site_favicon,
            'admin_url' => $input->admin_url,
            'listing_types' => $input->listing_types,
        ]);

        // ThemeChanged only when the STORED override actually changed (theme-
        // setting spec §5): the render pack purges its page cache on it.
        $newTheme = $theme !== null && $this->settings->themeOverride() !== $themeBefore
            ? $this->settings->theme()
            : null;

        // ThemeAppearanceChanged only when a STORED appearance value actually
        // changed (theme-color-config spec §7): the render pack purges its page
        // cache (page + error keys) on it.
        $designAfter = [
            $this->settings->themeRadius(),
            $this->settings->themeFont(),
            $this->settings->themeBackground(),
            $this->settings->themeFontTextFamily(),
            $this->settings->themeFontHeadingsFamily(),
            $this->settings->themeColorMode(),
        ];
        $isNewLook = ($input->theme_accent !== null && $this->settings->themeAccent() !== $accentBefore)
            || ($input->theme_neutral !== null && $this->settings->themeNeutral() !== $neutralBefore)
            || $designAfter !== $designBefore
            // What every page shows of the site but the cache key does not carry: without this a new
            // logo, favicon or name was served stale for up to render.cache_ttl. (Custom's families
            // are in the key already.)
            || $this->identity() !== $identityBefore
            // The palette (custom palette spec §5.3): its values and which brand slots are configured.
            || $this->palette?->palette()->fingerprint() !== $paletteBefore;

        return function () use ($input, $newTheme, $isNewLook, $searchBefore, $saved): Response {
            if ($newTheme !== null) {
                $this->events?->dispatch(new ThemeChanged($newTheme));
            }
            if ($isNewLook) {
                $this->events?->dispatch(new ThemeAppearanceChanged(
                    $this->settings->themeAccent(),
                    $this->settings->themeNeutral(),
                ));
            }

            // The search switch gates ROUTE REGISTRATION at boot (SearchServiceProvider only
            // registers /v1/search while the capability is on), and the compiled route cache is
            // keyed by route-file signatures — a capability flip changes no files, so the stale
            // cache would keep serving the old route set forever. Clear it when the effective
            // value actually changed; the next request boots with the new state.
            if ($input->search_enabled !== null && $this->settings->searchEnabled() !== $searchBefore) {
                (new RouteCache($this->context))->clear();
                RouteManifest::reset();
            }

            $settings = $this->settings->all();
            if ($saved?->brandColors !== null) {
                // What this save committed (plan ruling 13): another request may have changed the list since.
                $settings['theme_brand_colors'] = $saved->brandColors;
            }
            return Response::success(['settings' => $settings], 'General settings saved.');
        };
    }

    /** @return list<string> the block types that visitors would no longer get with this choice */
    private function blocksLost(string $theme): array
    {
        return $this->contentLoss === null || $this->liveContent === null
            ? []
            : $this->blockLoss?->onChoosing($theme) ?? [];
    }

    /**
     * In the transaction, which may run again: what would go is worked out again each time, and so is where it
     * is. Where nothing was lost before, others may still write, so only what takes the lock alone can say yes.
     *
     * @param ?string $search null = nothing was lost a moment ago
     */
    private function chooseTheme(
        string $theme,
        ?string $search,
        bool $isConfirmed,
        string $user,
        ?ThemeChoicePlan $plan,
    ): void {
        $lost = $this->blocksLost($theme);
        if ($lost !== []) {
            $about = $this->about($theme, $lost);
            // An id that no search has: it is refused, and looked for after this.
            $this->contentLoss->assertConfirmed($search ?? '', $isConfirmed, $user, $about, ['' => $lost]);
        }
        $this->step('looked');
        if ($plan?->result !== null) {
            $this->themeBlocks->write($plan);
            $this->step('written');
            $this->themeLock->assertHeld();
        }
        $this->settings->save(['theme' => $theme]);
        $this->step('stored');
    }

    /**
     * What is confirmed, so that it counts for nothing else.
     *
     * @param list<string> $lost
     */
    private function about(string $theme, array $lost): string
    {
        sort($lost);
        return json_encode(
            ['choose a theme', $this->workspaces?->here() ?? '', $theme, $lost],
            JSON_THROW_ON_ERROR,
        );
    }

    private function wouldDisappear(ContentLoss $loss, ?Request $request): Response
    {
        $shown = $request === null || $this->lossTitles === null
            ? $loss->withoutRows() // nobody says that they may be read
            : $this->lossTitles->for($loss, $request);
        return Response::error(
            $loss->complete
                // A page that was open over an update has no list to show, and no box to tick.
                ? 'This theme does not show some of the blocks on your site. Nothing was saved yet. Reload this page '
                    . 'if you do not see the list of them.'
                : 'Thallo is still looking for content that this theme would hide. Nothing was saved yet.',
            409,
            ['code' => 'CONTENT_WOULD_DISAPPEAR', 'loss' => $shown->toArray()],
        );
    }

    private function step(string $name): void
    {
        $this->step === null || ($this->step)($name);
    }

    /** Why the site cannot be served with this choice ('' = none), as the owner reads it; null when it can. */
    private function refusalOf(string $theme): ?string
    {
        $check = $this->themeActivation;
        $name = $check?->inEffect($theme) ?? $theme;
        if ($check?->inEffect($this->settings->themeOverride() ?? '') === $name) {
            return null; // the site is served with it already, whatever may be wrong
        }

        // Compile before activate (visual builder spec §2.4): the theme's compiled style artifact
        // is published before the theme is stored, so a theme that cannot compile never goes live.
        if ($theme !== '' && $this->styleCompiler !== null) {
            try {
                $this->styleCompiler->compile($theme);
            } catch (StyleCompileFailed $e) {
                return $e->getMessage();
            }
        }

        $problems = $check?->problems($theme) ?? [];
        if ($problems === []) {
            return null;
        }
        $more = count($problems) - self::NAMED_PROBLEMS;
        return "The theme \"{$name}\" does not work with changes saved for it in the Theme editor: "
            . implode('; ', array_slice($problems, 0, self::NAMED_PROBLEMS))
            . ($more > 0 ? "; and {$more} more" : '')
            . '. Correct or remove them there, then save again.';
    }

    /**
     * Cross-field validation against the effective (current + submitted) values.
     *
     * @param ?string $theme the choice to store; null = it stays as it is
     * @return array<string,string>
     */
    private function validate(UpdateGeneralSettingsData $input, ?string $theme): array
    {
        $errors = [];

        if ($input->default_per_page !== null && $input->default_per_page < 1) {
            $errors['default_per_page'] = 'Must be at least 1.';
        }
        if ($input->max_per_page !== null && ($input->max_per_page < 1 || $input->max_per_page > self::PER_PAGE_CAP)) {
            $errors['max_per_page'] = 'Must be between 1 and ' . self::PER_PAGE_CAP . '.';
        }
        if ($input->cache_ttl !== null && $input->cache_ttl < 0) {
            $errors['cache_ttl'] = 'Cannot be negative (0 disables caching).';
        }

        // max_per_page must stay ≥ default_per_page (check the effective values).
        $current = $this->settings->all();
        $effDefault = $input->default_per_page ?? (int) $current['default_per_page'];
        $effMax = $input->max_per_page ?? (int) $current['max_per_page'];
        if (!isset($errors['default_per_page'], $errors['max_per_page']) && $effMax < $effDefault) {
            $errors['max_per_page'] = 'Max per page must be greater than or equal to the default.';
        }

        // Homepage (homepage-setting spec §0): write-time validation, never a
        // runtime surprise — the uuid must resolve to PUBLISHED content of a
        // publicly delivered type RIGHT NOW. '' (clear) and null (unchanged)
        // skip the check.
        if (
            $input->homepage_entry !== null
            && $input->homepage_entry !== ''
            && ($this->resolver === null
                || ($this->resolver->resolveEntry($input->homepage_entry)['kind'] ?? null) !== 'content')
        ) {
            $reason = $this->homepageEligibility?->reasonNotEligible($input->homepage_entry);
            $errors['homepage_entry'] = 'must be a published entry of a publicly delivered content type'
                . ($reason !== null ? " — {$reason}" : '');
        }

        // Theme (theme-setting spec §1): write-time validation — you cannot
        // store a theme that doesn't exist or has a broken theme.json. '' (clear)
        // and null (unchanged) skip; validator unbound (render pack absent) skips
        // too — the value is inert without a renderer.
        if (
            $theme !== null
            && $theme !== ''
            && $this->themeValidator !== null
            && !$this->themeValidator->isValidTheme($theme)
        ) {
            $errors['theme'] = 'unknown theme';
        }

        // Theme appearance (theme-color-config spec §2): closed enums; null =
        // unchanged. An out-of-enum value can never be stored.
        // The accent is a family or the site's own brand colour as a hex; the neutral stays a
        // family — a whole grey scale cannot be derived from one colour.
        if ($input->theme_accent !== null && ThemeColors::normalizeSiteAccent($input->theme_accent) === null) {
            $errors['theme_accent'] = 'unknown accent color (a colour family, or a hex like #0a7c66)';
        }
        if (
            $input->theme_neutral !== null && $input->theme_neutral !== 'custom'
            && ThemeColors::normalizeNeutral($input->theme_neutral) === null
        ) {
            $errors['theme_neutral'] = 'unknown neutral color';
        }
        $errors += $this->palette?->validate($input) ?? [];
        // Design settings (website plan phase 1b): the same closed-enum discipline.
        if ($input->theme_radius !== null && ThemeDesign::normalizeRadius($input->theme_radius) === null) {
            $errors['theme_radius'] = 'unknown radius';
        }
        if ($input->theme_font !== null && ThemeDesign::normalizeFont($input->theme_font) === null) {
            $errors['theme_font'] = 'unknown typeface pairing';
        }
        // Custom's Text and Headings (block typeface spec §2.8): a built-in, or a family the library
        // holds now ('' clears). A removed or unknown family is refused at save; at render it falls
        // back by the Text/Headings rules.
        $snapshot = null;
        foreach (['theme_font_text_family', 'theme_font_headings_family'] as $key) {
            $id = $input->{$key};
            if ($id === null || $id === '') {
                continue;
            }
            $snapshot ??= $this->fonts?->snapshot();
            $known = \Thallo\Core\Content\Fonts\FontId::isValid($id)
                && in_array($snapshot?->resolution($id) ?? (\Thallo\Core\Content\Fonts\FontId::isReserved($id)
                    ? 'builtin' : 'missing'), ['builtin', 'uploaded'], true);
            if (!$known) {
                $errors[$key] = 'unknown typeface';
            }
        }
        if ($input->theme_background !== null && ThemeDesign::normalizeBackground($input->theme_background) === null) {
            $errors['theme_background'] = 'unknown page background';
        }
        if (
            $input->theme_color_mode !== null
            && !in_array($input->theme_color_mode, \Thallo\Contracts\Settings\ColorModeSetting::ALL, true)
        ) {
            $errors['theme_color_mode'] = 'unknown colour mode';
        }

        // A non-empty admin URL must be absolute http(s) — relative values
        // would resolve against the PUBLIC site in the preview bar.
        if (
            $input->admin_url !== null
            && $input->admin_url !== ''
            && preg_match('#\Ahttps?://#i', $input->admin_url) !== 1
        ) {
            $errors['admin_url'] = 'must be an absolute http(s) URL';
        }

        // Listing types must NAME REAL content types (typo protection); the
        // public/non-public state stays a render-time gate, not a write gate —
        // a listed non-public type is dormant until its flag flips.
        if ($input->listing_types !== null && $this->contentTypes !== null) {
            foreach ($input->listing_types as $slug) {
                if ($this->contentTypes->findBySlug((string) $slug) === null) {
                    $errors['listing_types'] = "unknown content type '{$slug}'";
                    break;
                }
            }
        }

        return $errors;
    }
}
