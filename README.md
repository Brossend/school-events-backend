# Школьные события. Серверная часть

## О проекте

[Школьные события](https://school-events.ru) помогают педагогу подготовить мероприятие по календарю, школьной традиции или собственной теме. Сервер хранит условия работы, запускает генерацию и связывает документы с конкретной версией сценария.

## Основные возможности

- Календарь федеральных, региональных и национально-культурных событий, источники и традиции школ.
- План с таймингом, ролями, заданиями, репликами, реквизитом и материалами для класса.
- Рецензирование, редактирование, сравнение вариантов, проверка и подтверждение педагогом.
- Выгрузка PDF, DOCX и PPTX, инструментальные композиции в MP3.
- Приглашения, анкеты и сводные показатели исследования.

## Технологический стек и архитектура

PHP 8.4, Laravel 13, Sanctum, PostgreSQL 16 и Redis 7. Клиент Nuxt обращается к HTTP API. Веб-процесс и обработчик очереди используют общий код и хранилище файлов. [Схема системы](docs/architecture.md).

## Требования к окружению

Нужны Git, Docker с Linux-контейнерами и Compose v2 с поддержкой `env_file.required` (от 2.24). Освободите порты 8000 и 5432 или задайте `FORWARD_NGINX_PORT` и `FORWARD_DB_PORT`. Команды ниже выполняются в Bash из корня сервера.

## Локальный запуск

```sh
git clone https://gitlab.com/Brossend2335/school-events-backend.git school
cd school
cp .env.example .env
```

### Настройка переменных окружения

До первого старта задайте уникальный `DB_PASSWORD`. Для будущих тестов добавьте в `.env` отдельный `DB_TEST_PASSWORD`. Эти значения используются при создании пустого тома PostgreSQL. Изменение файла не меняет пароль существующей роли. Сохраните `DB_HOST=postgres`, `REDIS_HOST=redis`, `QUEUE_CONNECTION=redis`. Для клиента на другом адресе согласуйте `APP_URL`, `SANCTUM_STATEFUL_DOMAINS` и `CORS_ALLOWED_ORIGINS`.

```sh
docker compose up -d --build postgres redis app
docker compose exec -T app composer install --prefer-dist --no-interaction
docker compose exec -T app php artisan key:generate
docker compose up -d --force-recreate app
docker compose exec -T app php artisan migrate
docker compose up -d nginx
curl -fsS http://localhost:8000/api/v1/health
```

Для новой учебной базы задайте в `.env` локальные пароли `DEMO_ADMIN_PASSWORD` и `DEMO_TEACHER_PASSWORD`, пересоздайте `app` и выполните `docker compose exec -T app php artisan db:seed`. Адреса учебных пользователей определены в [DatabaseSeeder](database/seeders/DatabaseSeeder.php). Не применяйте этот шаг к рабочим данным. [Запуск интерфейса](https://gitlab.com/Brossend2335/school-events-frontend).

## Подключение ИИ-модуля

По умолчанию `LLM_PROVIDER=mock` позволяет проверить процесс без внешнего API. Для запросов к GigaChat задайте `LLM_PROVIDER=litellm`, `LITELLM_BASE_URL` с префиксом версии API, `LITELLM_MODEL=GigaChat-2-Max` и `LITELLM_API_KEY` в закрытом окружении. Проверьте поддержку `LITELLM_RESPONSE_MODE` на своем шлюзе. Пересоздайте `app` и `queue` после смены настроек.

## Запуск фоновых обработчиков

```sh
docker compose up -d --build queue
docker compose logs --tail=50 queue
```

В режиме Redis без обработчика задания остаются в очереди. Для диагностики выполните `docker compose exec -T app php artisan queue:failed`.

## Тестирование

Подготовьте [изолированную базу](docs/testing.md) до запуска PHPUnit. Контракты можно проверить отдельно командой `python docs/validation/validate_schemas.py` с зависимостями из инструкции.

## Развертывание

[Регламент выпуска](docs/deployment.md) описывает образы, миграции, резервные копии и восстановление. Локальный Compose использует исходники с диска.

## Дополнительная документация

- [Модель данных](docs/data-model.md) и [HTTP API](docs/api.md).
- [Подготовка сценария](docs/ai-generation.md) и [создание музыки](docs/music-generation.md).
- [Права доступа и защита данных](docs/security.md).

## Связанные репозитории

- Серверная часть на [GitLab](https://gitlab.com/Brossend2335/school-events-backend) и [GitHub](https://github.com/Brossend/school-events-backend).
- Клиентская часть на [GitLab](https://gitlab.com/Brossend2335/school-events-frontend) и [GitHub](https://github.com/Brossend/school-events-frontend).

Основная ветка разработки находится в GitLab. При расхождении сверяйте версию с GitLab.
