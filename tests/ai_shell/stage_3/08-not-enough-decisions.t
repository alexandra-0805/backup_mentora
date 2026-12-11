# With too few HR decisions, screening refuses to train.
fixture: few_decisions.json
$ train screening
expect: can’t train yet: needs at least 5 HR decisions of each kind (has approved 1, rejected 1)
$ echo status $?
expect: status 1
$ status
expect: screening   not trained: needs at least 5
