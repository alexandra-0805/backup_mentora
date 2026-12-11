# # starts a comment; help lists the commands.
$ echo shown # hidden
expect: shown
reject: hidden
$ help
expect: Mentora Brain shell
expect: train TASK|all
$ help ask
expect: ask TASK TEXT|@ID
