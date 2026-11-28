<?php

/**
 * #815: product.tpl option buttons must write the selected values into the
 * cart/add form (options[color] / options[size]), not only toggle a CSS class.
 *
 * Standalone (no MODX). Run: php tests/ProductTemplateOptionsCartTest.php
 */

declare(strict_types=1);

$component = dirname(__DIR__);

$fail = static function (string $message): never {
    fwrite(STDERR, "FAIL: {$message}\n");
    exit(1);
};

$assertTrue = static function (bool $condition, string $case) use ($fail): void {
    if (!$condition) {
        $fail($case);
    }
};

$template = (string) file_get_contents($component . '/elements/templates/product.tpl');

$assertTrue(str_contains($template, 'data-option-key="color"'), 'color group declares its option key');
$assertTrue(str_contains($template, 'data-option-key="size"'), 'size group declares its option key');
$assertTrue(str_contains($template, 'data-option-value="{$colorOption | e}"'), 'color buttons carry their value');
$assertTrue(str_contains($template, 'data-option-value="{$sizeOption | e}"'), 'size buttons carry their value');

$formStart = strpos($template, 'data-cart-state="add"');
$assertTrue($formStart !== false, 'template has an add-to-cart form');
$formEnd = strpos($template, '</form>', $formStart);
$assertTrue($formEnd !== false, 'add-to-cart form is closed');
$addForm = substr($template, $formStart, $formEnd - $formStart);
$assertTrue(str_contains($addForm, 'name="options[color]"'), 'add form has the color option input');
$assertTrue(str_contains($addForm, 'name="options[size]"'), 'add form has the size option input');
$assertTrue(str_contains($addForm, 'name="ms3_action" value="cart/add"'), 'inputs belong to the cart/add form');

$assertTrue(
    str_contains($template, "group.closest('[data-ms3-option-scope]')"),
    'selection JS is scoped to this product block'
);
$assertTrue(
    str_contains($template, "scope.querySelector('input[name=\"options[' + key + ']\"]')"),
    'selection JS locates the option input within the product block'
);
$assertTrue(
    !str_contains($template, 'selectOption(group, firstBtn)'),
    'no implicit default option is sent to the cart'
);
$assertTrue(
    str_contains($template, "document.readyState === 'loading'"),
    'option handlers also initialize when injected after DOMContentLoaded'
);
$assertTrue(
    str_contains($template, "input.value = btn.dataset.optionValue || ''"),
    'selection JS stores the chosen option value'
);
$assertTrue(
    str_contains($template, "b.classList.toggle('active', b === btn)"),
    'selection JS keeps exactly one active button per group'
);

$assertTrue(
    str_contains($template, 'data-ms3-option-scope'),
    'product block is marked for scoped option lookups'
);

fwrite(STDOUT, "OK ProductTemplateOptionsCartTest\n");
exit(0);
