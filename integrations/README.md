# Integrations (outside services)

This folder is for the code that connects Mentora to outside services, such as Google and GIPHY.

**Status:** the subfolders are still empty. The working code is in the places listed under
"Where the code is today".

```
integrations/
├── .htaccess          blocks web access: nothing here can be opened from a browser
├── README.md          this file
├── ai_providers/      calls to AI models (Anthropic, OpenAI, Gemini, Ollama)
├── giphy/             GIF search in Messages
├── google_oauth/      "Continue with Google" sign-in
├── mail/              sending email through Gmail
│   └── apps_script/   sending email through a Google Apps Script relay
└── webrtc/            STUN/TURN servers for calls
```

## Where the code is today

| Service | Code today | Settings file | Planned folder |
|---|---|---|---|
| Google sign-in | `includes/google_auth.php` | `config/google.local.php` | `google_oauth/` |
| Gmail (SMTP) | `includes/mailer.php` | `config/mail.local.php` | `mail/` |
| Google Apps Script relay | `includes/mailer.php` | `config/mail.local.php` | `mail/apps_script/` |
| GIPHY | `account/messages.php` | `config/giphy.local.php` | `giphy/` |
| Google STUN (calls) | `assets/js/video-call.js` | none needed | `webrtc/` |
| AI models | `ai/engine.php` | `ai/config.local.php` | `ai_providers/` |

Environment variables override the settings files: `MENTORA_GOOGLE_*`, `MENTORA_SMTP_*` (also used for
the relay), `MENTORA_GIPHY_API_KEY` and `MENTORA_AI_*`.

## What happens when a service isn't set up or fails

| Service | Not set up | Fails |
|---|---|---|
| Google sign-in | Use email and password | Use email and password |
| Apps Script relay | Gmail SMTP sends the email | Gmail SMTP sends the email |
| Gmail SMTP | Some emails try PHP's `mail()`; others aren't sent | The email isn't sent, and the reason is logged in `logs/mail.log` |
| GIPHY | GIF search is off | GIF search doesn't work; normal messages still do |
| Google STUN | Always on | Some calls may not connect |
| AI models | The Mentora rules engine is used | The Mentora rules engine is used |

## Rules

1. **No keys or passwords here.** Put them in `config/*.local.php`. This also applies to `.gs` files.
2. **Check `.gitignore` before adding a settings file.** Secret files are listed there one by one, so add
   the new file's name first. Otherwise it could be committed by accident.
3. **Only PHP can use this folder.** Pages load files from here with `require`. The browser can't, so
   browser code needs its own page outside this folder.
4. **Always have a backup.** Mentora must keep working when a service is down.
5. **Set a time limit on every call**, so a slow service can't freeze a page.
6. **Never log keys, passwords or confirmation codes.**
7. **Ask before sharing personal data.** A cloud AI model receives applicants' resume text, so get their
   consent first. Ollama on your own computer keeps it private.

## What stays where it is

- `auth/google.php` and `auth/google_callback.php`: Google sends people back to the callback's exact web
  address, so moving them breaks Google sign-in.
- `config/`: all settings and passwords.
- `ai/`: resume review and scoring. Only the calls to AI models are planned to move.
- `account/call.php`: Mentora's own call system, not an outside service.

## Moving code here

1. Move one service at a time. Suggested order: GIPHY, call servers, AI models, Google sign-in, email.
2. Update the moved file's paths, such as `__DIR__ . '/../config/...'`.
3. Leave a small file at the old location that loads the new one, so existing pages keep working.
4. Test the feature before moving the next one.
5. Update "Where the code is today" in this file.
