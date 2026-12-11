# exit N stops the shell with status N; nothing after it runs.
$ echo before-exit
$ exit 3
$ echo after-exit
expect: before-exit
reject: after-exit
exit: 3
