<?php

declare(strict_types=1);

/**
 * Default MiniShop3 manager access policy definition.
 * Used by transport resolver and _build/elements/policies.php.
 */
$permissions = [
    'mscategory_save',
    'msproduct_save',
    'msproduct_publish',
    'msproduct_delete',
    'msorder_save',
    'msorder_view',
    'msorder_list',
    'msorder_remove',
    'mscustomer_list',
    'mscustomer_view',
    'mscustomer_save',
    'mscustomer_remove',
    'mssetting_save',
    'mssetting_view',
    'mssetting_list',
    'msproductfile_save',
    'msproductfile_generate',
    'msproductfile_list',
];

return [
    'miniShopManagerPolicy' => [
        'description' => 'A policy for create and update MiniShop3 categories and products.',
        'parent' => 0,
        'class' => '',
        'lexicon' => 'minishop3:permissions',
        'data' => array_fill_keys($permissions, true),
    ],
];
