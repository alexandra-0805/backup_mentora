# $? is the last command's exit status.
$ false ; echo "status $?"
expect: status 1
$ true ; echo "status $?"
expect: status 0
