# HTTP API

Точки входа описаны в [OpenAPI](openapi.yaml), маршруты и middleware в [routes/api.php](../routes/api.php). Все пути ниже, кроме получения CSRF-cookie, относятся к `/api/v1`. Для диагностики используйте `docker compose exec -T app php artisan route:list --path=api/v1`.

## Сессия и выбор школы

- Запросите `GET /sanctum/csrf-cookie` от корня сервера с передачей cookies. Передайте декодированное значение `XSRF-TOKEN` в `X-XSRF-TOKEN` при `POST /auth/login` и последующих изменениях.
- Через `GET /auth/me` получите сведения о пользователе. Для выбранного членства укажите `X-School-Id` и запросите `GET /tenant/current`. При смене школы заново загрузите зависимые списки.
- `POST /auth/register` работает по приглашению. `POST /auth/logout` завершает сеанс. Системные операции требуют отдельного права.

## Группы методов

- `GET /calendar-events`, `GET /event-sources/{id}`, `GET /schools/{schoolId}/traditions` предоставляют основания для планирования.
- `POST /scenario-requests` сохраняет условия. Передайте одно основание мероприятия. `POST /scenario-requests/{id}/generate` запускает работу. Сохраните `Idempotency-Key` на время одной операции и повторяйте с ним тот же запрос при потере ответа.
- `GET /generation-runs/{id}` возвращает состояние. При `completed` используйте `scenario_id`. При `failed` разберите `error_code` и `error_message`. Новый осознанный запуск отличается от повтора потерянного HTTP-запроса.
- `GET` и `PATCH /scenarios/{id}/revisions/{version}` читают и меняют редакцию. При записи передайте `If-Match` с версией оптимистической блокировки. Для той же редакции доступны `ai-review`, `verify`, `verifications` и `signoff`.
- `POST /scenarios/{id}/revisions/{version}/exports` принимает `format` и ключ идемпотентности. После `GET /export-jobs/{id}` со статусом `ready` запрашивайте `/export-jobs/{id}/download` как бинарный ответ.
- `GET /music/options` возвращает параметры, `POST /music` принимает массив `tracks`, `GET /music` обновляет библиотеку, `GET /music/download` выдает готовые файлы.
- `/scenario-comparisons` связывает варианты и выбор. `/pilot/participants` управляет приглашениями на исследование, `/pilot/responses` принимает ответы, `/pilot/metrics` предоставляет сводку в пределах прав.

## Ошибки

Запрашивайте `Accept: application/json`. Типовой успешный ответ содержит `data`, ошибка приложения содержит `error.code` и `error.message`. Проверяйте HTTP-статус до разбора тела. Ответ прокси может отличаться. Код 202 подтверждает прием задания. При 401 проверьте сессию, при 403 права и школу, при 409 актуальность версии и состояние операции, при 419 обновите CSRF, при 422 исправьте параметры, при 429 выдержите паузу. Не повторяйте создание объектов вслепую.
