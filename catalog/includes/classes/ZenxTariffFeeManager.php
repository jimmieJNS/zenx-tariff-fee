<?php
/**
 * zenX Tariff Fee — rules engine.
 *
 * Replaces the old multi-rule ot_extraorderfee ("Tariff Fee") hack, where
 * rules were typed into one configuration textarea. Rules now live in
 * their own table and are managed in Modules > zenX Tariff Fee:
 *
 *   - manufacturer rule : every product of one manufacturer
 *   - category rule     : a category and all its subcategories
 *   - name rule         : product name contains a word/phrase,
 *                         optionally only for one manufacturer
 *
 * Each rule is a percentage of the matching line total, a flat amount
 * per unit, or an exemption. If a product matches several rules the
 * single highest fee wins — rates never stack on the same product.
 * An exemption rule always wins over a fee rule. Rules can carry
 * effective-from / effective-to dates so a tariff can be scheduled
 * ahead and expire on its own.
 *
 * Original code. GPL-2.0.
 */
declare(strict_types=1);
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }


class ZenxTariffFeeManager
{
    public static function dbPrefix(): string
    {
        return defined('DB_PREFIX') ? DB_PREFIX : '';
    }

    public static function rulesTable(): string
    {
        return defined('TABLE_ZENX_TARIFF_RULES')
            ? TABLE_ZENX_TARIFF_RULES
            : self::dbPrefix() . 'zenx_tariff_rules';
    }

    public static function e($value): string
    {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }

    /** Active rules whose effective window includes today. */
    public static function activeRules(): array
    {
        global $db;
        $rules = [];
        if (!isset($db) || !is_object($db)) {
            return $rules;
        }
        $today = date('Y-m-d');
        $result = $db->Execute(
            "SELECT * FROM " . self::rulesTable()
            . " WHERE status = 1"
            . " AND (effective_from IS NULL OR effective_from <= '" . $today . "')"
            . " AND (effective_to IS NULL OR effective_to >= '" . $today . "')"
            . " ORDER BY sort_order, rule_id"
        );
        while (!$result->EOF) {
            $rules[] = self::normalizeRule($result->fields);
            $result->MoveNext();
        }
        return $rules;
    }

    public static function allRules(): array
    {
        global $db;
        $rules = [];
        $result = $db->Execute(
            "SELECT * FROM " . self::rulesTable() . " ORDER BY sort_order, rule_id"
        );
        while (!$result->EOF) {
            $rules[] = self::normalizeRule($result->fields);
            $result->MoveNext();
        }
        return $rules;
    }

    public static function normalizeRule(array $row): array
    {
        return [
            'rule_id' => (int)($row['rule_id'] ?? 0),
            'rule_type' => in_array($row['rule_type'] ?? '', ['manufacturer', 'category', 'name'], true)
                ? $row['rule_type'] : 'manufacturer',
            'manufacturers_id' => (int)($row['manufacturers_id'] ?? 0),
            'categories_id' => (int)($row['categories_id'] ?? 0),
            'name_contains' => (string)($row['name_contains'] ?? ''),
            'label' => (string)($row['label'] ?? ''),
            'rate_percent' => (float)($row['rate_percent'] ?? 0),
            'flat_per_unit' => (float)($row['flat_per_unit'] ?? 0),
            'is_exempt' => !empty($row['is_exempt']),
            'status' => !isset($row['status']) || !empty($row['status']),
            'sort_order' => (int)($row['sort_order'] ?? 0),
            'effective_from' => $row['effective_from'] ?? null,
            'effective_to' => $row['effective_to'] ?? null,
        ];
    }

