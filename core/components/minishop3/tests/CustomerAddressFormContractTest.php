<?php

/**
 * #816: storefront saved-address form and list must use the msCustomerAddress
 * allowlist (comment, optional name/building), matching the Web API.
 *
 * Standalone (no MODX). Run: php tests/CustomerAddressFormContractTest.php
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

$form = (string) file_get_contents($component . '/elements/chunks/ms3_customer_address_form.tpl');
$assertTrue(str_contains($form, 'name="comment"'), 'form posts the API comment field');
$assertTrue(str_contains($form, '{$address.comment}'), 'form renders the saved comment');
$assertTrue(!str_contains($form, 'name="text_address"'), 'form does not post the order-only text_address');
$assertTrue(!str_contains($form, '{$address.text_address}'), 'form does not read text_address');

// Locate each labeled input by its own anchor; template comments may be
// reworded without changing form behavior (#816 review).
$fieldInput = static function (string $tpl, string $id) use ($fail): string {
    $pattern = '/<label\s+for="' . preg_quote($id, '/') . '".*?<\/label>\s*<input\b[^>]*>/s';
    if (!preg_match($pattern, $tpl, $matches)) {
        $fail("cannot locate the labeled input for {$id}");
    }

    return $matches[0];
};

// The building input is optional in the API: no HTML required flag.
$buildingInput = $fieldInput($form, 'building');
$assertTrue(!str_contains($buildingInput, 'required'), 'building is not required in the form');
$assertTrue(!str_contains($buildingInput, 'text-danger'), 'building has no required marker');

$assertTrue(str_contains($fieldInput($form, 'city'), 'required'), 'city stays required');
$assertTrue(str_contains($fieldInput($form, 'street'), 'required'), 'street stays required');

$row = (string) file_get_contents($component . '/elements/chunks/ms3_customer_address_row.tpl');
$assertTrue(str_contains($row, '{$comment}'), 'address row prints the comment');
$assertTrue(!str_contains($row, '{$text_address}'), 'address row does not use text_address');

$controller = (string) file_get_contents(
    $component . '/src/Controllers/Api/Web/CustomerAddressController.php'
);
$assertTrue(
    str_contains($controller, "foreach (['city', 'street'] as \$field)"),
    'API requires only city and street'
);
$assertTrue(
    str_contains($controller, '$this->missingRequiredFields($input)'),
    'create validates required fields'
);
$assertTrue(
    str_contains($controller, '$this->invalidRequiredUpdates($input)'),
    'update rejects client-supplied invalid required fields'
);
$assertTrue(
    str_contains($controller, '$this->generateAddressHash($address->toArray())'),
    'update hashes the full normalized record'
);

fwrite(STDOUT, "OK CustomerAddressFormContractTest\n");
exit(0);
