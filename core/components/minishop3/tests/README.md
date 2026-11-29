# MiniShop3 regression suite (#821)

Этот файл фиксирует результат аудита тестов и минимальный обязательный набор
поведенческих проверок для PR. Цель issue #821 — не новый фреймворк, а защита
бизнес-сценариев на уже существующих уровнях.

## Уровни и где они живут

| Уровень | Каталог | Запуск | Когда нужен |
|---|---|---|---|
| Unit | `tests/Unit` | `composer test:unit` | Изолированная логика сервисов и утилит |
| Integration | `tests/Integration` | `composer test:integration` | Взаимодействие сервисов, SQLite/in-memory хранилища |
| MySQL integration | `tests/Integration/Mysql` | `composer test` с `MS3_TEST_MYSQL_DSN` | Блокировки, транзакции, уникальные индексы |
| MODX integration | `tests/Modx` | `composer test:modx` | Реальные `modX`, processors, модели, права |
| Web API / HTTP | `tests/Integration/WebApi` | `composer test:web-api` | Router + `config/routes/web.php`, JSON-контракты |
| Standalone smoke | `tests/*Test.php` | `composer test:smoke` | Быстрые контракты без MODX/БД |

PHPStan: `composer stan:prepare && composer stan` (pinned MODX/pdoTools в `.phpstan-deps`).
Полный локальный гейт: `composer ci:php`.

## Результат аудита по доменам P0

| Домен | Уже покрыто | Добавлено в #821 | Уровень / БД |
|---|---|---|---|
| Cart | `CartFacadeDraftStoreTest`, `CartItemManagerPureTest`, `HeadlessCartSqliteHttpTest` | Слияние одинаковых опций, разделение по опциям, независимое изменение, удаление и очистка (`CartOptionsRegressionTest`) | Integration / SQLite |
| Pricing | `OrderCostEngineTest`, `ManagerOrderCostRecalculatorRulesTest`, `PriceAdjustment` тесты | Параметризованные комбинации корзина → доставка → оплата, порог бесплатной доставки, проценты и округление (`PricingCombinationRegressionTest`) | Unit / без БД |
| Product Options | `OptionSyncServiceTest`, `OptionSyncMysqlTest`, `ProductOptionCriteriaPolicyTest` | Явная регрессия «удалённая опция не возвращается после save + reload» | Integration / SQLite |
| Order lifecycle | `ProgrammaticOrderServiceTest`, `OrderFinalizeServiceTest`, `OrderDraftCostClampTest`, `OrderSaveEventTest` | Guest `cart → options → delivery → payment → submit` без логина (`GuestCheckoutRegressionTest`); customer-путь остаётся в `HeadlessStorefrontJourneyTest` | WebApi / in-memory |
| Delivery contract | `DeliveryPublicFieldsTest`, `DeliveryCatalogServiceTest`, `DeliveryPaymentAvailabilityTest` | Публичный payload: только allowlist и никаких секретов (`DeliveryPaymentContractRegressionTest`). Доступность/валидация/lifecycle — в полном gate | Unit / без БД |
| Payment contract | `PaymentCatalogServiceTest`, `PaymentLifecycleWiringTest`, `PaymentWebhookControllerTest` | Публичный payload и приведение типов (`DeliveryPaymentContractRegressionTest`). Обработка/cancel/refund — в полном gate | Unit / без БД |
| Web API | `HeadlessStorefrontJourneyTest`, `HeadlessStorefrontErrorsTest`, route/permission тесты | JSON-контракты успеха/ошибки и формат `errors`, guest-checkout (`WebApiJsonContractRegressionTest`, `GuestCheckoutRegressionTest`) | WebApi / in-memory |
| Permissions / security | `TokenMiddleware*`, `CustomerResourceGroupResolverTest`, processor permission smoke | Отзыв токена после успешной авторизации, expired/unknown (`WebApiTokenSecurityRegressionTest`). ACL/processor-тесты — в полном gate | WebApi / in-memory |

P1 (каталог, клиенты, уведомления, категории, файлы, скидки) и P2 (менеджер,
миграции, package/build, UI) уже имеют разрозненные тесты; они не входят в
обязательный barrier, но продолжают выполняться полным `composer test`.

## Обязательный regression barrier

Все новые поведенческие тесты помечены `@group regression`. Существующие тесты в группу не добавлялись: они продолжают выполняться полным `composer test`.
Запуск:

```bash
cd core/components/minishop3
composer test:regression   # phpunit --group regression
```

Группа включена в `scripts/ci-php.sh`, поэтому выполняется на каждый PR до
полного `composer test`. Группа намеренно небольшая: она проверяет поведение,
а не наличие классов и структур файлов.

## Что намеренно не делается

* Не создаётся отдельный E2E-фреймворк — browser-сценарии вне backend-контрактов
  пока не требуются.
* Не дублируется customer-checkout: `HeadlessStorefrontJourneyTest` уже проходит
  `catalog → cart → auth → checkout → order`. Guest-путь добавлен отдельно,
  потому что в нём нет логина.
* Не добавляются PHPUnit/test зависимости в production-пакет: все тесты живут
  в `tests/` и use dev-зависимости компонента.
* Внешние delivery/payment сервисы проверяются через публичный контракт ядра,
  а не через реальные API провайдеров.
