<?php

declare(strict_types=1);

namespace MiniShop3\Services\Delivery;

/**
 * Allowlisted delivery-method fields for storefront, cabinet, mail and snippets.
 *
 * Never includes class, properties or validation_rules: properties holds
 * integration credentials (webhook keys and the like), class and
 * validation_rules are internals (#889).
 *
 * Mirrors PaymentPublicFields.
 */
final class DeliveryPublicFields
{
    /**
     * @var list<string>
     */
    public const FIELDS = ['id', 'name', 'description', 'price', 'logo'];

    /**
     * Колонки, которые не выходят за пределы менеджера: properties хранит
     * секреты интеграций, class и validation_rules — служебная реализация.
     *
     * @var list<string>
     */
    public const SECRET_FIELDS = ['properties', 'class', 'validation_rules'];

    /**
     * Запрошенные колонки без секретов; пустой результат сводится к id,
     * потому что пустой список в xPDO означает «все колонки».
     *
     * @param list<string> $requested
     * @return list<string>
     */
    public static function selectableColumns(array $requested): array
    {
        return array_values(array_diff($requested, self::SECRET_FIELDS)) ?: ['id'];
    }

    /**
     * @return array{id: int, name: string, description: string, price: mixed, logo: string}|null
     */
    public static function fromEntity(mixed $entity): ?array
    {
        if (!is_object($entity) || !method_exists($entity, 'get')) {
            return null;
        }

        return [
            'id' => (int) $entity->get('id'),
            'name' => (string) $entity->get('name'),
            'description' => (string) $entity->get('description'),
            'price' => $entity->get('price'),
            'logo' => (string) $entity->get('logo'),
        ];
    }

    /**
     * @return array{id: int, name: string, description: string, price: mixed, logo: string}|array{}
     */
    public static function fromEntityOrEmpty(mixed $entity): array
    {
        return self::fromEntity($entity) ?? [];
    }
}
