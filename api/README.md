# Mentora API

The API lets a program read data from Mentora. It is **read-only**: it can't add, change or delete records.

## What you can ask for

| Address | Gives you | Who can use it |
|---|---|---|
| `api/v1/status.php` | Whether the API is running | Anyone |
| `api/v1/me.php` | Your own account | Anyone signed in |
| `api/v1/notifications.php?page=1` | Your own notifications, 20 per page | Anyone signed in |
| `api/v1/departments.php` | Departments and the skills they need | HR admins and agents |
| `api/v1/summary.php` | How many accounts there are (no names) | HR admins |

## Signing in

Sign in on the website first. The API uses the same sign-in, so it works in the same browser. There are no API
keys, so mobile apps and other websites can't use it yet.

## Answers

Every answer is JSON (a text format that programs can read).

```json
{"ok": true, "data": {"service": "Mentora", "api_version": 1}}
{"ok": false, "error": {"code": "not_signed_in", "message": "Please sign in to Mentora first."}}
```

| Number | Code | Meaning |
|---|---|---|
| 200 | | It worked |
| 400 | `bad_page` | The page number is wrong |
| 401 | `not_signed_in` | Sign in first |
| 403 | `not_allowed` | Your account can't use this |
| 405 | `method_not_allowed` | Only GET requests are allowed |
| 500 | `server_error` | Something went wrong on the server |

## Adding to the API

1. Add a file in `api/v1/`. Shared code is in `includes/api.php`.
2. Check who may use it with `mentora_api_user()`.
3. Only send the fields that are needed. Never send passwords, password hashes or codes.
4. Put values into SQL with `prepare()` and `?`, never by joining text.
5. Before allowing changes (POST), add a CSRF check.
6. Add it to the table above.

Opening a signed-in API page counts as being online in Mentora, like any other page.
