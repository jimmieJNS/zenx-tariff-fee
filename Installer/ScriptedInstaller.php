<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
use Zencart\PluginSupport\ScriptedInstaller as ScriptedInstallBase;

/**
 * zenX Tariff Fee installer (v1.0.1).
 * Creates the rules table, registers the rules-manager admin page
 * (hidden from the Modules menu since v1.0.1 — it is reached from
 * Modules > Order Total > Tariff Fee; the direct cmd=zenx_tariff_fee
 * URL and profile access are unchanged), and —
 * when the old ot_extraorderfee Tariff Fee module is present — imports
 * its rules, inherits its status/sort/tax/zone, and swaps
 * ot_zenx_tariff.php into its place in the installed order-total list
 * so checkout keeps charging exactly the same tariffs.
 * Uninstall deregisters the page and removes the order-total settings;
 * the rules table is retained so tariff setup is never destroyed.
 */
class ScriptedInstaller extends ScriptedInstallBase
{
    private function createTables(): void
    {
        global $db;
        $p = defined('DB_PREFIX') ? DB_PREFIX : '';
        $db->Execute("CREATE TABLE IF NOT EXISTS " . $p . "zenx_tariff_rules (
            rule_id int(11) NOT NULL AUTO_INCREMENT,
            rule_type varchar(20) NOT NULL DEFAULT 'manufacturer',
            manufacturers_id int(11) NOT NULL DEFAULT 0,
            categories_id int(11) NOT NULL DEFAULT 0,
            name_contains varchar(255) NOT NULL DEFAULT '',
            label varchar(255) NOT NULL DEFAULT '',
            rate_percent decimal(8,3) NOT NULL DEFAULT 0,
            flat_per_unit decimal(12,2) NOT NULL DEFAULT 0,
            is_exempt tinyint(1) NOT NULL DEFAULT 0,
            status tinyint(1) NOT NULL DEFAULT 1,
            sort_order int(11) NOT NULL DEFAULT 0,
            effective_from date DEFAULT NULL,
            effective_to date DEFAULT NULL,
            date_added datetime DEFAULT NULL,
            PRIMARY KEY (rule_id),
            KEY idx_status (status, sort_order),
            KEY idx_manu (manufacturers_id),
            KEY idx_cat (categories_id)
        ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
    }

    private function registerAdminPage(): void
    {
        global $db;
        $p = defined('DB_PREFIX') ? DB_PREFIX : '';
        if (function_exists('zen_register_admin_page') && function_exists('zen_page_key_exists')) {
            if (!zen_page_key_exists('zenxTariffFee')) {
                zen_register_admin_page('zenxTariffFee', 'BOX_ZENX_TARIFF_FEE',
                    'FILENAME_ZENX_TARIFF_FEE', '', 'modules', 'N', 38);
            }
        } else {
            $db->Execute("INSERT IGNORE INTO " . $p . "admin_pages"
                . " (page_key, language_key, main_page, page_params, menu_key, display_on_menu, sort_order)"
                . " VALUES ('zenxTariffFee','BOX_ZENX_TARIFF_FEE','FILENAME_ZENX_TARIFF_FEE','','modules','N',38)");
        }
        $db->Execute("INSERT IGNORE INTO " . $p . "admin_pages_to_profiles (profile_id, page_key) VALUES (1, 'zenxTariffFee')");
        $db->Execute("INSERT IGNORE INTO " . $p . "admin_pages_to_profiles (profile_id, page_key) VALUES (2, 'zenxTariffFee')");
        // v1.0.1: no separate Modules menu item. The page stays registered
        // (menu_key 'modules', profiles above) so access control and the
        // direct cmd=zenx_tariff_fee URL keep working; display_on_menu
        // only controls the flyout. Reached via Order Total > Tariff Fee.
        $db->Execute("UPDATE " . $p . "admin_pages SET display_on_menu = 'N'"
            . " WHERE page_key = 'zenxTariffFee'");
    }

    /** Point the Order Total edit screen at the rules manager (v1.0.1). */
    private function updateStatusDescription(): void
    {
        global $db;
        $p = defined('DB_PREFIX') ? DB_PREFIX : '';
        $config = defined('TABLE_CONFIGURATION') ? TABLE_CONFIGURATION : $p . 'configuration';
        $db->Execute("UPDATE " . $config
            . " SET configuration_description = 'Charge tariff fees from the tariff rules? Rules are managed from Modules &gt; Order Total &gt; Tariff Fee.<br><a href=\"index.php?cmd=zenx_tariff_fee\" class=\"btn btn-primary\" role=\"button\" style=\"margin-top:6px\">Open Tariff Fee Rules</a>'"
            . " WHERE configuration_key = 'MODULE_ORDER_TOTAL_ZENX_TARIFF_STATUS'"
            . " AND configuration_description NOT LIKE '%cmd=zenx_tariff_fee%'");
    }

    /** Import old ot_extraorderfee rules + settings, swap installed list. */
    private function migrateLegacy(): void
    {
        global $db;
        $p = defined('DB_PREFIX') ? DB_PREFIX : '';
        $config = defined('TABLE_CONFIGURATION') ? TABLE_CONFIGURATION : $p . 'configuration';

        // Rules: only into an empty table, so re-installs never duplicate.
        $count = $db->Execute("SELECT COUNT(*) AS c FROM " . $p . "zenx_tariff_rules");
        if ((int)$count->fields['c'] === 0) {
            $legacy = $db->Execute("SELECT configuration_value FROM " . $config
                . " WHERE configuration_key = 'MODULE_ORDER_TOTAL_EXTRAORDERFEE_RULES'");
            if (!$legacy->EOF && trim((string)$legacy->fields['configuration_value']) !== '') {
                $manager = dirname(__DIR__) . '/catalog/includes/classes/ZenxTariffFeeManager.php';
                if (is_file($manager)) {
                    require_once $manager;
                    if (class_exists('ZenxTariffFeeManager')) {
                        ZenxTariffFeeManager::importLegacyRules(
                            (string)$legacy->fields['configuration_value']
                        );
                    }
                }
            }
        }

        // Order-total settings (inherits legacy status/sort/tax/zone).
        $exists = $db->Execute("SELECT configuration_key FROM " . $config
            . " WHERE configuration_key = 'MODULE_ORDER_TOTAL_ZENX_TARIFF_STATUS'");
        if ($exists->EOF) {
            require_once dirname(__DIR__)
                . '/catalog/includes/modules/order_total/ot_zenx_tariff.php';
            $module = new ot_zenx_tariff();
            $module->install();
        }

        // Installed list: replace the old module in place (same position),
        // or insert before ot_total.php when there was no old module.
        $row = $db->Execute("SELECT configuration_value FROM " . $config
            . " WHERE configuration_key = 'MODULE_ORDER_TOTAL_INSTALLED'");
        if (!$row->EOF) {
            $installed = array_filter(array_map('trim',
                explode(';', (string)$row->fields['configuration_value'])));
            if (!in_array('ot_zenx_tariff.php', $installed, true)) {
                $pos = array_search('ot_extraorderfee.php', $installed, true);
                if ($pos !== false) {
                    $installed[$pos] = 'ot_zenx_tariff.php';
                } else {
                    $totalPos = array_search('ot_total.php', $installed, true);
                    if ($totalPos === false) {
                        $installed[] = 'ot_zenx_tariff.php';
                    } else {
                        array_splice($installed, $totalPos, 0, ['ot_zenx_tariff.php']);
                    }
                }
                $db->Execute("UPDATE " . $config
                    . " SET configuration_value = '" . zen_db_input(implode(';', $installed)) . "'"
                    . " WHERE configuration_key = 'MODULE_ORDER_TOTAL_INSTALLED'");
            } elseif (in_array('ot_extraorderfee.php', $installed, true)) {
                $installed = array_values(array_diff($installed, ['ot_extraorderfee.php']));
                $db->Execute("UPDATE " . $config
                    . " SET configuration_value = '" . zen_db_input(implode(';', $installed)) . "'"
                    . " WHERE configuration_key = 'MODULE_ORDER_TOTAL_INSTALLED'");
            }
        }
    }

    protected function executeInstall()
    {
        $this->createTables();
        $this->registerAdminPage();
        $this->migrateLegacy();
        $this->updateStatusDescription();
        parent::executeInstall();
    }
    protected function executeUpgrade($oldVersion = null)
    {
        $this->createTables();
        $this->registerAdminPage();
        $this->migrateLegacy();
        $this->updateStatusDescription();
        parent::executeUpgrade($oldVersion);
    }
    protected function executeUninstall()
    {
        global $db;
        $p = defined('DB_PREFIX') ? DB_PREFIX : '';
        if (function_exists('zen_deregister_admin_pages')) {
            zen_deregister_admin_pages(['zenxTariffFee']);
        } else {
            $db->Execute("DELETE FROM " . $p . "admin_pages WHERE page_key = 'zenxTariffFee'");
        }
        $db->Execute("DELETE FROM " . $p . "admin_pages_to_profiles WHERE page_key = 'zenxTariffFee'");
        $config = defined('TABLE_CONFIGURATION') ? TABLE_CONFIGURATION : $p . 'configuration';
        $db->Execute("DELETE FROM " . $config
            . " WHERE configuration_key LIKE 'MODULE\\_ORDER\\_TOTAL\\_ZENX\\_TARIFF\\_%'");
        $row = $db->Execute("SELECT configuration_value FROM " . $config
            . " WHERE configuration_key = 'MODULE_ORDER_TOTAL_INSTALLED'");
        if (!$row->EOF) {
            $installed = array_values(array_diff(
                array_filter(array_map('trim', explode(';', (string)$row->fields['configuration_value']))),
                ['ot_zenx_tariff.php']
            ));
            $db->Execute("UPDATE " . $config
                . " SET configuration_value = '" . zen_db_input(implode(';', $installed)) . "'"
                . " WHERE configuration_key = 'MODULE_ORDER_TOTAL_INSTALLED'");
        }
        // Rules table retained intentionally; see README purge SQL.
        parent::executeUninstall();
    }
}
