# Mentora Brain

Mentora's own AI model. It is trained on Mentora's own data, runs inside PHP on the Mentora server, and
needs no API key, internet connection or GPU. You train it, check it and question it in the **Mentora
Brain shell** (`ai/shell.php`).

It sits alongside the two layers described in `ai/README.md`:

| Layer | What it is | Learns? |
|---|---|---|
| Rules engine | Fixed scoring rules (`ai/resume_review.php`, …) | No |
| Writing model (optional) | An outside AI service (Anthropic, OpenAI, Gemini, Ollama) that writes summaries | No (not by Mentora) |
| **Mentora Brain** | A model trained on Mentora's own departments, placements and HR decisions | **Yes**, every time you run `train` |

The brain only gives advice. The rules engine still sets each review's score and category. Once a model is
trained, each resume review gets one or two extra sentences in its summary. The engine column then reads
"… + Mentora Brain". Example sentences:

> Mentora Brain (trained on 42 examples) points to Omis Digital Agency instead (51%).
> Mentora Brain estimates a 71% chance HR approves, from 23 past HR decisions.

## Quick start (XAMPP, Windows)

From the `backup_mentora` folder, with MySQL running:

```
E:\xampp_db\php\php.exe ai\shell.php
mentora> status
mentora> train all
mentora> ask department "QuickBooks bookkeeping, payroll and invoices"
mentora> explain department @12          (12 = an applicant's user id)
mentora> exit
```

To run one command line, for example from Windows Task Scheduler every night to retrain:

```
E:\xampp_db\php\php.exe ai\shell.php -c "train all > ai\models\last-training.txt"
```

## The HR page and the chatbot

- **Admin → Screening → Mentora Brain** (`admin/brain.php`) shows each task's accuracy, mistakes and training
  data. It has a **Train now** button, which also works on the live site because it is plain PHP, and an
  **Ask the Brain** box. Its **Question** and **Applicant** fields are dropdowns like the employee form's, listed
  A–Z: click one to pick, or type to filter. **Question** lists the kinds of question, ready-made questions
  (department skills, applicants, chatbot questions) and, after an answer, follow-ups. Picking a ready-made question
  or an applicant asks it right away. The text box is a plain box for your own skills, résumé text or question.
- **The home page chat** asks the brain's `chat` task (`api/v1/chat.php`, public). It answers questions about
  Mentora (name, mission, history, CEO, people) and how it works as a VA trainee or intern, from
  `ai/brain/knowledge.php`. Fill in the company facts there (CEO, founding, history, team, office). Until
  they're filled in, the bot says it doesn't know and never invents an answer. To make it understand more ways
  of asking, add example questions to a topic. Questions are never saved.
