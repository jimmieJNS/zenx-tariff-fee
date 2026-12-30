<?php
return [
    'pluginVersion' => 'v1.0.4',
    'pluginName' => 'Tariff Fee',
    'pluginDescription' => 'Tariff / surcharge order-total module with a real rules manager: manufacturer, category (with subcategories) and product-name rules, percentage or flat-per-unit fees, exemption rules, effective-from/to dates, per-label checkout breakdown, per-order cap and per-line rounding. Fees apply only to matching product lines and never stack — the highest matching fee wins. Imports rules and settings from the old ot_extraorderfee Tariff Fee module and swaps into its place at checkout. Encapsulated, no core edits.',
    'pluginAuthor' => 'zenX',
    'pluginId' => 0,
    'zcVersions' => ['v200', 'v201', 'v210', 'v221', 'v222', 'v223'],
    'changelog' => 'v1.0.4 2026-12-30: direct-access guards on plugin PHP files (typing a plugin file URL now shows Illegal Access instead of a server error). v1.0.3 2026-12-23: Zen Cart 2.0.0-2.2.3 compatibility (PHP 8.0 or later; Zen Cart 2.2.x itself requires PHP 8.2+). Installer verified against the 2.0.x plugin API (executeUpgrade signature matches the 2.0.x parent class where applicable). No settings, data or feature changes. v1.0.2 2026-12-21: admin rules manager cleaned up into tabs (Rules / Add-Edit Rule / Test a Product / Help) with search, expand/collapse, sticky save and unsaved-changes warning; layout only, no rule, fee or setting changes. v1.0.1 2026-12-20: rules manager moved under Modules > Order Total > Tariff Fee (no separate Modules menu item; direct cmd=zenx_tariff_fee URL unchanged). v1.0.0 2026-12-20: initial release, reworked and renamed from the ot_extraorderfee multi-rule Tariff Fee module.',
    'github_repo' => '',
    'pluginGroups' => [],
    'removesOldVersions' => true,
];
