<?php

declare(strict_types=1);

namespace MiniShop3\Tests\Unit\Regression;

use MiniShop3\Services\Delivery\DeliveryPublicFields;
use MiniShop3\Services\Payment\PaymentCatalogService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * #821: public delivery/payment contract for extras.
 *
 * Level: Unit (no DB). Extras rely on these payloads; a new internal field
 * must not silently become public, and secrets must never be serialized.
 */
#[Group('regression')]
final class DeliveryPaymentContractRegressionTest extends TestCase
{
    #[DataProvider('deliveryEntities')]
    public function testDeliveryPublicPayloadIsAllowlisted(array $fields, array $expected): void
    {
        $entity = new class ($fields) {
            /** @param array<string, mixed> $fields */
            public function __construct(private array $fields)
            {
            }

            public function get($key, $format = null, $formatTemplate = null)
            {
                return $this->fields[$key] ?? null;
            }
        };

        self::assertSame($expected, DeliveryPublicFields::fromEntity($entity));
    }

    /**
     * @return iterable<string, array{0: array, 1: array}>
     */
    public static function deliveryEntities(): iterable
    {
        $full = [
            'id' => '7',
            'name' => 'ms3_delivery_self_pickup',
            'description' => 'Pickup',
            'price' => 0,
            'logo' => 'logo.png',
            'class' => 'Vendor\\Delivery',
            'properties' => ['webhook_secret' => 'SECRET'],
            'validation_rules' => '{"phone":"required"}',
            'weight_price' => 10,
            'free_delivery_amount' => 5000,
        ];
        yield 'full entity exposes only public fields' => [$full, [
            'id' => 7,
            'name' => 'ms3_delivery_self_pickup',
            'description' => 'Pickup',
            'price' => 0,
            'logo' => 'logo.png',
        ]];

        yield 'price expression and empty description survive' => [[
            'id' => 9,
            'name' => 'Percent delivery',
            'description' => null,
            'price' => '5%',
            'logo' => '',
        ], [
            'id' => 9,
            'name' => 'Percent delivery',
            'description' => '',
            'price' => '5%',
            'logo' => '',
        ]];

        yield 'partial entity keeps stable shape' => [[
            'id' => 3,
            'name' => 'Courier',
        ], [
            'id' => 3,
            'name' => 'Courier',
            'description' => '',
            'price' => null,
            'logo' => '',
        ]];
    }

    #[DataProvider('paymentRows')]
    public function testPaymentPublicPayloadIsAllowlisted(array $row, array $expected): void
    {
        self::assertSame($expected, PaymentCatalogService::projectPublicFields($row));
    }

    /**
     * @return iterable<string, array{0: array, 1: array}>
     */
    public static function paymentRows(): iterable
    {
        $base = [
            'id' => 2,
            'name' => 'Card',
            'description' => 'Online',
            'price' => '3%',
            'logo' => '/card.png',
            'position' => 1,
            'active' => 1,
        ];
        yield 'active payment keeps price expression' => [$base + [
            'properties' => ['secret_key' => 'SECRET'],
            'class' => 'Vendor\\Payment',
            'payment_link' => 'https://gateway.example/pay',
        ], array_merge($base, ['active' => true])];

        yield 'missing optional fields are omitted, not invented' => [[
            'id' => '11',
            'name' => 'Only id and name',
            'active' => '1',
        ], [
            'id' => 11,
            'name' => 'Only id and name',
            'active' => true,
        ]];

        yield 'inactive payment casts flag' => [array_merge($base, ['active' => 0, 'price' => 0]),
            array_merge($base, ['active' => false, 'price' => 0]),
        ];
    }
}