- Opening the chat plays a welcome (good morning / afternoon / evening, by the visitor's clock) with questions
  to try. **End chat** in the header, or saying goodbye ("bye", "that's all"), ends the conversation with a
  thank-you and a **Start a new chat** button. The × only hides the chat; the conversation stays. The welcome and
  goodbye wording is in `index.php`.
- An answer arrives as a few short chat messages, one after another, with steps and lists shown as real
  lists: in `knowledge.php`, a blank line starts a new message, and lines starting with `1. ` or `- ` are list items.
- It replies the way a support desk would. It answers when one topic clearly wins; when a question could be
  a few topics ("requirements"), it asks "Did you mean…?" with those topics as buttons; when it has no idea,
  it says so and gives the team's email. It also handles small talk (hi, ok, thanks, bye), "are you a bot?",
  "can I talk to a person?", pay, hiring, sign-in problems and location. It ignores a greeting before a real
  question ("hi, how do I apply?"), fixes small typos ("internshp requirments"), and understands chat
  shorthand and Taglish ("r u a bot", "magkano sahod", "hiring ba kayo").

## The Brain API (HR)

HR admins can question the brain from the web: `api/v1/brain.php` shows what it has learned, and
`api/v1/brain.php?task=department&applicant=12&explain=1` asks it about an applicant. The API is read-only. It
uses Mentora's sign-in, only HR admins may use it, and applicants can't be looked up as staff. Training stays in
the shell. All addresses and error codes are listed in `api/README.md`.

```json
{"ok": true, "data": {"task": "department", "input": "text", "applicant_id": null,
  "predictions": [{"label": "Universal Tax Professionals", "department_id": 1, "probability": 0.999, "percent": ">99%"}, …],
  "model": {"trained_at": "2026-12-11 13:06", "examples": 42, "accuracy": 0.714}, "advice_only": true,
  "because": [{"feature": "skill:QuickBooks", "meaning": "skill QuickBooks", "weight": 1.51}, …]}}
```

## Putting it on the live site

The live host has no command line, so the brain can't be trained there. Train it here and upload its
models with the deploy tool:

```
E:\xampp_db\php\php.exe tools\deploy.php --models --dry-run   see what would go up (no retraining)
E:\xampp_db\php\php.exe tools\deploy.php --models             retrain on the local database, upload code and models
```

The trained models (`ai/models/*.brain.json`) and the examples taught in the shell
(`ai/models/taught.jsonl`) are uploaded, so pressing **Train now** on the live site keeps what you taught.
The models hold department names and skill words, no applicant details; taught examples hold the text you
typed (or piped in) with `teach`, so don't teach with a real applicant's résumé. `ai/.htaccess` stops all of
them from being downloaded. Teach on this computer only: an upload replaces the live site's taught examples
with this computer's. The models learn from the **local** database, so keep its departments the same as the
live site's. If `api/v1/brain.php?task=department&text=…` on the live site gives `"department_id": null`,
the names differ.

## What it learns

| Task | Predicts | Learns from | Trains when |
|---|---|---|---|
| `department` | Which department an applicant fits | Each department's required skills (`admin/department.php`), the people placed in each department, and examples you `teach` | Right away (the required skills are enough to start) |
| `screening` | How likely HR is to approve an Employee VA | HR's own approve / decline decisions in `admin/screening.php`, **nothing else** | There are at least 5 approvals and 5 declines |

Screening can't be taught by hand, and it never uses invented examples. It learns only from what HR actually
decided. It also reads job-relevant facts only: skills, education level, years of experience, how complete the
application is, and the role's department. Names, location, school, age and contact details are never shown to
it, so it can't learn to favour or avoid them. Still, it copies HR's past habits, good and bad. Check
`explain screening @ID` now and then, and treat it as a second opinion, never as the decision.

To practise, press **Add sample applicants** in the Screening brain panel on the Mentora Brain page. This works on
the live site too; on localhost, `php tools/sample_applicants.php` does the same. It adds 10 fictional Employee VA
applicants (5 strong and 5 weak, with emails at `@sample.example.com`) to Screening, each already reviewed.
Accepting one doesn't notify the department's agent. Accepting and declining them does train the brain, but on
made-up people, so treat that model as a demo only. **Remove samples** (or `--remove`) deletes the samples and
everything they left behind. After that, press **Train now** again so the model forgets them.

## How it works

1. **Features** (`features.php`). Text becomes a list of features. Example: "I keep the books in QuickBooks"
   becomes `skill:QuickBooks skill:QuickBooks keep books quickbooks`. Skills found with the skill dictionary
   (`ai/skills.php`) count twice. Plain words let it learn terms the dictionary doesn't know (for example
   "Shopify" after you teach it).
