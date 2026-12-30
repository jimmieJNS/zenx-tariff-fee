<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
if (!defined('TABLE_ZENX_TARIFF_RULES')) define('TABLE_ZENX_TARIFF_RULES', DB_PREFIX . 'zenx_tariff_rules');
