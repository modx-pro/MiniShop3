# Browser E2E (Playwright) — #822

Этот слой дополняет, но не заменяет существующие Vitest/Vue Test Utils/happy-dom
тесты. Разделение ответственности:

| Слой | Что проверяет | Where | Запуск |
|---|---|---|---|
| Vitest unit/component | Логику компонента/composable в изоляции | `src/**/*.test.js` | `npm test` |
| UI smoke | Инфраструктуру Vue/Vuetools | `scripts/` | `npm run test:smoke` |
| PHPUnit | Backend/API контракты | `core/components/minishop3/tests` | `composer ci:php` |
| Playwright E2E | Реальный путь браузер → MODX Manager/Storefront → Web API → DB | `e2e/` | `npm run test:e2e` |
| Visual regression | Стабильные экраны Manager | `e2e/visual` | `npm run test:e2e:visual` |

## Аудит существующих frontend-тестов и недублирование

В `vueManager/src` 22 файла `*.test.js`: компоненты, composables, utilities,
formatting/theme helpers и frontend-контракты. Они проверяют поведение в
happy-dom и не поднимают реальный MODX Manager. E2E не повторяет их: каждая
спецификация проверяет сквозной пользовательский результат — монтирование
страницы, запрос к API, сохранение в БД и состояние после reload. Внутренние
имена Vue-компонентов, Pinia store и CSS-классы оформления в E2E не используются.

## Маршруты Manager

MiniShop3 регистрирует только action-страницы `mgr/orders`, `mgr/customers`,
`mgr/settings`, `mgr/notifications`, `mgr/utilities`, `mgr/help`. Товары и
категории — обычные ресурсы MODX, их экраны открываются через
`a=resource/update&id=<id>` (`support/env.mjs::resourceUrl`), где MiniShop3
подключает `product-tabs` / `category Vue` модули. Вкладки Settings
переключаются hash'ем `#tab-<section>` (`settingsUrl`). Storefront-пути настраиваются
через `MS3_E2E_STOREFRONT_PATH`.

## Требования к окружению

E2E запускается против реальной установки MODX с установленным MiniShop3 и
изолированной тестовой БД. Переменные окружения:

| Переменная | Назначение | По умолчанию |
|---|---|---|
| `MS3_E2E_BASE_URL` | Базовый URL сайта | `http://127.0.0.1:8080` |
| `MS3_E2E_MANAGER_PATH` | Путь к Manager | `/manager/index.php` |
| `MS3_E2E_MANAGER_USER` | Тестовый manager | — (обязательно) |
| `MS3_E2E_MANAGER_PASSWORD` | Пароль тестового manager | — (обязательно) |
| `MS3_E2E_STOREFRONT_PATH` | Префикс storefront-страниц | пусто |
| `MS3_E2E_STORAGE_STATE` | Файл сохранённой сессии | `e2e/.auth/manager.json` |
| `MS3_E2E_WEB_SERVER` | Команда локального сервера (опционально) | — |
| `MS3_E2E_VIDEO` | `1` — видео при падении | выключено |
| `MS3_E2E_*_ID` / `*_TITLE` | Идентификаторы и названия фикстур | см. `fixtures/catalog.mjs` |

CI ожидает, что `MS3_E2E_BASE_URL` указывает на отдельный тестовый стенд с
заранее посеянными фикстурами из `fixtures/catalog.mjs`. Production-данные
никогда не используются. Провайдер Markdown не требует наличия реального
payment/delivery gateway: эти контракты проверяются PHPUnit-уровнем.

## Изоляция и независимость

* Мутирующие сценарии используют уникальные значения (`support/fixtures.mjs::unique`)
  и восстанавливают исходное состояние в `finally` (`withRestore`).
* Product Options создаёт уникальный ключ и удаляет его в конце сценария; он
  никогда не трогает опции других тестов и storefront-фикстуру.
* Customer/Order/Settings-сценарии только читают данные.
* Storefront checkout создаёт заказ с уникальным email и не зависит от
  порядка выполнения других спецификаций.

## Запуск

```bash
cd vueManager
npm ci
npm run test:e2e:install          # Chromium + системные зависимости (один раз)
npm run test:e2e                  # smoke Manager + Storefront, без @visual
npm run test:e2e:visual           # только скриншоты ключевых экранов
npm run test:e2e:visual:update    # генерация/обновление baseline на стабильном стенде
```

Отчёты и артефакты при падении:

- `e2e/report/` — HTML-report;
- `e2e/artifacts/` — trace, screenshot, video (если включён);
- browser logs доступны в trace.

Сессия manager (`e2e/.auth/`) намеренно не загружается как CI-артефакт.

## Auth

`e2e/auth/global-setup.mjs` логинится один раз и сохраняет `storageState`;
все Manager-спецификации переиспользуют сессию. Отдельный
`auth/manager-login.spec.mjs` проверяет реальный login flow с пустым
`storageState`.

## Visual regression

Базовые PNG создаются один раз на зафиксированном окружении командой
`npm run test:e2e:visual:update` и коммитятся. В обычном CI visual job
не запускается: он включается только при `MS3_E2E_VISUAL_BASELINE=true`,
чтобы не ломать PR-ы отсутствующими/snapshots, снятыми на другом окружении.
Скриншоты только стабильных состояний; динамические элементы маскируются.

## CI

`.github/workflows/e2e.yml` — отдельный job:

- на каждый PR — UI smoke (auth + manager + storefront), если настроены
  `MS3_E2E_BASE_URL` и credentials;
- по расписанию / вручную — полный набор и visual regression;
- при отсутствии env/credentials job пропускается без падения.

Артефакты (report, trace, screenshots, video) загружаются при любом исходе.