2. **Two models, the better one kept.** `department` and `screening` train both of these and keep the one that
   is right more often on examples it didn't see (on a tie, the one with the lower log loss). `train` and
   `eval` print both results; the HR page shows the kept method and the other one's score.
   - **Naive Bayes** (`model.php`). Training counts how often each feature appears with each label.
     Predicting adds up the log-probabilities of an application's features for each label (with +1
     smoothing) and turns them into percentages. Small, fast, and sure of itself, sometimes too sure.
   - **Embedding network** (`network.php`, `tokenizer.php`), built after Sebastian Raschka's
     [*Build a Large Language Model (From Scratch)*](https://github.com/rasbt/LLMs-from-scratch), in plain PHP:
     - *Tokenizer (ch. 2):* a byte-pair encoding (BPE) tokenizer learns word pieces from Mentora's own text
       (training lessons, chatbot answers, skill dictionary, the training examples): `marketing` → `▁market ing`.
       Pieces of 4+ letters are read next to whole words, so related words share something. Shorter pieces
       are left out: they're in almost every word and only add noise.
     - *Embeddings and output head (ch. 4–6):* each token has a vector of 16 learned numbers; the vectors are
       averaged and a linear output head with softmax gives each label a probability, like the book's
       classification head. The book's transformer blocks (attention, ch. 3–4) are left out on purpose: with
       tens of examples instead of millions they would only memorise.
     - *Training (ch. 5, appendix D):* cross-entropy loss, mini-batches of 8, AdamW with weight decay 0.3,
       learning-rate warmup then cosine decay, gradient clipping, 20 epochs. From 100 examples a validation
       split (a fifth held back) chooses the number of epochs instead.
     - Because nothing nonlinear sits between the averaged vectors and the head, `explain` splits each answer
       exactly into what every skill, word and word piece added.
   - The chat task stays Naive Bayes: its answer and "Did you mean…?" thresholds are tuned to its percentages.
3. **Cross-check**. Every `train` and `eval` tests each model on examples it did **not** train on: leave-one-out
   up to 10 examples, 10 slices above that (the network trains once per slice, so more would be too slow).
   Accuracy is compared with always guessing the most common label, so you can see whether it really learned
   something, and the **log loss** (lower is better) shows whose percentages can be trusted: it punishes being
   sure and wrong.
4. **Saved model**. Models are saved to `ai/models/<task>.brain.json` (`mentora-brain/1` = Naive Bayes,
   `mentora-brain/2` = embedding network with its word pieces), and taught examples to `ai/models/taught.jsonl`.
   Both are kept out of git and blocked from the web. Training is repeatable: the same data always gives the
   same model.

On the local data (December 2026, 64 department examples, 10-fold): Naive Bayes was right 53% of the time
(log loss 1.73), the embedding network 56% (log loss 1.51), so the department task keeps the network. With this
little data the two are close; the network should pull ahead as more people are placed.

## Shell commands

```
status                         what's trained, on how much data, how often it's right
tasks                          the tasks it can learn
data TASK [--list]             the training examples (--list: each one)
teach department LABEL [TEXT]  add an example (TEXT or piped input)
forget ID                      remove a taught example (t1, t2, … from data department --list)
train TASK|all                 learn, cross-check, save
eval TASK                      cross-check only, with its most common mistakes
ask TASK TEXT|@ID              predict, from text or from an applicant's application (@user id)
explain TASK TEXT|@ID          the skills and words behind a prediction

echo  true  false  set NAME=VALUE  unset  history  source FILE  grep [-v] [-i] TEXT  head [N]  help  exit [N]
a ; b   a && b   a || b   ! a   a | b   a > file   a >> file   a < file   $NAME  "$NAME"  '$NAME'  $?  !!  !N  # comment
```

Examples:

```
mentora> teach department Arkiste "Shopify store setup and Liquid themes"
mentora> train department && ask department "Shopify themes"
mentora> data department --list | grep -i arkiste
mentora> ask department < resume.txt
mentora> task=screening; train $task || echo "not enough HR decisions yet"
```

## How the shell was built

The shell follows the stages of [build-your-own-shell](https://github.com/tokenrove/build-your-own-shell).
That guide teaches how to write a Unix shell, so Mentora borrows its structure, its advice and its testing
style, not any AI. Each stage has its own tests in `tests/ai_shell/stage_N/`.

| Stage | In the guide | In the Mentora Brain shell |
|---|---|---|
| 1 | fork/exec/wait, builtins, `;` `&&` `\|\|` `!`, continuation | Read-eval loop, builtins, exit status, lists, `\` / open-quote / `&&` continuation, a real tokenizer and parser (`shell_syntax.php`), as the guide advises |
| 2 | Pipes and redirection | `\|` `>` `>>` `<`, plus `grep` and `head` to filter, and `source` |
| 3 | Job control and signals | Replaced by the brain's own commands: `data` `teach` `forget` `train` `eval` `ask` `explain`. Commands run inside PHP, so there are no processes to control. |
| 4 | Quoting and expansion | `NAME=VALUE`, `set`, `unset`, `$NAME` `${NAME}` `$?`, single and double quotes, `PS1` / `PS2` |
| 5 | Interactivity | Line editing and history through PHP readline, `history`, `!!`, `!N`, Tab completion of commands, tasks and departments |

Run the tests (they use the fixtures in `tests/ai_shell/fixtures`, never the real database or `ai/models`):

```
E:\xampp_db\php\php.exe tests\ai_shell\validate.php            stop at the first failure
E:\xampp_db\php\php.exe tests\ai_shell\validate.php -c         run everything
E:\xampp_db\php\php.exe tests\ai_shell\validate.php stage_3 05 one test
```

Tab completion and line editing need a real terminal, so they are checked by hand.

## Files

```
ai/shell.php            the shell's entry point (command line only)
api/v1/brain.php        the Brain API for HR (read-only)
api/v1/chat.php         the chatbot's answers for the home page chat (public, read-only)
admin/brain.php         the Mentora Brain page for HR (see, train, ask)
ai/brain/knowledge.php  what the chatbot knows: company facts and topics (public information only)
ai/brain/chat.php       the chatbot: question -> topic -> answer
ai/brain/features.php   text and applications -> features
ai/brain/model.php      Naive Bayes model, cross-check, save/load
ai/brain/network.php    embedding network (after LLMs-from-scratch): embeddings, softmax head, AdamW training
ai/brain/tokenizer.php  byte-pair encoding tokenizer: word pieces learned from Mentora's own text
ai/brain/data.php       tasks, data sources (database / fixture), taught examples, training (both models, keeps the better)
ai/brain/brain.php      adds the brain's opinion to resume reviews (used by ai/resume_review.php)
ai/brain/shell_syntax.php  tokenizer and parser
ai/brain/shell.php      the shell: loop, pipes, redirection, variables, history, commands
ai/models/              trained models and taught examples (not in git)
tests/ai_shell/         stage tests, fixtures and validate.php
```

## Next steps

- **Intern readiness**: a third task that learns from `ai_assessments` metrics and agents' employability
  recommendations (`agent_reports`) once there are enough reports.
- **Retrain automatically**: run `train all` after each HR decision, or every night with Task Scheduler.
- **Show it in HR's screen**: add the brain's status (examples, accuracy) next to "Review engine" on
  `admin/screening.php`.
