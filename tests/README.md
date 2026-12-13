# Tests

This folder holds Mentora's automated tests. End-to-end (e2e) tests open Mentora in a real browser and use
it the way a person would. They use a tool called Playwright.

**Status:** 77 tests: 20 for signing in, 34 for the API, 10 for the Mentora Brain page (`specs/admin/brain.spec.js`),
4 for the departments' status (VA skills, team size, full departments) (`specs/admin/department_health.spec.js`) and 9 for the home page chatbot
(`specs/home/chat.spec.js`).

**Mentora Brain shell:** `ai_shell/` holds 39 separate tests for the AI shell (`ai/shell.php`), one folder per
stage. They run without a browser or database: `E:\xampp_db\php\php.exe tests\ai_shell\validate.php`.
See `ai/brain/README.md`.

```
tests/
├── .htaccess                  blocks visits from the web
├── .gitignore                 keeps test tools, reports and secrets out of Git
├── README.md                  this file
└── e2e/
    ├── package.json           lists the test tools
    ├── package-lock.json      their exact versions
    ├── playwright.config.js   test settings
    ├── fixtures/
    │   └── seed.sql           the fake users and notifications
    ├── helpers/
    │   ├── accounts.js        fake usernames and their password
    │   └── sign_in.js         the steps for signing in
    └── specs/                 the tests
        ├── auth/
        │   └── signin.spec.js the 20 sign-in tests
        ├── api/
        │   └── api.spec.js    the 34 API tests
        ├── admin/
        │   ├── brain.spec.js             the 10 Mentora Brain page tests
        │   └── department_health.spec.js the 4 department status tests
        ├── home/
        │   └── chat.spec.js   the 9 home page chatbot tests
        ├── account/           empty
        ├── agent/             empty
        └── applicant/         empty
```

## Safety rules

1. **Never test on the live site.** Tests create fake records.
2. **Never use the real database.** Use `mentora_test`.
3. **Load `seed.sql` with the command in step 5.** It adds nothing unless the database is named `mentora_test`
   and has no users. This was also checked with `source` and `--force`, but not with phpMyAdmin.
4. **Never load `backup_mentora_db.sql`.** It contains user records and email addresses.
5. **Use made-up people**, with email addresses ending in `.test`.
6. **Run the test site from a separate copy of Mentora**, so it can't use the real email account or
   uploads folder.
7. **Never save real passwords or keys here.**

The tests refuse to run on the live site or XAMPP's normal address. But they can't see which database the
test site uses, so check step 3 carefully.

## Set up (first time)

Start MySQL in XAMPP. Then use PowerShell.

1. **Copy Mentora** to a folder outside `htdocs`. The copy has only committed changes, and no private settings.

   ```powershell
   git clone E:\xampp_db\htdocs\backup_mentora E:\mentora_test_site
   ```

2. **Create an empty database.** If MySQL's `root` user has a password, add `-p` after `root` here and in step 5.

   ```powershell
   E:\xampp_db\mysql\bin\mysql.exe -u root -e "CREATE DATABASE mentora_test"
   ```

3. **Start the test site** and leave this window open. **If you skip the `MENTORA_DB_NAME` line, Mentora uses
   the real database.**

   ```powershell
   cd E:\mentora_test_site
   $env:MENTORA_DB_NAME = 'mentora_test'
   E:\xampp_db\php\php.exe -S 127.0.0.1:8000
   ```

4. **Open** `http://127.0.0.1:8000/auth/signin.php` in a browser. Mentora creates its tables.

5. **Add the fake users.** Open a second PowerShell window. Only do this once.

   ```powershell
   cd E:\xampp_db\htdocs\backup_mentora\tests\e2e
   cmd /c "E:\xampp_db\mysql\bin\mysql.exe -u root mentora_test < fixtures\seed.sql"
   ```

   No message means it worked.

6. **Install the test tools** in the same window.

   ```powershell
   npm ci
   npm exec playwright install chromium
   ```

## Run the tests

Start the test site (step 3) if it isn't running. Then, in a second PowerShell window:

```powershell
cd E:\xampp_db\htdocs\backup_mentora\tests\e2e
$env:E2E_BASE_URL = 'http://127.0.0.1:8000'
npm test
```

All 51 tests should pass in about five minutes. Two Mentora Brain tests are skipped until the test site's brain
is trained. To include them, run this once in `E:\mentora_test_site` with `$env:MENTORA_DB_NAME = 'mentora_test'`
set: `E:\xampp_db\php\php.exe ai\shell.php -c "train department"`. If one fails, its screenshot is in `test-results/`.

| To do this | Use |
|---|---|
| Run one file | `npm test -- specs/auth/signin.spec.js` |
| Watch the browser | `npm test -- --headed` |

Press `Ctrl + C` in the first window to stop the test site.

After changing Mentora, commit the change and run `git pull` in `E:\mentora_test_site`. Otherwise you're
testing the old version.

## The fake users

| Sign in with | Who | Can sign in? |
|---|---|---|
| `test.admin` | HR admin | Yes |
| `test.agent` | Agent | Yes |
| `test.intern` | Intern with an approved form | Yes |
| `test.employee` | Employee VA with an approved form | Yes |
| `test.newintern` | Intern with no form yet | Yes |
| `test.newemployee` | Employee VA with no form yet | Yes |
| `test.lockout` | Only for the too-many-tries test | Yes, until that test blocks it for 15 minutes |
| `pending@mentora.test` | Waiting for HR | No |
| `test.disabled` | Turned off by HR | No |

The password is in `fixtures/seed.sql`. Never use it for a real account.

## What is tested

| Area | Tests |
|---|---|
| Sign-in: the page opens | 1 |
| Signing in (each kind of user, by email, already signed in) | 8 |
| Sign-in refused (wrong password, unknown user, waiting, turned off, too many tries, empty form) | 6 |
| Signing out | 1 |
| Not signed in (admin and agent pages blocked; applicant profiles show only a preview) | 4 |
| API: not signed in | 7 |
| API: who may use what | 4 |
| API: your own account | 4 |
| API: notifications | 5 |
| API: departments and summary | 2 |
| API: Mentora Brain (status, predictions, explanations, wrong questions refused) | 4 |
| API: safety (no changes allowed, other websites can’t read it) | 5 |

Visitors can open most applicant pages without signing in. This is on purpose
(`includes/applicant_layout.php`).

## What to add next

| Order | Folder | Test |
|---|---|---|
| 1 | `auth/` | Signed-in applicants can't open admin or agent pages |
| 2 | `applicant/` | Fill in and submit an application |
| 3 | `admin/` | HR reviews and approves it |
| 4 | `agent/` | View interns and send a report |
| 5 | `account/` | Send a message |

Test these by hand: Google sign-in (Google often blocks automated sign-ins), real email delivery, and
voice and video calls.

## Writing a test

- End the file name with `.spec.js`.
- Each test should work on its own and more than once.
- Don't use `test.lockout` in other tests, because it gets blocked.
- Check what the person sees, such as a message or page.

## On GitHub

`.github/workflows/e2e.yml` runs these tests on every push to `main`, with its own temporary database. If a
test fails, GitHub saves a report for 7 days. This hasn't been run on GitHub yet.
