<?php
/**
 * zenX Tariff Fee — order total module.
 *
 * Charges manufacturer / category / product-name tariffs on the
 * matching order lines only (never the whole subtotal), using the
 * rules managed from Modules > Order Total > Tariff Fee. Highest matching fee
 * wins per product; exemption rules override; optional per-label
 * breakdown lines, per-order cap and per-line rounding.
 *
 * Replaces the old ot_extraorderfee multi-rule module: the installer
 * imports its rules, status, sort order, tax class and zone, and
 * swaps this module into its place in the installed list.
 *
 * @license GNU Public License V2.0
 */
declare(strict_types=1);
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }


class ot_zenx_tariff extends base
{
    public string $code = 'ot_zenx_tariff';
    public string $title;
    public string $description;
    public int|null $sort_order;
    public bool $enabled = false;
    public array $output = [];
    protected $_check;

    public function __construct()
    {
        $this->title = defined('MODULE_ORDER_TOTAL_ZENX_TARIFF_TITLE')
            ? MODULE_ORDER_TOTAL_ZENX_TARIFF_TITLE : 'Tariff Fee';
        $this->description = defined('MODULE_ORDER_TOTAL_ZENX_TARIFF_DESCRIPTION')
            ? MODULE_ORDER_TOTAL_ZENX_TARIFF_DESCRIPTION
            : 'Manufacturer/category/name tariff fees. Manage the rules from Modules &gt; Order Total &gt; Tariff Fee.';
        if (defined('IS_ADMIN_FLAG') && IS_ADMIN_FLAG === true) {
            // The rules manager lives under Order Total, not as its own
            // Modules menu item: link to it from the module info box.
            $this->description .= '<br><br><a href="index.php?cmd=zenx_tariff_fee"'
                . ' class="btn btn-primary" role="button">Open Tariff Fee Rules</a>';
        }
        $sort = defined('MODULE_ORDER_TOTAL_ZENX_TARIFF_SORT_ORDER')
            ? MODULE_ORDER_TOTAL_ZENX_TARIFF_SORT_ORDER : null;
        $this->sort_order = ($sort === null) ? null : (int)$sort;
        $this->enabled = $this->sort_order !== null
            && defined('MODULE_ORDER_TOTAL_ZENX_TARIFF_STATUS')
            && MODULE_ORDER_TOTAL_ZENX_TARIFF_STATUS === 'true';
    }

    public function process(): void
    {
        global $order, $currencies;
        if (!$this->enabled || !isset($order) || empty($order->products)) {
            return;
        }
        if (!$this->isZoneAllowed(is_array($order->delivery ?? null) ? $order->delivery : [])) {
            return;
        }
        if (!class_exists('ZenxTariffFeeManager')) {
            $manager = dirname(__DIR__, 2) . '/classes/ZenxTariffFeeManager.php';
            if (is_file($manager)) {
                require_once $manager;
            }
        }
        if (!class_exists('ZenxTariffFeeManager')) {
            return;
        }

        $result = ZenxTariffFeeManager::calculate($order->products);
        $fee = (float)$result['total'];
        if ($fee <= 0) {
            return;
        }

        $taxClassId = defined('MODULE_ORDER_TOTAL_ZENX_TARIFF_TAX_CLASS')
            ? (int)MODULE_ORDER_TOTAL_ZENX_TARIFF_TAX_CLASS : 0;
        $taxAddress = zen_get_tax_locations();
        $taxRate = zen_get_tax_rate(
            $taxClassId,
            $taxAddress['country_id'] ?? null,
            $taxAddress['zone_id'] ?? null
        );
        $taxAmount = zen_calculate_tax($fee, $taxRate);
        if ($taxAmount != 0) {
            $taxDescription = zen_get_tax_description(
                $taxClassId,
                $taxAddress['country_id'] ?? null,
                $taxAddress['zone_id'] ?? null
            );
            $order->info['tax'] += $taxAmount;
            if ((string)$taxDescription !== '') {
                $order->info['tax_groups'][$taxDescription] =
                    ($order->info['tax_groups'][$taxDescription] ?? 0) + $taxAmount;
            }
        }
        $order->info['total'] += $fee + $taxAmount;

        $breakdown = defined('MODULE_ORDER_TOTAL_ZENX_TARIFF_BREAKDOWN')
            && MODULE_ORDER_TOTAL_ZENX_TARIFF_BREAKDOWN === 'label'
            && count($result['by_label']) > 1;
        $lines = $breakdown ? $result['by_label'] : [$this->title => $fee];
        foreach ($lines as $label => $amount) {
            // Tax follows the fee proportionally on breakdown lines.
            $lineTax = $fee > 0 ? $taxAmount * ($amount / $fee) : 0.0;
            $display = (defined('DISPLAY_PRICE_WITH_TAX') && DISPLAY_PRICE_WITH_TAX === 'true')
                ? $amount + $lineTax : $amount;
            $this->output[] = [
                'title' => $label . ':',
                'text' => $currencies->format(
                    $display, true,
                    $order->info['currency'] ?? DEFAULT_CURRENCY,
                    $order->info['currency_value'] ?? 1.0
                ),
                'value' => $display,
            ];
        }
    }

