# Registration API Fix Report

## Root cause

The checked Laravel application registers registration at `POST /api/auth/register`. Laravel supplies the `/api` prefix for `routes/api.php`; there is no `/api/v1` prefix in this project. The previous API log URL, `/api/v1/auth/register`, does not match this route.

The Flutter source currently resolves its Android default base URL to `http://10.0.2.2:8000/api` and posts to `/auth/register`, producing `POST http://10.0.2.2:8000/api/auth/register`. Its registration request fields (`name`, optional `email`, `phone`, `password`) agree with `AuthController::register`, and it reads the returned `user` and Sanctum `token`. No duplicate route was added. Since the checked Flutter source and this Laravel route list agree, the displayed route-not-found error could not be reproduced against this checkout; a stale or differently configured running Laravel server/build remains the likely runtime cause.

## Route and response

- Method: `POST`
- Laravel route: `api/auth/register`
- Controller: `App\Http\Controllers\Api\Auth\AuthController::register`
- Flutter request: `name`, `password`, and either `email` or `phone` (it currently sends both phone and email when supplied)
- Success: HTTP `201` JSON with `user` and `token`; the token is a Laravel Sanctum personal access token.
- A GET request is not supported and receives HTTP `405`.

## Modified files

- `tests/Feature/AuthRegistrationTest.php`: added feature coverage for the Flutter-shaped POST payload, validation JSON, response structure, and rejection of GET.
- `database/migrations/2026_09_15_161707_change_verification_columns_on_users_table.php`: guard PostgreSQL-specific column conversion SQL so the repository's configured SQLite test database can run migrations. PostgreSQL behavior is unchanged.

No Flutter source file was modified. Its base URL and repository already target the Laravel route correctly. The backend checkout is the writable project root for this task.

## Test results

- `php artisan route:list --path=api/auth/register -v`: passed; shows `POST api/auth/register` mapped to `AuthController@register`.
- `php artisan test --compact tests/Feature/AuthRegistrationTest.php`: passed, 3 tests and 15 assertions. This exercised a successful JSON registration response and token, validation failures, and GET rejection using Laravel's test HTTP client.
- Pint on the changed PHP files: passed.
- Flutter integration test: attempted with `flutter test --no-pub`, but the command produced no output for over 60 seconds and was stopped. Flutter-side test execution is therefore unverified.

To confirm the runtime environment, run the Flutter app with `API_BASE_URL=http://10.0.2.2:8000/api` (or the host's LAN URL plus `/api` on a physical device), and restart the Laravel server from this checkout so its registered routes match the route list above.

## Runtime investigation (2026-12-04)

The running backend was reachable on `127.0.0.1:8000` and connected to PostgreSQL 18.4 database `phum_kasikor_db`. The `users` and `personal_access_tokens` tables exist. The Flutter Dio configuration resolves to `http://10.0.2.2:8000/api/auth/register` on Android and posts JSON. Its debug logger currently records only the path and status; it does not print the full URL or response body. No password or token was logged.

A real HTTP request matching the Flutter payload (including `phone: ""`) produced:

```text
POST http://127.0.0.1:8000/api/auth/register
HTTP 201 Created
{"user":{"name":"Registration Integration Check","email":"registration-check-ecccd3ed74584321b16f7765701ba131@example.test","phone":null,"updated_at":"2026-12-04T04:10:35.000000Z","created_at":"2026-12-04T04:10:35.000000Z","id":7},"token":"[REDACTED]"}
```

The issued token authenticated `GET http://127.0.0.1:8000/api/me` with HTTP 200 and user ID 7. A direct PostgreSQL query confirmed user ID 7 and the test email, a stored password hash, one OTP verification row, and one `api-token` Sanctum row. The plaintext password and token were not printed.

The HTTP inspection also created two earlier unique test accounts before the response capture was corrected: `registration-check-982387771349423f8c07689fd99d2c5c@example.test` (user ID 5) and `registration-check-c2408c07ec0a461da9f4701764f56aeb@example.test` (user ID 6). Each has one verification row and one Sanctum token row. These test records remain in the configured database.

No registration failure was reproduced for the email registration flow and no additional application code change was justified by this run. The actual Android emulator request was not observed; its expected URL was derived from the checked-in Dio base URL and endpoint path. `php artisan db:show --counts` also reached PostgreSQL but exited with an unrelated CLI formatting error because the PHP runtime lacks the `intl` extension.
