# Проверка сервера

## Контракты

В отдельном Python 3.12 окружении из корня проекта выполните команды ниже.

```sh
python -m pip install PyYAML==6.0.3 jsonschema==4.25.1
python docs/validation/validate_schemas.py
```

Проверяются обе схемы JSON Draft 2020-12, допустимые и ошибочные примеры, ограничения данных об источниках и описание API. Сверка маршрутов с OpenAPI входит также в `OpenApiRouteContractTest`. Эти проверки не доказывают совпадение каждого поля фактического ответа со спецификацией.

## Изолированный PHPUnit

Сначала пройдите [локальную установку](../README.md). На первом старте PostgreSQL скрипт инициализации создает `school_events_test` и при наличии `DB_TEST_PASSWORD` настраивает `school_test_user`. Для ранее созданного локального тома изучите [скрипт настройки роли](../scripts/setup_test_db_user.sh) и применяйте его только к учебной базе. Он меняет привилегии.

- Скопируйте `.env.testing.example` в `.env.testing`. Задайте `DB_PASSWORD` равным отдельному `DB_TEST_PASSWORD` из `.env`. Используйте случайный пароль из шестнадцатеричных символов. Для `APP_KEY` создайте отдельный ключ командой `docker compose exec -T app php artisan key:generate --show` и внесите его только в тестовый файл.
- Проверьте `APP_ENV=testing`, `DB_DATABASE=school_events_test`, `DB_USERNAME=school_test_user`, `DB_HOST=postgres`, `LLM_PROVIDER=mock` и `QUEUE_CONNECTION=sync`. Не передавайте ключ внешней модели. Проверьте отдельные номера баз и префикс Redis. Не используйте кеш конфигурации другого окружения.

```sh
docker compose --profile testing up -d --build app-test nginx-test
docker compose exec -T app-test php artisan migrate --env=testing --force
docker compose exec -T app-test php artisan test --compact
docker compose exec -T app-test php artisan test --filter MusicTest
```

Тестовый HTTP-сервер доступен на `http://localhost:8001`. PHPUnit проверяет членство, создание заявок, повторные запросы, нормализацию, рецензии, модерацию, версии, экспорт и доступ к файлам. Проверка реального MP3 пропускается без FluidSynth. Для проверки синтаксиса выполните `docker compose exec -T app sh -c 'find app bootstrap config database routes tests -name "*.php" -print0 | xargs -0 -n1 php -l'`.

## Техническая проверка генерации

В локальном интерфейсе создайте заявку на один класс. Дождитесь окончания генерации и модерации, проверьте сумму минут и привязку заданий, подтвердите версию и откройте скачанные документы. При отдельном согласованном запуске через шлюз проверьте еще и статус рецензии, длительность и расход токенов. Успех с `mock` не подтверждает доступность GigaChat.

## Пользовательская апробация

Заранее определите задания, согласие участников, способ замера времени и критерии оценки. Храните учебные ответы отдельно. Технический прогон не является отзывом педагога.
