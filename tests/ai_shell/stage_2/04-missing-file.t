# Reading a file that isn't there fails with status 1.
$ grep x < nope.txt
expect: nope.txt: no such file
$ echo status $?
expect: status 1