    private function isZoneAllowed(array $deliveryAddress): bool
    {
        global $db;
        $zoneId = defined('MODULE_ORDER_TOTAL_ZENX_TARIFF_ZONE')
            ? (int)MODULE_ORDER_TOTAL_ZENX_TARIFF_ZONE : 0;
        if ($zoneId === 0) {
            return true;
        }
        $countryId = (int)($deliveryAddress['country']['id'] ?? 0);
        $deliveryZoneId = (int)($deliveryAddress['zone_id'] ?? 0);
        $sql = "SELECT zone_id FROM " . TABLE_ZONES_TO_GEO_ZONES
            . " WHERE geo_zone_id = :zoneId AND zone_country_id = :countryId ORDER BY zone_id";
        $sql = $db->bindVars($sql, ':zoneId', $zoneId, 'integer');
        $sql = $db->bindVars($sql, ':countryId', $countryId, 'integer');
        $result = $db->Execute($sql);
        while (!$result->EOF) {
            $zone = (int)$result->fields['zone_id'];
            if ($zone === 0 || $zone === $deliveryZoneId) {
                return true;
            }
            $result->MoveNext();
        }
        return false;
    }

    public function check(): int
    {
        global $db;
        if (!isset($this->_check)) {
            $result = $db->Execute(
                "SELECT configuration_value FROM " . TABLE_CONFIGURATION
                . " WHERE configuration_key = 'MODULE_ORDER_TOTAL_ZENX_TARIFF_STATUS'"
            );
            $this->_check = $result->RecordCount();
        }
        return (int)$this->_check;
    }

    public function keys(): array
    {
        return [
            'MODULE_ORDER_TOTAL_ZENX_TARIFF_STATUS',
            'MODULE_ORDER_TOTAL_ZENX_TARIFF_SORT_ORDER',
            'MODULE_ORDER_TOTAL_ZENX_TARIFF_TAX_CLASS',
            'MODULE_ORDER_TOTAL_ZENX_TARIFF_ZONE',
            'MODULE_ORDER_TOTAL_ZENX_TARIFF_BREAKDOWN',
            'MODULE_ORDER_TOTAL_ZENX_TARIFF_MAX_FEE',
            'MODULE_ORDER_TOTAL_ZENX_TARIFF_ROUND_PER_LINE',
        ];
    }

