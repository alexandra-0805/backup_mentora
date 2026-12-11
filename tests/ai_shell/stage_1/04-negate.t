# ! flips a command's exit status.
$ ! false && echo negated
expect: negated
$ ! true ; echo status $?
expect: status 1
