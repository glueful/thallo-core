<?php

declare(strict_types=1);

namespace Thallo\Core\Settings;

use Thallo\Contracts\Settings\RefreshableThemeSettingProvider;

/**
 * ThemeSettingProvider over the settings engine (theme-setting spec §2).
 * RAW-ROW contract: delegates to GeneralSettings::themeOverride() — never the
 * resolved effective value, so the render pack's ladder (override → env →
 * default) sees exactly what is stored and nothing more.
 */
final class EngineThemeSettingProvider implements RefreshableThemeSettingProvider
{
    public function __construct(
        private readonly GeneralSettings $settings,
        private readonly SettingsStore $store,
    ) {
    }

    public function themeOverride(): ?string
    {
        return $this->settings->themeOverride();
    }

    public function refresh(): void
    {
        $this->store->clearCache();
    }
}