    public function install(): void
    {
        global $db;
        // Inherit the old ot_extraorderfee setup when it exists.
        $legacy = [];
        $result = $db->Execute(
            "SELECT configuration_key, configuration_value FROM " . TABLE_CONFIGURATION
            . " WHERE configuration_key IN ("
            . "'MODULE_ORDER_TOTAL_EXTRAORDERFEE_STATUS',"
            . "'MODULE_ORDER_TOTAL_EXTRAORDERFEE_SORT_ORDER',"
            . "'MODULE_ORDER_TOTAL_EXTRAORDERFEE_TAX_CLASS',"
            . "'MODULE_ORDER_TOTAL_EXTRAORDERFEE_ZONE')"
        );
        while (!$result->EOF) {
            $legacy[$result->fields['configuration_key']] = $result->fields['configuration_value'];
            $result->MoveNext();
        }
        $status = ($legacy['MODULE_ORDER_TOTAL_EXTRAORDERFEE_STATUS'] ?? 'true') === 'true' ? 'true' : 'false';
        $sort = (int)($legacy['MODULE_ORDER_TOTAL_EXTRAORDERFEE_SORT_ORDER'] ?? 450);
        $taxClass = (int)($legacy['MODULE_ORDER_TOTAL_EXTRAORDERFEE_TAX_CLASS'] ?? 0);
        $zone = (int)($legacy['MODULE_ORDER_TOTAL_EXTRAORDERFEE_ZONE'] ?? 0);
        $bool = "zen_cfg_select_option(array('true', 'false'), ";
        $rows = [
            ['Enable Tariff Fee', 'MODULE_ORDER_TOTAL_ZENX_TARIFF_STATUS', $status,
             'Charge tariff fees from the tariff rules? Rules are managed from Modules &gt; Order Total &gt; Tariff Fee.<br><a href="index.php?cmd=zenx_tariff_fee" class="btn btn-primary" role="button" style="margin-top:6px">Open Tariff Fee Rules</a>', 1, $bool, null],
            ['Sort Order', 'MODULE_ORDER_TOTAL_ZENX_TARIFF_SORT_ORDER', (string)$sort,
             'Sort order of display. Lowest is displayed first.', 2, null, null],
            ['Tax Class', 'MODULE_ORDER_TOTAL_ZENX_TARIFF_TAX_CLASS', (string)$taxClass,
             'Use the following tax class on the tariff fee.', 3,
             'zen_cfg_pull_down_tax_classes(', 'zen_get_tax_class_title'],
            ['Shipping Zone', 'MODULE_ORDER_TOTAL_ZENX_TARIFF_ZONE', (string)$zone,
             'If a zone is chosen, only enable this tariff fee for that zone.', 4,
             'zen_cfg_pull_down_zone_classes(', 'zen_get_zone_class_title'],
            ['Fee Display', 'MODULE_ORDER_TOTAL_ZENX_TARIFF_BREAKDOWN', 'single',
             'Single Tariff Fee line, or one line per rule label when several tariffs apply.', 5,
             "zen_cfg_select_option(array('single', 'label'), ", null],
            ['Maximum Fee Per Order', 'MODULE_ORDER_TOTAL_ZENX_TARIFF_MAX_FEE', '0',
             'Cap the total tariff fee per order. 0 = no cap.', 6, null, null],
            ['Round Fee Per Line', 'MODULE_ORDER_TOTAL_ZENX_TARIFF_ROUND_PER_LINE', 'true',
             'Round each product line fee to cents before totalling.', 7, $bool, null],
        ];
        foreach ($rows as [$title, $key, $value, $desc, $order, $setFn, $useFn]) {
            $db->Execute(
                "INSERT INTO " . TABLE_CONFIGURATION
                . " (configuration_title, configuration_key, configuration_value,"
                . " configuration_description, configuration_group_id, sort_order,"
                . " use_function, set_function, date_added) VALUES ('"
                . zen_db_input($title) . "', '" . $key . "', '" . zen_db_input($value)
                . "', '" . zen_db_input($desc) . "', '6', '" . (int)$order . "', "
                . ($useFn ? "'" . $useFn . "'" : 'NULL') . ", "
                . ($setFn ? "'" . zen_db_input($setFn) . "'" : 'NULL') . ", now())"
            );
        }
    }

    public function remove(): void
    {
        global $db;
        $db->Execute(
            "DELETE FROM " . TABLE_CONFIGURATION
            . " WHERE configuration_key LIKE 'MODULE\\_ORDER\\_TOTAL\\_ZENX\\_TARIFF\\_%'"
        );
    }
}
