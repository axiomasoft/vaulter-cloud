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