    /**
     * Fee for a set of order lines.
     *
     * @param array $lines each: ['id' => products_id (attribute suffix ok),
     *                            'final_price' => float, 'qty' => int]
     * @return array{total: float, by_label: array<string,float>,
     *               lines: array<int,array>} per-line detail keyed by line index
     */
    public static function calculate(array $lines, ?array $rules = null): array
    {
        $out = ['total' => 0.0, 'by_label' => [], 'lines' => []];
        $rules = $rules ?? self::activeRules();
        if (empty($rules) || empty($lines)) {
            return $out;
        }

        $productIds = [];
        foreach ($lines as $line) {
            $pid = (int)zen_get_prid((string)($line['id'] ?? 0));
            if ($pid > 0) {
                $productIds[$pid] = true;
            }
        }
        if (empty($productIds)) {
            return $out;
        }
        $facts = self::productFacts(array_keys($productIds), $rules);
        $roundPerLine = !defined('MODULE_ORDER_TOTAL_ZENX_TARIFF_ROUND_PER_LINE')
            || MODULE_ORDER_TOTAL_ZENX_TARIFF_ROUND_PER_LINE === 'true';

        foreach ($lines as $index => $line) {
            $pid = (int)zen_get_prid((string)($line['id'] ?? 0));
            $qty = max(0, (int)($line['qty'] ?? 0));
            $lineTotal = (float)($line['final_price'] ?? 0) * $qty;
            $detail = [
                'products_id' => $pid, 'qty' => $qty, 'line_total' => $lineTotal,
                'fee' => 0.0, 'rule' => null, 'exempt' => false,
            ];
            if ($pid <= 0 || $qty <= 0 || !isset($facts[$pid])) {
                $out['lines'][$index] = $detail;
                continue;
            }
            $fact = $facts[$pid];
            $bestFee = 0.0;
            $bestRule = null;
            foreach ($rules as $rule) {
                if (!self::ruleMatches($rule, $fact)) {
                    continue;
                }
                if ($rule['is_exempt']) {
                    $detail['exempt'] = true;
                    $detail['rule'] = $rule;
                    $bestFee = 0.0;
                    $bestRule = null;
                    break;
                }
                $fee = max(
                    $lineTotal * ($rule['rate_percent'] / 100),
                    $rule['flat_per_unit'] * $qty
                );
                if ($fee > $bestFee) {
                    $bestFee = $fee;
                    $bestRule = $rule;
                }
            }
            if (!$detail['exempt'] && $bestRule !== null && $bestFee > 0) {
                $detail['fee'] = $roundPerLine ? round($bestFee, 2) : $bestFee;
                $detail['rule'] = $bestRule;
                $label = $bestRule['label'] !== '' ? $bestRule['label'] : 'Tariff Fee';
                $out['by_label'][$label] = ($out['by_label'][$label] ?? 0.0) + $detail['fee'];
                $out['total'] += $detail['fee'];
            }
            $out['lines'][$index] = $detail;
        }

        $maxFee = defined('MODULE_ORDER_TOTAL_ZENX_TARIFF_MAX_FEE')
            ? (float)MODULE_ORDER_TOTAL_ZENX_TARIFF_MAX_FEE : 0.0;
        if ($maxFee > 0 && $out['total'] > $maxFee) {
            $scale = $maxFee / $out['total'];
            foreach ($out['by_label'] as $label => $amount) {
                $out['by_label'][$label] = round($amount * $scale, 2);
            }
            $out['total'] = $maxFee;
        }
        $out['total'] = round($out['total'], 2);
        return $out;
    }

    private static function ruleMatches(array $rule, array $fact): bool
    {
        switch ($rule['rule_type']) {
            case 'manufacturer':
                return $rule['manufacturers_id'] > 0
                    && $fact['manufacturers_id'] === $rule['manufacturers_id'];
            case 'category':
                return $rule['categories_id'] > 0
                    && isset($fact['categories'][$rule['categories_id']]);
            case 'name':
                if ($rule['name_contains'] === '' || $fact['name'] === '') {
                    return false;
                }
                if ($rule['manufacturers_id'] > 0
                    && $fact['manufacturers_id'] !== $rule['manufacturers_id']) {
                    return false;
                }
                return stripos($fact['name'], $rule['name_contains']) !== false;
        }
        return false;
    }

