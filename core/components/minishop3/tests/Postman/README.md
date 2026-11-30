# Postman-коллекция Web API MiniShop3

Интеграционная коллекция для ручного и автоматизированного тестирования `/api/v1` через
`assets/components/minishop3/api.php`. Источник маршрутов — `config/routes/web.php`.

## Состав

| Файл | Назначение |
| --- | --- |
| `MiniShop3-WebAPI.postman_collection.json` | 58 запросов, сгруппированных по разделам API |
| `MiniShop3-WebAPI.postman_environment.json` | Переменные окружения (без секретов) |

Опубликованная копия коллекции для пользователей документации лежит в репозитории Docs:
`docs/public/components/minishop3/`. **Исходник — этот каталог**; при изменении роутов править
сначала его, затем синхронизировать копию.

## Импорт

1. В Postman: **Import → File** → оба JSON-файла.
2. Выбрать окружение **MiniShop3 Web API - local**.
3. Задать `baseUrl` — полный URL до `api.php`, например
   `https://shop.example/assets/components/minishop3/api.php`.
4. Первым запросом выполнить **Customer - Auth → Token get (bootstrap)**: он вернёт
   `data.token`, и коллекционный test-скрипт сохранит его в переменную `token`.
5. Проверить **Health** и **Catalog → Product list** — они публичные и работают без токена.

## Переменные

| Переменная | Источник значения |
| --- | --- |
| `token` | `data.token` ответов login / token/get / token/refresh (заполняется автоматически) |
| `customerId` | `data.customer.id` ответов login / me |
| `tokenExpiresAt` | `data.expires_at` ответов login / token/get / token/refresh |
| `productId`, `categoryId`, `deliveryId`, `paymentId` | ID тестовых сущностей на вашем сайте |
| `productKey` | `data.last_key` из ответа **Cart add** |
| `addressId` | `data.id` из ответа **Address create** |
| `addressHash` | `data.hash` из ответа **Address create / Addresses list** |
| `orderId` | ID заказа из **Order submit** или **Orders list** |
| `resetToken`, `verificationToken` | Токены из писем (вручную) |
| `webhookSignature` | HMAC подпись raw body от провайдера (вручную) |

## Порядок типичного прогона

1. `Token get (bootstrap)` → `Health` → `Product list` → `Category tree`.
2. `Delivery list`, `Payment list` — взять реальные `deliveryId` / `paymentId`.
3. `Cart add` → `Cart get` → `Order set fields` → `Order cost` → `Order submit`.
4. `Login` → `Me` → `Addresses list` → `Address create` → `Orders list`.
5. `Token refresh` (проверить, что старый токен более не работает).

## Ограничения

- HttpOnly-куку `ms3_token` Postman-скрипт прочитать не может: токен берётся только из тела
  ответа. Поэтому bootstrap через `/customer/token/get` обязателен.
- По умолчанию действует лимит 60 запросов/минуту с IP (`ms3_rate_limit_max_attempts`).
  При прогоне всей коллекции поднимите настройку на тестовом сайте или разбейте запуск.
- `/order/submit` требует непустую корзину и совместимую пару доставка/оплата.
- Webhook-запросы содержат пример тела: реальные формат и заголовок зависят от провайдера,
  без корректной HMAC-подписи ответ будет `401`.

## Синхронизация с кодом

Контрактный тест `tests/Unit/Router/PostmanCollectionContractTest.php` сверяет набор
`METHOD:/api/v1/...` из `config/routes/web.php` с запросами коллекции и проверяет, что в
environment нет секретов. Запуск:

```bash
cd core/components/minishop3
vendor/bin/phpunit tests/Unit/Router/PostmanCollectionContractTest.php
```

При добавлении/удалении роута в `web.php` тест упадёт — обновите коллекцию и её копию в Docs.
