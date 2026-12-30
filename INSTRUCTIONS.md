# Tariff Fee — instructions

1. Install via Plugin Manager (upload the zip, then install
   **Tariff Fee**). If the old `ot_extraorderfee` Tariff Fee module was
   in use, its rules and settings are imported automatically and the
   new module takes its place at checkout.
2. Manage rules from **Modules > Order Total > Tariff Fee** — click
   the **Open Tariff Fee Rules** button on the module screen:
   - **Manufacturer** rule: pick the manufacturer, set the percent
     (and/or a flat amount per unit), give it a checkout label.
   - **Category** rule: pick the category; subcategories are included.
   - **Name** rule: type a word that appears in product names
     (e.g. `Porcelain`); optionally limit it to one manufacturer.
   - Tick **Exempt** for a rule that removes the tariff from matching
     products. Exemptions beat fee rules.
   - Effective dates are optional; blank means always on.
   The manager page is tabbed (Rules / Add Rule / Test a Product /
   Help) with a search box and Expand all at the top.
3. Use **Test a product** on the same page to check the fee for any
   model before customers see it.
4. Module-wide settings (enable, sort order, tax class, zone, single
   vs per-label display, per-order cap, per-line rounding) are in
   **Modules > Order Total > Tariff Fee**.
5. Once verified, delete the old
   `includes/modules/order_total/ot_extraorderfee.php` file and its
   language file.

Notes: a product matching several rules pays only the highest fee.
The fee is calculated on the matching lines' totals (final price ×
quantity), so discounts on those lines lower the fee.

## Compatibility and changelog

- **v1.0.3 (2026-12-23):** Zen Cart **2.0.0 through 2.2.3**, PHP 8.0 or later (Zen Cart 2.2.x itself requires PHP 8.2+). Installer verified against the Zen Cart 2.0.0/2.0.1 plugin API. No settings, data or feature changes.


## v1.0.4 (2026-12-30)

- Direct-access guards: opening a plugin PHP file by its web address now shows "Illegal Access" instead of a server error.
