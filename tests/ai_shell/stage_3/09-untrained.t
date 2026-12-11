# Asking before training says what to do.
$ ask department "html css"
expect: department isn’t trained yet (run: train department)
$ train nothing
expect: no task named ‘nothing’
