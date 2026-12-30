# Tariff Fee (zenX)

Order-total tariff/surcharge module for Zen Cart 2.0.0 through 2.2.3, encapsulated, no core edits.

Display title is **Tariff Fee**; internal IDs keep the zenX prefix
(`ot_zenx_tariff`, `MODULE_ORDER_TOTAL_ZENX_TARIFF_*`, `zenx_tariff_rules`,
admin page `zenx_tariff_fee`).

## What it does

- Rules manager under **Modules > Order Total > Tariff Fee**
  (**Open Tariff Fee Rules** button on the module screen; no separate
  Modules menu item): manufacturer rules, category
  rules (category + all subcategories), and product-name rules
  (optionally limited to one manufacturer).
- Each rule is a percentage of the matching line total, a flat amount per
  unit, or an exemption. Exemptions always win.
- Fees apply only to matching product lines, never the whole subtotal.
  If a product matches several rules, the highest fee wins — no stacking.
- Optional effective-from / effective-to dates per rule, per-label
  checkout breakdown lines, a per-order fee cap, and per-line rounding.
- Fee tester on the manager page (model or product ID, price, quantity),
  CSV export of rules, and one-click import of the old module's rules.

## Replacing the old Tariff Fee module

If the old multi-rule `ot_extraorderfee` module is present, the installer
imports its rules, inherits its status / sort order / tax class / zone,
and swaps `ot_zenx_tariff.php` into its place in the installed
order-total list, so checkout charges stay the same. After verifying,
remove the old `includes/modules/order_total/ot_extraorderfee.php` and its
language file so it leaves the Modules > Order Total list.

## Settings

Modules > Order Total > Tariff Fee: enable, sort order, tax class,
shipping zone, fee display (single line or per-label breakdown),
maximum fee per order, round fee per line. The **Open Tariff Fee
Rules** button on that screen (and in the module info box) opens the
rules manager; the direct admin URL `index.php?cmd=zenx_tariff_fee`
also works.

## Changelog

- v1.0.2 (2026-12-21): admin rules manager cleaned up into tabs
  (Rules / Add-Edit Rule / Test a Product / Help) with search,
  expand/collapse, sticky save and unsaved-changes warning.
  Layout only — no rule, fee or setting changes.
- v1.0.1 (2026-12-20): rules manager moved under Modules > Order
  Total > Tariff Fee; removed the separate Modules menu item.
- v1.0.0 (2026-12-20): initial release.

## Uninstall

Deregisters the admin page, removes the order-total settings and takes
the module out of the installed list. The `zenx_tariff_rules` table is
retained so tariff setup is never destroyed; purge manually with
`DROP TABLE zenx_tariff_rules;` if wanted.

GPL-2.0.

## Compatibility and changelog

- **v1.0.3 (2026-12-23):** Zen Cart **2.0.0 through 2.2.3**, PHP 8.0 or later (Zen Cart 2.2.x itself requires PHP 8.2+). Installer verified against the Zen Cart 2.0.0/2.0.1 plugin API. No settings, data or feature changes.


## v1.0.4 (2026-12-30)

- Direct-access guards: opening a plugin PHP file by its web address now shows "Illegal Access" instead of a server error.