    /** Manufacturer, name and category-ancestor facts, one query each. */
    private static function productFacts(array $productIds, array $rules): array
    {
        global $db;
        $idList = implode(',', array_map('intval', $productIds));
        $facts = [];
        $result = $db->Execute(
            "SELECT products_id, manufacturers_id FROM " . TABLE_PRODUCTS
            . " WHERE products_id IN (" . $idList . ")"
        );
        while (!$result->EOF) {
            $pid = (int)$result->fields['products_id'];
            $facts[$pid] = [
                'manufacturers_id' => (int)$result->fields['manufacturers_id'],
                'name' => '', 'categories' => [],
            ];
            $result->MoveNext();
        }

        $needNames = false;
        $needCats = false;
        foreach ($rules as $rule) {
            $needNames = $needNames || $rule['rule_type'] === 'name';
            $needCats = $needCats || $rule['rule_type'] === 'category';
        }

        if ($needNames) {
            $lang = (int)($_SESSION['languages_id'] ?? 1);
            if ($lang <= 0) {
                $lang = 1;
            }
            $result = $db->Execute(
                "SELECT products_id, products_name FROM " . TABLE_PRODUCTS_DESCRIPTION
                . " WHERE language_id = " . $lang
                . " AND products_id IN (" . $idList . ")"
            );
            while (!$result->EOF) {
                $pid = (int)$result->fields['products_id'];
                if (isset($facts[$pid])) {
                    $facts[$pid]['name'] = (string)$result->fields['products_name'];
                }
                $result->MoveNext();
            }
        }

        if ($needCats) {
            $parents = self::categoryParents();
            $result = $db->Execute(
                "SELECT products_id, categories_id FROM " . TABLE_PRODUCTS_TO_CATEGORIES
                . " WHERE products_id IN (" . $idList . ")"
            );
            while (!$result->EOF) {
                $pid = (int)$result->fields['products_id'];
                $catId = (int)$result->fields['categories_id'];
                if (isset($facts[$pid])) {
                    $seen = [];
                    while ($catId > 0 && !isset($seen[$catId])) {
                        $seen[$catId] = true;
                        $facts[$pid]['categories'][$catId] = true;
                        $catId = $parents[$catId] ?? 0;
                    }
                }
                $result->MoveNext();
            }
        }
        return $facts;
    }

    private static function categoryParents(): array
    {
        global $db;
        static $parents = null;
        if ($parents === null) {
            $parents = [];
            $result = $db->Execute(
                "SELECT categories_id, parent_id FROM " . TABLE_CATEGORIES
            );
            while (!$result->EOF) {
                $parents[(int)$result->fields['categories_id']] = (int)$result->fields['parent_id'];
                $result->MoveNext();
            }
        }
        return $parents;
    }

