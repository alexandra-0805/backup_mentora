# Unknown commands fail with status 127, like a shell that can't find a program.
$ frobnicate --now
expect: frobnicate: command not found
$ echo status $?
expect: status 127
