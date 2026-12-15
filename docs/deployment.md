# Развертывание и восстановление

## Подготовка

Нужны Linux с Docker Compose v2, Bash, curl, flock, доступ к GitLab Registry, DNS и порты 80 и 443 для Caddy. [Состав сервисов](../docker/production/compose.yml) включает proxy, frontend, nginx, app, worker, postgres и redis. PostgreSQL, Redis, файлы приложения и данные Caddy размещены в именованных томах.

- Установите [deploy.sh](../docker/production/deploy.sh) и [backup.sh](../docker/production/backup.sh) как `school-deploy` и `school-backup` в `/usr/local/sbin` с правами исполнения. Для удаленного запуска ограничьте ключ принудительной командой [ssh-dispatch.sh](../docker/production/ssh-dispatch.sh) и разрешите только вызов нужного скрипта через sudo. Проверьте целевой адрес и отпечаток SSH до включения ручной задачи.
- Создайте `/opt/school-events/secrets` с ограниченными правами. В `postgres.env` задайте `POSTGRES_USER=school_owner`, `POSTGRES_DB=school_events` и отдельный пароль. В `backend.env` задайте `APP_ENV=production`, `APP_DEBUG=false`, постоянный `APP_KEY`, адрес приложения, домены сессии, CORS и Sanctum, `DB_CONNECTION=pgsql`, `DB_HOST=postgres`, `DB_DATABASE=school_events`, `DB_USERNAME=school_app`. Для первого создания роли скрипт ожидает `DB_PASSWORD` из 64 строчных шестнадцатеричных символов. Файл читается также Bash, используйте безопасное экранирование.
- Настройте `REDIS_HOST=redis`, `REDIS_CLIENT=predis`, `QUEUE_CONNECTION=redis`, `REDIS_QUEUE_RETRY_AFTER=900` и параметры модели по [README](../README.md). Таймаут worker составляет 840 секунд. Настройте отдельные конфигурации Docker `registry-backend` и `registry-frontend` в каталоге секретов с правом чтения своих образов.

## Выпуск

Локальная проверка образа выполняется из корня командой `docker build -f docker/php/production.Dockerfile -t school-backend:local .`. Образ содержит зависимости без dev-пакетов, обе схемы, промпты, инструменты аудио и файлы развертывания.

GitLab CI проверяет Composer, синтаксис PHP, схемы, PHPUnit и кеширование Laravel. Для тестов нужен закрытый `CI_POSTGRES_PASSWORD`. При изменении кода в main образ публикуется с тегом коммита. Изменения только Markdown при наличии сравнимой базы пропускают сборку и выпуск образа. Зеркало обновляется обычным push при наличии `GITHUB_MIRROR_TOKEN`.

Перед выпуском сопоставьте [версию клиента](../docker/production/frontend-sha.txt) с проверенным образом в Registry. Файл не отслеживает последнюю ветку клиента автоматически. Для ручной задачи в защищенной main нужны `DEPLOY_SSH_KEY_B64` и `DEPLOY_KNOWN_HOSTS`. Запускать ее можно только в согласованное окно.

Скрипт загружает оба образа, извлекает конфигурацию из серверного образа, при обновлении останавливает worker и сохраняет копию, проверяет Compose, запускает PostgreSQL и Redis, выполняет `php artisan migrate --force` и поднимает сервисы. После проверки `/api/v1/health` и `/login` фиксируется `current.env`. Проверьте очередь и чтение ранее созданного документа отдельно.

## Копии и откат

- `school-backup` сохраняет в `backups` дамп PostgreSQL формата custom, архив каталога `storage/app`, пару версий в `release.env` и контрольные суммы. Для расписания предусмотрены [служба](../docker/production/school-backup.service) и [таймер](../docker/production/school-backup.timer). Проверьте, что таймер действительно включен. Храните защищенную копию вне узла. Секреты, ключ приложения и очередь Redis в этот набор не входят.
- При совместимой схеме можно вернуть предыдущую пару образов из `previous.env` через тот же регламент. Это не отменяет миграции. При несовместимой схеме сначала остановите запись и обработчики, сохраните текущее состояние и проверьте восстановление на отдельном узле.
- Из `/opt/school-events` проверьте `sha256sum -c backups/<каталог>/checksums.sha256`. Подготовьте пустую базу и роль приложения. Загрузите `database.dump` через `pg_restore --exit-on-error --no-owner --role=school_app --dbname=<новая_база> database.dump` от имени пользователя с правом назначения роли. В пустом томе storage распакуйте `storage.tar.gz` от корня тома и проверьте права пользователя PHP.
- Подключите восстановленную базу, прежний `APP_KEY` и версии из `release.env`. До возобновления очереди исключите устаревшие задания, проверьте вход, сценарий, документ и MP3. Возвращайте трафик только после этих проверок.

## Диагностика

Из каталога установки используйте `docker compose --env-file current.env ps` и `docker compose --env-file current.env logs --tail=80 app worker nginx`. При 502 проверьте nginx и PHP-FPM, при зависших заданиях доступность Redis и worker, при отсутствии файлов общий том, при отказе загрузки образа наличие тега и доступ к Registry. Не отправляйте необработанные логи третьим лицам.
