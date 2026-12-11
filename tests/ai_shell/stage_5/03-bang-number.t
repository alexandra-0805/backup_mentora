# !N repeats line N.
$ echo one
$ echo two
$ !1
expect: one
expect: two
expect: echo one
