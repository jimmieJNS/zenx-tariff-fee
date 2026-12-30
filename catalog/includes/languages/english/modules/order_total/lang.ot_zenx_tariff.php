<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
$define = [
    'MODULE_ORDER_TOTAL_ZENX_TARIFF_TITLE' => 'Tariff Fee',
    'MODULE_ORDER_TOTAL_ZENX_TARIFF_DESCRIPTION' => 'Tariff Fee: manufacturer/category/name tariff fees on matching lines only. Manage the rules from Modules &gt; Order Total &gt; Tariff Fee.',
];
return $define;
