# vaulter-cloud

Серверное приложение идентичности и облачных пространств Vaulter Office (`SY01`).

## Маршруты `/office/v1`

- `GET /office/v1/workspaces`
- `POST /office/v1/devices`
- `DELETE /office/v1/devices/{id}`
- `GET /office/v1/workspaces/{id}/capabilities`

## Проверки

```bash
php artisan test --filter=ConnectDeviceTest
```

## Запуск

Используйте PHP с pdo_pgsql и выделенную PostgreSQL. Задайте DB_HOST, DB_PORT,
DB_DATABASE, DB_USERNAME и DB_PASSWORD. Запустите `composer install` и
`php artisan migrate`. Для тестов задайте отдельную DB_DATABASE.

HTTP-вход доверяет только REMOTE_USER от аутентифицирующего веб-сервера.
Сервер должен подставлять внутренний идентификатор аккаунта и исключать
его передачу из клиентских заголовков. Для неавторизованного запроса доступен
только GET /health. Встроенный обработчик поддерживает зарегистрированные
аккаунты и их пространства, устройства и чтение офлайн-политики.
Для /sync/v1 требуется отдельный хост синхронизации. Без него возвращается 503.
