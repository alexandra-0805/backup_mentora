# | hands one command's output to the next.
$ echo apple | grep app
expect: apple
$ echo apple | grep pear ; echo status $?
expect: status 1
$ echo Apple | grep -i apple
expect: Apple