    /**
     * Parse the old ot_extraorderfee RULES textarea format:
     *   manu:<id|name>:<percent>   cat:<id>:<percent>
     *   name:<word>:<percent>      name:<manufacturer id>:<word>:<percent>
     * Returns rule rows ready for insert (labels filled from lookups).
     */
    public static function parseLegacyRules(string $raw): array
    {
        global $db;
        $rules = [];
        $manuByName = null;
        $manuNames = null;
        foreach (preg_split('/\r\n|\r|\n/', $raw) as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            $parts = array_map('trim', explode(':', $line));
            $count = count($parts);
            if ($count !== 3 && $count !== 4) {
                continue;
            }
            $rate = (float)trim((string)end($parts), '% ');
            if ($rate <= 0) {
                continue;
            }
            $type = strtolower($parts[0]);
            if ($type === 'manu' && $count === 3) {
                $target = $parts[1];
                if ($manuNames === null) {
                    $manuNames = [];
                    $manuByName = [];
                    $result = $db->Execute(
                        "SELECT manufacturers_id, manufacturers_name FROM " . TABLE_MANUFACTURERS
                    );
                    while (!$result->EOF) {
                        $id = (int)$result->fields['manufacturers_id'];
                        $name = trim((string)$result->fields['manufacturers_name']);
                        $manuNames[$id] = $name;
                        $manuByName[strtolower($name)] = $id;
                        $result->MoveNext();
                    }
                }
                $manuId = is_numeric($target) ? (int)$target : ($manuByName[strtolower($target)] ?? 0);
                if ($manuId > 0) {
                    $rules[] = [
                        'rule_type' => 'manufacturer', 'manufacturers_id' => $manuId,
                        'categories_id' => 0, 'name_contains' => '',
                        'label' => ($manuNames[$manuId] ?? 'Manufacturer ' . $manuId) . ' Tariff',
                        'rate_percent' => $rate, 'flat_per_unit' => 0, 'is_exempt' => 0,
                    ];
                }
            } elseif ($type === 'cat' && $count === 3 && is_numeric($parts[1])) {
                $catId = (int)$parts[1];
                $label = 'Category ' . $catId . ' Tariff';
                $lang = (int)($_SESSION['languages_id'] ?? 1);
                if ($lang <= 0) {
                    $lang = 1;
                }
                $result = $db->Execute(
                    "SELECT categories_name FROM " . TABLE_CATEGORIES_DESCRIPTION
                    . " WHERE categories_id = " . $catId . " AND language_id = " . $lang
                );
                if (!$result->EOF && trim((string)($result->fields['categories_name'] ?? '')) !== '') {
                    $label = trim((string)($result->fields['categories_name'] ?? '')) . ' Tariff';
                }
                $rules[] = [
                    'rule_type' => 'category', 'manufacturers_id' => 0,
                    'categories_id' => $catId, 'name_contains' => '',
                    'label' => $label, 'rate_percent' => $rate,
                    'flat_per_unit' => 0, 'is_exempt' => 0,
                ];
            } elseif ($type === 'name') {
                if ($count === 3 && $parts[1] !== '') {
                    $rules[] = [
                        'rule_type' => 'name', 'manufacturers_id' => 0,
                        'categories_id' => 0, 'name_contains' => $parts[1],
                        'label' => $parts[1] . ' Tariff', 'rate_percent' => $rate,
                        'flat_per_unit' => 0, 'is_exempt' => 0,
                    ];
                } elseif ($count === 4 && is_numeric($parts[1]) && $parts[2] !== '') {
                    $rules[] = [
                        'rule_type' => 'name', 'manufacturers_id' => (int)$parts[1],
                        'categories_id' => 0, 'name_contains' => $parts[2],
                        'label' => $parts[2] . ' Tariff', 'rate_percent' => $rate,
                        'flat_per_unit' => 0, 'is_exempt' => 0,
                    ];
                }
            }
        }
        return $rules;
    }

    /** Insert parsed legacy rules; returns how many were added. */
    public static function importLegacyRules(string $raw): int
    {
        global $db;
        $added = 0;
        $sort = 10;
        foreach (self::parseLegacyRules($raw) as $rule) {
            $db->Execute(
                "INSERT INTO " . self::rulesTable()
                . " (rule_type, manufacturers_id, categories_id, name_contains, label,"
                . " rate_percent, flat_per_unit, is_exempt, status, sort_order, date_added)"
                . " VALUES ('" . zen_db_input($rule['rule_type']) . "', "
                . (int)$rule['manufacturers_id'] . ", " . (int)$rule['categories_id'] . ", '"
                . zen_db_input($rule['name_contains']) . "', '"
                . zen_db_input($rule['label']) . "', "
                . (float)$rule['rate_percent'] . ", " . (float)$rule['flat_per_unit'] . ", "
                . (int)$rule['is_exempt'] . ", 1, " . $sort . ", now())"
            );
            $sort += 10;
            $added++;
        }
        return $added;
    }
}
