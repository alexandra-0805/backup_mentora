# A missing history line is an error, and the line doesn't run.
$ echo !42 should-not-print
expect: !42: not in history
reject: should-not-print
