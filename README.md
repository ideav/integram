# Integram

Integram — платформа для построения бизнес-приложений поверх таблиц: базы, формы, отчёты,
рабочие места, роли и права, REST API. Этот репозиторий — публичный дистрибутив ядра для
самостоятельной установки (PHP 8.2 + MariaDB/MySQL).

Репозиторий обновляется автоматически: каждое изменение ядра попадает сюда целиком, правки
напрямую в этот репозиторий не принимаются (они будут перезаписаны очередной синхронизацией).

## Установка

### Docker (рекомендуется)

Нужны Docker Engine и Docker Compose, свободные порты 8080 и 8443.

```bash
git clone https://github.com/ideav/integram.git
cd integram
bash scripts/install-local-docker.sh
```

Установщик создаёт `.env.local` с паролями, собирает образ и запускает сервисы `app`
(PHP + Apache) и `db` (MariaDB). Вручную то же самое:

```bash
cp .env.docker.example .env.local      # задайте свои пароли и соль
docker compose --env-file .env.local up -d --build
```

Откройте `https://localhost:8443` (самоподписанный сертификат), на странице входа нажмите
«Войти», логин `admin`, пароль — `INTEGRAM_MASTER_PASSWORD` из `.env.local`.

Подробная инструкция: [local/УСТАНОВКА-DOCKER.md](local/УСТАНОВКА-DOCKER.md).

### Без Docker

Ubuntu/Debian, Apache + PHP 8.2 (mysqli, mbstring, zip) + MariaDB/MySQL. Начальная схема БД —
`docker/mysql/010-integram-bootstrap.sql`, настройки читаются из переменных окружения
`INTEGRAM_*` (`include/connection.php`). Пошагово:
[local/УСТАНОВКА-БЕЗ-DOCKER.md](local/УСТАНОВКА-БЕЗ-DOCKER.md).

Перенос со старого Интеграма: [local/ПЕРЕНОС-СО-СТАРОГО.md](local/ПЕРЕНОС-СО-СТАРОГО.md).

## Обновление

Файлы ядра обновляются скриптом `update.php` из этого репозитория:

```bash
cp update.conf.example update.conf     # один раз; поправьте пути под свой сервер
curl "https://ваш-сервер/update.php?config=update.conf"
```

Репозиторий публичный, токен не нужен. `update.php` копирует только те файлы, которые новее
локальных. Кнопка «Обновление из репозитория» в разделе «Файлы сервера» (`dir_admin`) тоже
берёт файлы отсюда.

## Структура

| Путь | Что |
|------|-----|
| `index.php`, `include/` | ядро и PHP-обвязка (настройки — из окружения) |
| `js/`, `css/`, `ace/`, `assets/`, `i/` | фронтенд |
| `templates/`, `crm/` | базовые HTML-шаблоны рабочих мест |
| `Dockerfile`, `compose.yaml`, `docker/` | образ и сервисы Docker |
| `local/`, `scripts/` | инструкции и скрипты установки |
| `update.php`, `update.conf.example` | обновление из репозитория |

`js/integram-table.js` собирается из модулей `js/integram-table/` командой `bash build.sh`.

## Вопросы и обращения

Сайт и поддержка: [ideav.ru](https://ideav.ru). Об ошибках и пожеланиях пишите через сайт.

## Лицензия

См. файл [LICENSE](LICENSE).
