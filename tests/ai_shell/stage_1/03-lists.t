# ; runs the next command always, && only after success, || only after failure.
$ true && echo and-ran
$ false && echo should-not-run
$ false || echo or-ran
$ true || echo should-not-run-either
$ true ; echo semicolon-ran
expect: and-ran
expect: or-ran
expect: semicolon-ran
reject: should-not-run
