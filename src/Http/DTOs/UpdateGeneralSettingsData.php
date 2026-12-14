<?php

declare(strict_types=1);

namespace Thallo\Core\Http\DTOs;

use Glueful\Validation\Attributes\Rule;
use Glueful\Validation\Contracts\RequestData;

/**
 * Request body for `PUT /v1/admin/settings/general`
 * ({@see \Thallo\Core\Http\Controllers\GeneralSettingsController::update()}).
 *
 * Partial update — every field is optional; only non-null fields are written to `.env`. Hydrated +
 * format-validated by the router; cross-field rules (max ≥ default, clamping) stay in the controller.
 */
final class UpdateGeneralSettingsData implements RequestData
{
    public function __construct(
        #[Rule('string')]
        public readonly ?string $site_name = null,
        #[Rule('string')]
        public readonly ?string $site_preview_url = null,
        #[Rule('string')]
        public readonly ?string $default_locale = null,
        #[Rule('numeric')]
        public readonly ?int $default_per_page = null,
        #[Rule('numeric')]
        public readonly ?int $max_per_page = null,
        #[Rule('numeric')]
        public readonly ?int $cache_ttl = null,
        #[Rule('boolean')]
        public readonly ?bool $scheduler_enabled = null,
        #[Rule('boolean')]
        public readonly ?bool $webhooks_enabled = null,
        /** @var bool|null The `thallo.search` capability switch (public search API + reindexing). */
        #[Rule('boolean')]
        public readonly ?bool $search_enabled = null,
        /** Entry uuid rendered at `/`; EXPLICIT '' clears to the env fallback. */
        #[Rule('string')]
        public readonly ?string $homepage_entry = null,
        /** @var string|null Asset uuid of the site logo; '' clears (site name shows instead). */
        #[Rule('string')]
        public readonly ?string $site_logo = null,
        #[Rule('string')]
        public readonly ?string $site_logo_dark = null,
        #[Rule('string')]
        public readonly ?string $site_favicon = null,
        /** @var string|null Live theme name; '' clears to the env/config default. */
        #[Rule('string')]
        public readonly ?string $theme = null,
        /** @var string|null Accent: a colour family, or the brand colour as a hex; validated in the controller. */
        #[Rule('string')]
        public readonly ?string $theme_accent = null,
        /** @var string|null Neutral Tailwind family; enum-validated in the controller. */
        #[Rule('string')]
        public readonly ?string $theme_neutral = null,
        /** @var string|null Corner radius scale: sharp | soft | round; enum-validated in the controller. */
        #[Rule('string')]
        public readonly ?string $theme_radius = null,
        /** @var string|null Typeface pairing, or `custom`; enum-validated in the controller. */
        #[Rule('string')]
        public readonly ?string $theme_font = null,
        /** @var string|null Custom's Text family: a built-in or a current family's ID; '' clears (and stays). */
        #[Rule('string')]
        public readonly ?string $theme_font_text_family = null,
        /** @var string|null Custom's Headings family, the same way; '' clears (headings follow the text). */
        #[Rule('string')]
        public readonly ?string $theme_font_headings_family = null,
        /** @var string|null Page ground: plain | tinted; enum-validated in the controller. */
        #[Rule('string')]
        public readonly ?string $theme_background = null,
        /** @var string|null Colour mode: system | light | dark; enum-validated in the controller. */
        #[Rule('string')]
        public readonly ?string $theme_color_mode = null,
        /** @var string|null Custom neutral: JSON {bg,surface,surface_2,ink,muted,line} of hex; '' resets it. */
        #[Rule('string')]
        public readonly ?string $theme_neutral_custom = null,
        /** @var string|null Dark-mode base family under Custom; enum-validated in the controller. */
        #[Rule('string')]
        public readonly ?string $theme_dark_base = null,
        /**
         * @var string|null The brand colour list (custom palette spec §2.3): `{"base": <revision>,
         * "colors": [{"id"?, "name", "hex"}, …]}` in display order; a colour without an id is new;
         * `base` is the stored revision the list was edited from (a stale one is a 409). Removing one
         * is Clear's.
         */
        #[Rule('string')]
        public readonly ?string $theme_brand_colors = null,
        /** @var string|null Where the admin is, when hosted elsewhere; '' means this site's own, at /admin. */
        #[Rule('string')]
        public readonly ?string $admin_url = null,
        /**
         * @var list<string>|null Content types with public listings/archives;
         *      [] = explicitly none; null = unchanged.
         */
        #[\Glueful\Validation\Attributes\ArrayOf('string')]
        #[Rule('array')]
        public readonly ?array $listing_types = null,
        /** @var string|null Confirms what the theme hides: the `search` of the complete list in the last answer. */
        #[Rule('string')]
        public readonly ?string $hide_blocks = null,
    ) {
    }
}
