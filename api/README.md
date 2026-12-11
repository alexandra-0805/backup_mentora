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
| `api/v1/chat.php?q=How+do+I+apply` | The Mentora Brain chatbot's answer (home page chat), from public information only | Anyone |
| `api/v1/brain.php` | The Mentora Brain: what it has learned and how often it's right | HR admins |
| `api/v1/brain.php?task=department&text=QuickBooks+payroll` | Which department fits this text | HR admins |
| `api/v1/brain.php?task=department&applicant=12` | Which department fits applicant 12's application | HR admins |
| `api/v1/brain.php?task=screening&applicant=12` | How likely HR is to approve applicant 12 | HR admins |

Add `&explain=1` to a Brain question to also get the skills and words behind the answer. The Brain only
advises (`"advice_only": true`). Training it happens in the Mentora Brain shell, not through the API
(`ai/brain/README.md`). Prefer `applicant=` to `text=`: text in an address can end up in the web server's
logs, so don't paste a whole resume into it.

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
| 400 | `bad_question` | The chat question is empty or longer than 300 characters |
| 400 | `bad_task`, `bad_input`, `bad_text`, `bad_applicant` | The Brain question is wrong (the message says how) |
| 404 | `no_application` | No applicant with that id has an application |
| 409 | `not_trained` | That Brain task isn't trained yet |
| 422 | `nothing_familiar` | The Brain recognises nothing in the text yet |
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
