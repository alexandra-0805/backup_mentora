# Syntax errors are reported with status 2 and the line doesn't run.
$ echo a ;; echo b
expect: syntax error near ‘;’
$ echo $?
expect: 2
$ echo a & echo b
expect: background jobs (&) aren’t supported
$ echo "never closed
expect: unexpected end of input
exit: 2
